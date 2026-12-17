<?php
declare(strict_types=1);

/**
 * PDF utilities.
 *  - pdf_extract(): text from a PDF, with OCR as an automatic fallback.
 *  - pdf_text(): just the text (compatibility wrapper).
 *  - pdf_make_demo(): build a real, openable PDF (used by the demo seeder).
 *
 * Strategy:
 *   1. pdftotext when available (fast, accurate for digital PDFs)
 *   2. a small pure-PHP reader
 *   3. OCR (pdftoppm + tesseract) when the first two yield nothing AND
 *      the OCR tools are installed.
 *
 * If none can read the document, the result is honestly empty: a scanned
 * PO must go to a human, never be guessed.
 */

function pdf_extract(string $path): array
{
    $text = pdf_text($path);
    if (!pdf_is_blank($text)) {
        return ['text' => $text, 'source' => 'text'];
    }

    $ocr = pdf_ocr($path);
    if ($ocr !== null && !pdf_is_blank($ocr)) {
        return ['text' => $ocr, 'source' => 'ocr'];
    }

    return ['text' => '', 'source' => 'none'];
}

/**
 * True when a PDF extraction produced nothing but whitespace and the
 * page-separator form feed that pdftotext always emits.
 */
function pdf_is_blank(string $text): bool
{
    return trim($text, " \t\n\r\0\x0B\x0C") === '';
}

function pdf_text(string $path): string
{
    if (!is_file($path)) {
        return '';
    }

    $bin = (string) setting('pdftotext_bin', '');
    if ($bin !== '') {
        $cmd = escapeshellarg($bin) . ' -layout -enc UTF-8 ' . escapeshellarg($path) . ' - 2>&1';
        $out = @shell_exec($cmd);
        if (is_string($out) && !pdf_is_blank($out) && strpos($out, 'Syntax Error') === false) {
            return $out;
        }
    }

    return pdf_text_fallback($path);
}

/**
 * OCR fallback. Returns the recognised text, or null when OCR is
 * not installed. Never throws, never blocks a batch.
 */
