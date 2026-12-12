<?php
declare(strict_types=1);

/**
 * PDF utilities.
 *  - pdf_text(): get readable text out of a text-based PDF.
 *  - pdf_make_demo(): build a real, openable PDF (used by the demo seeder).
 *
 * Strategy: use poppler's pdftotext when available (fast, accurate),
 * otherwise fall back to a small pure-PHP reader. Scanned/image PDFs
 * return empty text on purpose — those must go to a human, never a guess.
 */

function pdf_text(string $path): string
{
    if (!is_file($path)) {
        return '';
    }

    $bin = (string) setting('pdftotext_bin', '');
    if ($bin !== '') {
        $cmd = escapeshellarg($bin) . ' -layout -enc UTF-8 ' . escapeshellarg($path) . ' - 2>&1';
        $out = @shell_exec($cmd);
        if (is_string($out) && trim($out) !== '' && strpos($out, 'Syntax Error') === false) {
            return $out;
        }
    }

    return pdf_text_fallback($path);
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
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n" . $xrefAt . "\n%%EOF";

    @file_put_contents($path, $pdf);
    $GLOBALS['__bgt_demo_pdf'] = $GLOBALS['__bgt_demo_pdf'] ?? [];
}

function pdf_escape_demo(string $line): string
{
    $line = preg_replace('/[^\x20-\x7E]/', '?', $line) ?? $line;
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
}
