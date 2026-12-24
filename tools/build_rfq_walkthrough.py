from __future__ import annotations

"""Rebuild the narrated RFQ walkthrough and captions.

Requirements: Pillow, edge-tts, and ffmpeg available on PATH.
Voice: en-NG-AbeoNeural (same voice as the spoken Help guide).
"""

import subprocess
import sys
import tempfile
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont, ImageOps

ROOT = Path(__file__).resolve().parents[1]
DEMO = ROOT / "public" / "demo"
OUTPUT = DEMO / "rfq-walkthrough.mp4"
CAPTIONS = DEMO / "rfq-walkthrough.vtt"
SCRIPT = DEMO / "rfq-walkthrough-narration.txt"
WIDTH, HEIGHT = 1280, 720
NAVY, DARK = "#16246e", "#0d1749"
INK, MUTED, BG = "#1c2434", "#69707d", "#f4f6fb"
LINE, WHITE = "#dce3ef", "#ffffff"


def font(size: int, bold: bool = False) -> ImageFont.FreeTypeFont:
    path = Path("C:/Windows/Fonts/seguisb.ttf" if bold else "C:/Windows/Fonts/segoeui.ttf")
    if not path.exists():
        path = Path("C:/Windows/Fonts/arialbd.ttf" if bold else "C:/Windows/Fonts/arial.ttf")
    return ImageFont.truetype(str(path), size)


def wrapped(draw: ImageDraw.ImageDraw, text: str, face: ImageFont.FreeTypeFont, width: int) -> list[str]:
    lines: list[str] = []
    line = ""
    for word in text.split():
        test = word if not line else f"{line} {word}"
        if draw.textbbox((0, 0), test, font=face)[2] <= width:
            line = test
        else:
            if line:
                lines.append(line)
            line = word
    if line:
        lines.append(line)
    return lines


def block(
    draw: ImageDraw.ImageDraw, x: int, y: int, text: str,
    face: ImageFont.FreeTypeFont, color: str, width: int, gap: int = 8,
) -> int:
    for line in wrapped(draw, text, face, width):
        draw.text((x, y), line, font=face, fill=color)
        y += face.size + gap
    return y


def add_screenshot(canvas: Image.Image, filename: str) -> None:
    source = Image.open(DEMO / filename).convert("RGB")
    source = ImageOps.contain(source, (550, 570), method=Image.Resampling.LANCZOS)
    x = 665 + (550 - source.width) // 2
    y = 112 + (570 - source.height) // 2
    draw = ImageDraw.Draw(canvas)
    draw.rounded_rectangle((650, 96, 1230, 700), radius=15, fill=WHITE, outline=LINE, width=2)
    mask = Image.new("L", source.size, 0)
    ImageDraw.Draw(mask).rounded_rectangle(
        (0, 0, source.width - 1, source.height - 1), radius=8, fill=255
    )
    canvas.paste(source, (x, y), mask)