function pdf_ocr(string $path): ?string
{
    $bins = ocr_bins();
    if ($bins === null) {
        return null;
    }
    [$tesseract, $pdftoppm] = $bins;

    $pages = max(1, min(20, (int) setting('ocr_max_pages', '3')));
    $work = BGT_STORAGE . '/tmp/ocr-' . bin2hex(random_bytes(4));
    if (!mkdir($work, 0775, true)) {
        return null;
    }

    $text = '';

    /* Fast path: a scanned PDF already contains images. Read those
       directly instead of re-rendering every page with pdftoppm. */
    $images = pdf_embedded_images($path, $work);

    if ($images) {
        foreach (array_slice($images, 0, $pages) as $image) {
            $scaled = pdf_scale_image($image, 2000);
            $page = @shell_exec(
                escapeshellarg($tesseract) . ' ' . escapeshellarg($scaled ?? $image) . ' stdout 2>NUL'
            );
            if ($scaled !== null) {
                @unlink($scaled);
            }
            if (is_string($page)) {
                $text .= $page . "\n";
            }
        }
    } else {
        exec(
            escapeshellarg($pdftoppm) . ' -r 150 -png -f 1 -l ' . $pages . ' '
            . escapeshellarg($path) . ' ' . escapeshellarg($work . '/page') . ' 2>&1',
            $out,
            $code
        );

        if ($code === 0) {
            foreach (glob($work . '/page*.png') ?: [] as $image) {
                $page = @shell_exec(
                    escapeshellarg($tesseract) . ' ' . escapeshellarg($image) . ' stdout 2>NUL'
                );
                if (is_string($page)) {
                    $text .= $page . "\n";
                }
            }
        }
    }

    foreach (glob($work . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($work);

    return $text;
}

/**
 * Extract embedded page images from a PDF. Handles JPEG (DCTDecode) and
 * raw Flate images, which are written as PPM/PGM that Tesseract can read.
 * Returns file paths, in document order.
 */
function pdf_embedded_images(string $path, string $workDir): array
{
    $raw = @file_get_contents($path);
    if ($raw === false || !str_contains($raw, '%PDF')) {
        return [];
    }

    $files = [];
    $pos = 0;

    while (($at = strpos($raw, 'stream', $pos)) !== false) {
        /* Not the "stream" inside "endstream". */
        if ($at >= 3 && substr($raw, $at - 3, 3) === 'end') {
            $pos = $at + 6;
            continue;
        }

        $start = $at + 6;
        if (substr($raw, $start, 2) === "\r\n") {
            $start += 2;
        } elseif (($raw[$start] ?? '') === "\n" || ($raw[$start] ?? '') === "\r") {
            $start += 1;
        }

        $end = strpos($raw, 'endstream', $start);
        if ($end === false) {
            break;
        }

        $data = substr($raw, $start, $end - $start);
        $data = preg_replace('/\r?\n$/', '', $data) ?? $data;
        $dict = substr($raw, max(0, $at - 900), min(900, $at));

        $pos = $end + 9;

        if (stripos($dict, '/Image') === false) {
            continue;
        }

        $file = pdf_image_file($dict, $data, $workDir, count($files) + 1);
        if ($file !== null) {
            $files[] = $file;
        }
    }

    return $files;
}

/**
 * Turn one image stream into a file Tesseract can read. Returns null when
 * the encoding is not supported. Never throws.
 */
function pdf_image_file(string $dict, string $data, string $workDir, int $n): ?string
{
    if (stripos($dict, '/DCTDecode') !== false) {
        $file = "$workDir/img-$n.jpg";
        return @file_put_contents($file, $data) !== false ? $file : null;
    }

    if (stripos($dict, '/FlateDecode') === false) {
        return null;
    }

    $decoded = @gzuncompress($data);
    if ($decoded === false) {
        $decoded = @gzinflate($data);
    }
    if ($decoded === false) {
        return null;
    }

    $width = preg_match('/\/Width\s+(\d+)/', $dict, $w) ? (int) $w[1] : 0;
    $height = preg_match('/\/Height\s+(\d+)/', $dict, $h) ? (int) $h[1] : 0;
    if ($width < 10 || $height < 10) {
        return null;
    }

    $channels = (int) round(strlen($decoded) / ($width * $height));
    if ($channels === 3) {
        $file = "$workDir/img-$n.ppm";
        $header = "P6\n$width $height\n255\n";
    } elseif ($channels === 1) {
        $file = "$workDir/img-$n.pgm";
        $header = "P5\n$width $height\n255\n";
    } else {
        return null;
    }

    return @file_put_contents($file, $header . $decoded) !== false ? $file : null;
}

/**
 * Downscale a large scan before OCR. Tesseract slows down sharply on
 * very large images, and 2000 px wide is plenty for a PO page.
 */
function pdf_scale_image(string $file, int $maxWidth): ?string
{
    if (!function_exists('imagecreatefromjpeg')) {
        return null;
    }

    $info = @getimagesize($file);
    if (!$info || $info[0] <= $maxWidth) {
        return null;
    }

    $src = @imagecreatefromjpeg($file);
    if (!$src) {
        return null;
    }

    $w = $maxWidth;
    $h = (int) round($info[1] * $maxWidth / $info[0]);
    $dst = imagecreatetruecolor($w, $h);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);

    $out = $file . '-scaled.png';
    imagepng($dst, $out);
    imagedestroy($src);
    imagedestroy($dst);

    return $out;
}

/**
 * OCR executables, or null if the tools are not installed.
 * Settings override; then common install locations; then PATH.
 */
function ocr_bins(): ?array
{
    $tesseract = (string) setting('tesseract_bin', '');
    $pdftoppm = (string) setting('pdftoppm_bin', '');

    if ($tesseract === '') {
        foreach (['C:/Program Files/Tesseract-OCR/tesseract.exe'] as $candidate) {
            if (is_file($candidate)) {
                $tesseract = $candidate;
                break;
            }
        }
    }

    if ($pdftoppm === '') {
        $patterns = [
            'C:/Users/*/AppData/Local/Microsoft/WinGet/Packages/oschwartz10612.Poppler*/poppler-*/Library/bin/pdftoppm.exe',
            'C:/Program Files/poppler*/Library/bin/pdftoppm.exe',
            'C:/Program Files/poppler*/bin/pdftoppm.exe',
            '/usr/bin/pdftoppm',
            '/usr/local/bin/pdftoppm',
        ];
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $candidate) {
                $pdftoppm = $candidate;
                break 2;
            }
        }
    }

    if ($tesseract === '' || $pdftoppm === '') {
        foreach (['tesseract', 'pdftoppm'] as $tool) {
            $found = @shell_exec(
                (PHP_OS_FAMILY === 'Windows' ? 'where ' : 'command -v ') . $tool . ' 2>&1'
            );
            $path = trim((string) strtok((string) $found, "\r\n"));
            if ($tool === 'tesseract' && $tesseract === '' && $path !== '' && is_file($path)) {
                $tesseract = $path;
            }
            if ($tool === 'pdftoppm' && $pdftoppm === '' && $path !== '' && is_file($path)) {
                $pdftoppm = $path;
            }
        }
    }

    return ($tesseract !== '' && $pdftoppm !== '') ? [$tesseract, $pdftoppm] : null;
}

