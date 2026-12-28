from __future__ import annotations

"""Rebuild the narrated RFQ response & price analysis walkthrough and captions.

Requirements: Pillow, edge-tts, ffmpeg/ffprobe on PATH.
Voice: en-NG-AbeoNeural (same voice as the spoken Help guide).
"""

import subprocess
import sys
import tempfile
import wave
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont, ImageOps

ROOT = Path(__file__).resolve().parents[1]
DEMO = ROOT / "public" / "demo"
OUTPUT = DEMO / "analysis-walkthrough.mp4"
CAPTIONS = DEMO / "analysis-walkthrough.vtt"
SCRIPT = DEMO / "analysis-walkthrough-narration.txt"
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
    # Scale to the box width and crop the top of the page so the UI text stays legible.
    scale = 550 / source.width
    source = source.resize((550, round(source.height * scale)), Image.Resampling.LANCZOS)
    if source.height > 570:
        source = source.crop((0, 0, 550, 570))
    elif source.height < 570:
        padded = Image.new("RGB", (550, 570), WHITE)
        padded.paste(source, (0, (570 - source.height) // 2))
        source = padded
    x = 665 + (550 - source.width) // 2
    y = 112 + (570 - source.height) // 2
    draw = ImageDraw.Draw(canvas)
    draw.rounded_rectangle((650, 96, 1230, 700), radius=15, fill=WHITE, outline=LINE, width=2)
    mask = Image.new("L", source.size, 0)
    ImageDraw.Draw(mask).rounded_rectangle(
        (0, 0, source.width - 1, source.height - 1), radius=8, fill=255
    )
    canvas.paste(source, (x, y), mask)


def add_flow_visual(canvas: Image.Image) -> None:
    draw = ImageDraw.Draw(canvas)
    draw.rounded_rectangle((650, 96, 1230, 700), radius=15, fill=WHITE, outline=LINE, width=2)
    draw.text((685, 130), "From reply to signed decision", font=font(27, True), fill=NAVY)
    steps = [
        "1. Set up mailbox capture",
        "2. Check replies & match",
        "3. Review & confirm quote",
        "4. Compare & score",
        "5. Recommend & approve",
        "6. Print / PDF or Excel",
    ]
    y = 195
    for step in steps:
        draw.rounded_rectangle((685, y, 1195, y + 56), radius=10, fill="#eef2fb")
        draw.text((710, y + 14), step, font=font(19, True), fill=INK)
        y += 68
    draw.text((685, 625), "Automation drafts. People confirm and sign.", font=font(17), fill=MUTED)
    draw.text((685, 652), "No automatic award or PO.", font=font(17, True), fill=NAVY)


def add_database_visual(canvas: Image.Image) -> None:
    draw = ImageDraw.Draw(canvas)
    draw.rounded_rectangle((650, 96, 1230, 700), radius=15, fill=WHITE, outline=LINE, width=2)
    draw.text((685, 130), "Portable database", font=font(27, True), fill=NAVY)
    draw.text((685, 178), "SQLite demo default · MySQL for shared servers", font=font(17), fill=MUTED)
    lines = [
        "BGT_DB_DRIVER=mysql",
        "BGT_DB_HOST=127.0.0.1",
        "BGT_DB_PORT=3306",
        "BGT_DB_NAME=bgt",
        "BGT_DB_USER=bgt",
        "BGT_DB_PASS=secret",
    ]
    y = 230
    for line in lines:
        draw.rounded_rectangle((685, y, 1195, y + 44), radius=7, fill="#f4f6fb", outline=LINE, width=1)
        draw.text((705, y + 11), line, font=font(16, True), fill=NAVY)
        y += 54
    draw.text((685, 580), "Schema is created automatically.", font=font(17), fill=INK)
    draw.text((685, 612), "102 tests pass on both SQLite and MySQL.", font=font(17), fill=INK)
    draw.text((685, 652), "Production credentials are a deployment step.", font=font(16), fill=MUTED)


def make_slide(
    path: Path, step: str, title: str, lead: str,
    bullets: list[str], screenshot: str | None = None,
    flow: bool = False, database: bool = False,
) -> None:
    canvas = Image.new("RGB", (WIDTH, HEIGHT), BG)
    draw = ImageDraw.Draw(canvas)
    draw.rectangle((0, 0, WIDTH, 72), fill=DARK)
    draw.text((54, 20), "BGT  |  PO DESK", font=font(25, True), fill=WHITE)
    draw.text((985, 24), "REPLIES & ANALYSIS", font=font(15, True), fill="#cbd6f5")
    draw.rounded_rectangle((58, 108, 205, 148), radius=18, fill="#e8eefc")
    draw.text((76, 119), step, font=font(16, True), fill=NAVY)

    y = block(draw, 58, 178, title, font(36, True), NAVY, 540) + 16
    y = block(draw, 58, y, lead, font(21), INK, 540, 8) + 16
    for bullet in bullets:
        draw.ellipse((61, y + 8, 73, y + 20), fill="#3553ac")
        y = block(draw, 88, y, bullet, font(18), INK, 520, 4) + 12

    if screenshot:
        add_screenshot(canvas, screenshot)
    elif flow:
        add_flow_visual(canvas)
    elif database:
        add_database_visual(canvas)
    canvas.save(path, optimize=True)


def parse_sections() -> dict[str, str]:
    sections: dict[str, str] = {}
    current = ""
    for raw in SCRIPT.read_text(encoding="utf-8").splitlines():
        line = raw.strip()
        if line.startswith("[") and line.endswith("]"):
            current = line[1:-1]
            sections[current] = ""
        elif current and line:
            sections[current] = (sections[current] + " " + line).strip()
    return sections


def srt_time(ts: str) -> float:
    ts = ts.strip().replace(",", ".")
    hh, mm, rest = ts.split(":")
    ss, ms = rest.split(".")
    return int(hh) * 3600 + int(mm) * 60 + int(ss) + int(ms) / 1000


def vtt_time(seconds: float) -> str:
    hours = int(seconds // 3600)
    minutes = int((seconds % 3600) // 60)
    secs = seconds % 60
    return f"{hours:02}:{minutes:02}:{secs:06.3f}"


def parse_srt(path: Path, offset: float) -> list[str]:
    cues: list[str] = []
    blocks = path.read_text(encoding="utf-8-sig").strip().split("\n\n")
    for block_text in blocks:
        lines = [line.strip() for line in block_text.splitlines() if line.strip()]
        if len(lines) < 3 or "-->" not in lines[1]:
            continue
        start, end = [srt_time(part) for part in lines[1].split("-->")]
        text = " ".join(lines[2:]).replace("\n", " ").strip()
        if not text:
            continue
        cues.append(
            f"{vtt_time(start + offset)} --> {vtt_time(end + offset)}\n{text}\n"
        )
    return cues


def wav_duration(path: Path) -> float:
    with wave.open(str(path), "rb") as handle:
        return handle.getnframes() / handle.getframerate()


def main() -> None:
    if not SCRIPT.is_file():
        raise SystemExit(f"Missing narration script: {SCRIPT}")
    sections = parse_sections()
    scenes = [
        ("QUICK TOUR", "From replies to a signed decision",
         "Capture supplier answers, check the extracted figures, and record a signed choice.",
         ["Every quote is drafted, then confirmed by a person.",
          "Lowest price and best evaluated score are shown separately.",
          "No automatic award and no purchase order."],
         None, True, False, "Opening"),
        ("STEP 1", "Configure reply capture",
         "Choose how supplier replies enter the desk.",
         ["Demo drop folder reads local .eml files safely.",
          "Upload .eml or draw a reply manually as a fallback.",
          "IMAP presets for Gmail and Outlook / Microsoft 365."],
         "analysis-settings.png", False, False, "Set up capture"),
        ("STEP 2", "Capture and match replies",
         "Press Check mailbox now to bring replies in.",
         ["Matched by In-Reply-To, sender, or RFQ reference.",
          "Unmatched replies wait for a person to assign.",
          "Duplicate Message-IDs are skipped."],
         "analysis-inbox.png", False, False, "Capture replies"),
        ("STEP 3", "Review the extracted quote",
         "Extraction is a draft — you check every figure.",
         ["Line items, totals, VAT, delivery, payment and validity.",
          "Correct fields and add a manual 1–5 financial rating.",
          "Save & confirm; drafts stay out of final scoring."],
         "analysis-quote.png", False, False, "Review quote"),
        ("STEP 4", "Compare on the price analysis sheet",
         "One sheet for responses, scores and line items.",
         ["Weighted 0–100 scores: price, delivery, response, payment, financial.",
          "Lowest price and best score are highlighted separately.",
          "Print / PDF or export a five-sheet Excel workbook."],
         "analysis-matrix.png", False, False, "Price analysis"),
        ("STEP 5", "Recommend and approve",
         "A typed signature records a human decision.",
         ["Pick any confirmed quote and explain why.",
          "A different person approves or declines with their own signature.",
          "Decision only — approving never issues a PO."],
         "analysis-signoff.png", False, False, "Sign-off"),
        ("STEP 6", "SQLite today, MySQL when ready",
         "The same schema and tests run on both databases.",
         ["SQLite demo needs no setup.",
          "Set BGT_DB_DRIVER=mysql plus host, port, name, user and password.",
          "Production MySQL credentials are a deployment step."],
         None, False, True, "Database and close"),
    ]

    with tempfile.TemporaryDirectory(prefix="bgt-analysis-video-") as temp:
        work = Path(temp)
        video_entries: list[str] = []
        wav_paths: list[Path] = []
        all_cues: list[str] = []
        offset = 0.0

        for index, (step, title, lead, bullets, screenshot, flow, database, section) in enumerate(scenes):
            narration = sections.get(section, "").strip()
            if not narration:
                raise SystemExit(f"Missing narration section: {section}")
            text_file = work / f"scene{index:02}.txt"
            text_file.write_text(narration, encoding="utf-8")
            mp3 = work / f"scene{index:02}.mp3"
            srt = work / f"scene{index:02}.srt"
            subprocess.run(
                [
                    sys.executable, "-m", "edge_tts",
                    "--voice", "en-NG-AbeoNeural",
                    "--file", str(text_file),
                    "--write-media", str(mp3),
                    "--write-subtitles", str(srt),
                ],
                check=True,
            )
            wav = work / f"scene{index:02}.wav"
            subprocess.run(
                [
                    "ffmpeg", "-hide_banner", "-loglevel", "error", "-y",
                    "-i", str(mp3), "-ar", "48000", "-ac", "1", "-c:a", "pcm_s16le", str(wav),
                ],
                check=True,
            )
            duration = wav_duration(wav)
            wav_paths.append(wav)
            all_cues.extend(parse_srt(srt, offset))
            offset += duration

            frame = work / f"slide{index:02}.png"
            make_slide(frame, step, title, lead, bullets, screenshot, flow, database)
            video_entries.extend((f"file '{frame.as_posix()}'", f"duration {duration:.3f}"))

        # Hold the final slide until the audio ends.
        video_entries.append(f"file '{(work / f'slide{len(scenes)-1:02}.png').as_posix()}'")
        concat = work / "slides.txt"
        concat.write_text("\n".join(video_entries), encoding="utf-8")

        combined_wav = work / "narration.wav"
        with wave.open(str(combined_wav), "wb") as out:
            first = wave.open(str(wav_paths[0]), "rb")
            out.setparams(first.getparams())
            out.writeframes(first.readframes(first.getnframes()))
            first.close()
            for path in wav_paths[1:]:
                with wave.open(str(path), "rb") as handle:
                    out.writeframes(handle.readframes(handle.getnframes()))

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
                "-i", str(silent), "-i", str(combined_wav),
                "-map", "0:v:0", "-map", "1:a:0",
                "-c:v", "copy", "-c:a", "aac", "-b:a", "128k",
                "-shortest", "-movflags", "+faststart", str(OUTPUT),
            ],
            check=True,
        )
        CAPTIONS.write_text("WEBVTT\n\n" + "\n".join(all_cues), encoding="utf-8")
    print(f"Created narrated walkthrough: {OUTPUT} ({offset:.1f}s)")


if __name__ == "__main__":
    main()