def add_queue_visual(canvas: Image.Image) -> None:
    draw = ImageDraw.Draw(canvas)
    draw.rounded_rectangle((650, 96, 1230, 700), radius=15, fill=WHITE, outline=LINE, width=2)
    draw.text((685, 125), "RFQ sending queue", font=font(27, True), fill=NAVY)
    draw.text((685, 170), "Filter by RFQ or vendor, then choose the rows to send.", font=font(17), fill=MUTED)
    headers = [("SELECT", 680), ("RFQ", 755), ("VENDOR", 900), ("STATUS", 1080)]
    draw.rounded_rectangle((680, 215, 1200, 255), radius=6, fill="#eef2fb")
    for label, x in headers:
        draw.text((x, 227), label, font=font(13, True), fill=NAVY)
    rows = [
        ("✓", "Hydraulic hose", "Prime Hydraulics", "pending"),
        ("✓", "Valve quote", "Prime Hydraulics", "pending"),
        ("", "Hydraulic hose", "Bluewater Dredging", "pending"),
        ("", "Cable supply", "Prime Hydraulics", "sent"),
    ]
    y = 255
    for checked, rfq, vendor, status in rows:
        draw.line((680, y + 54, 1200, y + 54), fill=LINE, width=1)
        if checked:
            draw.rounded_rectangle((685, y + 17, 705, y + 37), radius=4, fill="#3658b5")
            draw.text((689, y + 14), "✓", font=font(15, True), fill=WHITE)
        else:
            draw.rounded_rectangle((685, y + 17, 705, y + 37), radius=4, fill=WHITE, outline=LINE, width=2)
        block(draw, 755, y + 12, rfq, font(14, True), INK, 135, 3)
        block(draw, 900, y + 12, vendor, font(14), INK, 165, 3)
        color = "#a66a00" if status == "pending" else "#28764b"
        draw.rounded_rectangle((1080, y + 13, 1175, y + 41), radius=13, fill="#fff4d6" if status == "pending" else "#e2f5e9")
        draw.text((1094, y + 19), status, font=font(13, True), fill=color)
        y += 55
    draw.rounded_rectangle((680, 505, 900, 550), radius=8, fill=NAVY)
    draw.text((707, 516), "Send selected", font=font(17, True), fill=WHITE)
    draw.rounded_rectangle((915, 505, 1190, 550), radius=8, fill="#e8eefc")
    draw.text((937, 516), "Send all waiting", font=font(17, True), fill=NAVY)
    draw.text((685, 578), "Only checked pending rows are sent.", font=font(16), fill=MUTED)
    draw.text((685, 610), "One row = one vendor email for one RFQ.", font=font(16), fill=MUTED)


def make_slide(
    path: Path, step: str, title: str, lead: str,
    bullets: list[str], screenshot: str | None = None, queue: bool = False,
) -> None:
    canvas = Image.new("RGB", (WIDTH, HEIGHT), BG)
    draw = ImageDraw.Draw(canvas)
    draw.rectangle((0, 0, WIDTH, 72), fill=DARK)
    draw.text((54, 20), "BGT  |  PO DESK", font=font(25, True), fill=WHITE)
    draw.text((1030, 24), "RFQ WALKTHROUGH", font=font(15, True), fill="#cbd6f5")
    draw.rounded_rectangle((58, 108, 205, 148), radius=18, fill="#e8eefc")
    draw.text((76, 119), step, font=font(16, True), fill=NAVY)

    y = block(draw, 58, 178, title, font(40, True), NAVY, 520) + 18
    y = block(draw, 58, y, lead, font(23), INK, 520, 9) + 18
    for bullet in bullets:
        draw.ellipse((61, y + 8, 73, y + 20), fill="#3553ac")
        y = block(draw, 88, y, bullet, font(19), INK, 490) + 13

    if screenshot:
        add_screenshot(canvas, screenshot)
    elif queue:
        add_queue_visual(canvas)
    else:
        draw.rounded_rectangle((60, 500, 1220, 625), radius=18, fill=WHITE, outline=LINE, width=2)
        draw.text(
            (92, 535), "Create  →  Preview  →  Select vendors  →  Send  →  Verify",
            font=font(28, True), fill=NAVY,
        )
        draw.text(
            (92, 582), "Each vendor receives a separate email; demo mode only logs it.",
            font=font(19), fill=MUTED,
        )
    canvas.save(path, optimize=True)