/**
 * Minimal reader for uncompressed or Flate-compressed text streams.
 * Good enough for digitally generated POs; not for scans.
 */
function pdf_text_fallback(string $path): string
{
    $raw = @file_get_contents($path);
    if ($raw === false || strpos($raw, '%PDF') === false) {
        return '';
    }

    if (!preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $raw, $m)) {
        return '';
    }

    $text = '';
    foreach ($m[1] as $stream) {
        $decoded = @gzuncompress($stream);
        if ($decoded === false) {
            $decoded = $stream;
        }

        /* Image and other binary streams must never be read as text. */
        if (str_contains($decoded, "\0") || !preg_match('/\bBT\b|\bTj\b|\bTJ\b/', $decoded)) {
            continue;
        }

        if (preg_match_all('/\(((?:\\\\.|[^\\\\()])*)\)/s', $decoded, $strings)) {
            foreach ($strings[1] as $literal) {
                $text .= pdf_unescape($literal) . "\n";
            }
        }
    }

    return $text;
}

function pdf_unescape(string $value): string
{
    return preg_replace_callback(
        '/\\\\([nrtbf()\\\\]|[0-7]{1,3})/',
        static function (array $m): string {
            $map = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\b", 'f' => "\f"];
            if (isset($map[$m[1]])) {
                return $map[$m[1]];
            }
            if (preg_match('/^[0-7]+$/', $m[1])) {
                return chr(octdec($m[1]) & 0xFF);
            }
            return $m[1];
        },
        $value
    ) ?? $value;
}

/**
 * Build a one-page PDF from plain lines. Used only to create demo files
 * so the whole flow can be exercised with real, openable documents.
 */
function pdf_make_demo(string $path, array $lines): void
{
    $content = "BT\n/F1 11 Tf\n50 790 Td\n16 TL\n";
    foreach ($lines as $line) {
        $content .= '(' . pdf_escape_demo((string) $line) . ") Tj\nT*\n";
    }
    $content .= "ET\n";

    $objects = [
        "<< /Type /Catalog /Pages 2 0 R >>",
        "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>",
        "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "endstream",
    ];

    @file_put_contents($path, pdf_assemble($objects));
}

/**
 * Build a "scanned" PDF: the page is a rendered image with no text layer.
 * Used to prove the OCR path with a document only OCR can read.
 * Needs GD. Returns false when it cannot render.
 */
