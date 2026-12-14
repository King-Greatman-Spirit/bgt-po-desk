<?php
declare(strict_types=1);

/**
 * OCR diagnostic.
 *
 *   php tools/ocr_check.php [file.pdf]
 *
 * With no argument it uses the scanned sample. It reports whether the
 * OCR tools are found, whether plain extraction can read the document,
 * and what the app would extract from it.
 */

require __DIR__ . '/../app/bootstrap.php';

$file = $argv[1] ?? dirname(__DIR__) . '/samples/PO-2026-0413.pdf';

if (!is_file($file)) {
    fwrite(STDERR, "No such file: $file\n");
    exit(1);
}

$bins = ocr_bins();

echo "Document : $file\n";
echo "Tesseract: " . ($bins[0] ?? 'NOT FOUND') . "\n";
echo "pdftoppm : " . ($bins[1] ?? 'NOT FOUND') . "\n";
echo "pdftotext: " . (setting('pdftotext_bin') ?: 'not configured') . "\n\n";

$plain = pdf_text($file);
echo 'Plain text: ' . (pdf_is_blank($plain) ? 'none (image-only document)' : strlen($plain) . ' characters') . "\n";

$read = pdf_extract($file);
echo "Read by   : {$read['source']}\n";

$fields = extract_fields($read['text']);
echo 'PO numbers:   ' . (implode(', ', $fields['po_nos']) ?: 'none') . "\n";
echo 'Vendor codes: ' . (implode(', ', $fields['vendor_codes']) ?: 'none') . "\n";

if ($read['source'] === 'none') {
    echo "\nNothing could read this document. Install Tesseract and poppler,\n"
        . "or set their paths in Settings → Document reading.\n";
    exit(1);
}

exit(0);