def main() -> None:
    if not SCRIPT.is_file():
        raise SystemExit(f"Missing narration script: {SCRIPT}")
    scenes = [
        ("QUICK TOUR", "Request quotes with confidence",
         "An RFQ lets you describe a need, invite vendors to quote, and track each delivery.",
         ["Create one request for one or more vendors.",
          "Send only the rows you choose.",
          "Review the delivery record afterward."], None, 12),
        ("STEP 1", "Build a clear request",
         "Choose a title and category, set a deadline, and describe the requirement.",
         ["Reuse saved options or customize and save new ones.",
          "Include quantity, specifications, delivery location, and pricing details.",
          "Clear requirements help vendors quote accurately."], "rfq-builder.png", 30),
        ("STEP 2", "Review the email preview",
         "Check the exact subject and message before the request is sent.",
         ["Confirm the deadline and all technical details.",
          "Fix unclear or missing information before continuing."], "rfq-preview.png", 18),
        ("STEP 3", "Choose one or more vendors",
         "Add several vendors to one RFQ, or reuse a vendor across different RFQs.",
         ["Every RFQ/vendor pair has its own delivery row.",
          "Each vendor gets a separate email; recipients cannot see other vendors."], "rfq-sent.png", 20),
        ("STEP 4", "Send selected or all waiting",
         "Use the queue to work across multiple RFQs and vendors.",
         ["Filter by RFQ or vendor, then tick the pending rows you want.",
          "Send selected affects only checked rows.",
          "Send all waiting sends pending rows in the current view."], None, 25),
        ("STEP 5", "Track and verify delivery",
         "Check each row’s status, attempt count, and last activity.",
         ["Choose View email on a sent row to inspect its saved recipient, subject, and message.",
          "In this hosted demo, sends go to the demo outbox—not real suppliers.",
          "Review your selection before sending."], "rfq-sent.png", 22),
    ]

    with tempfile.TemporaryDirectory(prefix="bgt-rfq-video-") as temp:
        work = Path(temp)
        script_lines = SCRIPT.read_text(encoding="utf-8").splitlines()
        narration_lines: list[str] = []
        started = False
        for line in script_lines:
            if line.strip() == "[Opening]":
                started = True
                continue
            if not started or not line.strip() or (
                line.startswith("[") and line.endswith("]")
            ):
                continue
            narration_lines.append(line.strip())
        narration = work / "narration.txt"
        narration.write_text("\n".join(narration_lines), encoding="utf-8")
        audio = work / "narration.mp3"
        subtitles = work / "narration.srt"
        subprocess.run(
            [
                sys.executable, "-m", "edge_tts",
                "--voice", "en-NG-AbeoNeural",
                "--file", str(narration),
                "--write-media", str(audio),
                "--write-subtitles", str(subtitles),
            ],
            check=True,
        )

        entries: list[str] = []
        for index, (step, title, lead, bullets, screenshot, seconds) in enumerate(scenes):
            frame = work / f"slide{index:02}.png"
            make_slide(frame, step, title, lead, bullets, screenshot, queue=index == 4)
            entries.extend((f"file '{frame.as_posix()}'", f"duration {seconds}"))
        entries.append(f"file '{(work / f'slide{len(scenes)-1:02}.png').as_posix()}'")
        concat = work / "slides.txt"
        concat.write_text("\n".join(entries), encoding="utf-8")

        silent = work / "silent.mp4"
        subprocess.run(
            [
                "ffmpeg", "-hide_banner", "-loglevel", "error", "-y",
                "-f", "concat", "-safe", "0", "-i", str(concat),
                "-vf", "fps=30,format=yuv420p", "-c:v", "libx264",
                "-preset", "ultrafast", "-crf", "24", str(silent),
            ],
            check=True,
        )
        subprocess.run(
            [
                "ffmpeg", "-hide_banner", "-loglevel", "error", "-y",
                "-i", str(silent), "-i", str(audio),
                "-map", "0:v:0", "-map", "1:a:0", "-c:v", "copy",
                "-c:a", "aac", "-b:a", "128k", "-shortest", "-movflags", "+faststart",
                str(OUTPUT),
            ],
            check=True,
        )
        subprocess.run(
            [
                "ffmpeg", "-hide_banner", "-loglevel", "error", "-y",
                "-i", str(subtitles), "-f", "webvtt", str(CAPTIONS),
            ],
            check=True,
        )
    print(f"Created narrated walkthrough: {OUTPUT}")


if __name__ == "__main__":
    main()