function pdf_make_scan(string $path, array $lines): bool
{
    if (!function_exists('imagecreatetruecolor')) {
        return false;
    }

    $w = 1240;
    $h = 1754;

    $im = imagecreatetruecolor($w, $h);
    $paper = imagecolorallocate($im, 252, 251, 248);
    $ink = imagecolorallocate($im, 26, 30, 44);
    $soft = imagecolorallocate($im, 105, 110, 124);
    $rule = imagecolorallocate($im, 190, 195, 206);
    imagefill($im, 0, 0, $paper);

    $regular = pdf_scan_font(false);
    $bold = pdf_scan_font(true);

    /* A faint paper speckle, so it looks like a scan rather than vector art. */
    mt_srand(7);
    for ($i = 0; $i < 1400; $i++) {
        $g = mt_rand(196, 240);
        imagesetpixel($im, mt_rand(0, $w - 1), mt_rand(0, $h - 1), imagecolorallocate($im, $g, $g, $g));
    }

    imagerectangle($im, 36, 36, $w - 36, $h - 36, $rule);

    $y = 96;
    foreach ($lines as $line) {
        if (is_array($line)) {
            $text = (string) ($line['text'] ?? '');
            $size = (int) ($line['size'] ?? 12);
            $style = (string) ($line['style'] ?? '');
        } else {
            [$text, $size, $style] = [(string) $line, 12, ''];
        }

        $font = $style === 'bold' ? $bold : $regular;
        if ($font !== null && $text !== '') {
            imagettftext($im, $size, 0, 64, $y, $style === 'soft' ? $soft : $ink, $font, $text);
        }
        $y += (int) ($size * 1.9);
    }

    ob_start();
    imagejpeg($im, null, 85);
    $jpeg = (string) ob_get_clean();
    imagedestroy($im);

    $content = "q 595 0 0 842 0 0 cm /Im1 Do Q";

    $objects = [
        "<< /Type /Catalog /Pages 2 0 R >>",
        "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] "
            . "/Resources << /XObject << /Im1 4 0 R >> >> /Contents 5 0 R >>",
        "<< /Type /XObject /Subtype /Image /Width $w /Height $h /ColorSpace /DeviceRGB "
            . "/BitsPerComponent 8 /Filter /DCTDecode /Length " . strlen($jpeg) . " >>\nstream\n" . $jpeg . "\nendstream",
        "<< /Length " . strlen($content) . " >>\nstream\n" . $content . "endstream",
    ];

    return @file_put_contents($path, pdf_assemble($objects)) !== false;
}

function pdf_scan_font(bool $bold): ?string
{
    $candidates = $bold
        ? ['C:/Windows/Fonts/arialbd.ttf', 'C:/Windows/Fonts/calibrib.ttf', 'C:/Windows/Fonts/segoeuib.ttf']
        : ['C:/Windows/Fonts/arial.ttf', 'C:/Windows/Fonts/calibri.ttf', 'C:/Windows/Fonts/segoeui.ttf'];

    foreach ($candidates as $font) {
        if (is_file($font)) {
            return $font;
        }
    }
    return null;
}

/**
 * Assemble numbered PDF objects with a valid xref table.
 */
function pdf_assemble(array $objects): string
{
    $pdf = "%PDF-1.4\n";
    $offsets = [];
    foreach ($objects as $i => $body) {
        $offsets[$i + 1] = strlen($pdf);
        $pdf .= ($i + 1) . " 0 obj\n" . $body . "\nendobj\n";
    }

    $xrefAt = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
        $pdf .= str_pad((string) $offset, 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }

    return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n"
        . "startxref\n" . $xrefAt . "\n%%EOF";
}

function pdf_escape_demo(string $line): string
{
    $line = preg_replace('/[^\x20-\x7E]/', '?', $line) ?? $line;
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
}
