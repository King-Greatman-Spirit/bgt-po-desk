<?php
declare(strict_types=1);

/**
 * Build the spoken version of the help guide.
 *
 *   php tools/build_audio.php              # rebuild every section
 *   php tools/build_audio.php --missing    # build only sections without audio
 *   BGT_PYTHON=/path/to/python php tools/build_audio.php --missing
 *
 * Reads the narration from app/help_content.php (the same file the page uses),
 * synthesises one MP3 per section, and writes them to public/assets/audio/.
 *
 * Requirements: Python with `edge-tts` (pip install edge-tts) and internet access
 * at build time. The MP3s themselves need neither.
 */

$topics = require __DIR__ . '/../app/help_content.php';
$outDir = __DIR__ . '/../public/assets/audio';
$voice  = 'en-NG-AbeoNeural';
$onlyMissing = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--missing') {
        $onlyMissing = true;
    } elseif ($arg !== '' && $arg[0] !== '-') {
        $voice = $arg;
    }
}
$python = getenv('BGT_PYTHON') ?: 'python';

if (!is_dir($outDir) && !mkdir($outDir, 0775, true)) {
    fwrite(STDERR, "Could not create $outDir\n");
    exit(1);
}

echo "Voice: $voice\nPython: $python\n\n";

$ok = 0;
$failed = 0;
$skipped = 0;

foreach ($topics as $topic) {
    $file = $outDir . '/' . $topic['id'] . '.mp3';
    if ($onlyMissing && is_file($file) && filesize($file) > 1000) {
        printf("  skip %-12s (already built)\n", $topic['id']);
        $skipped++;
        continue;
    }
    $tmp = sys_get_temp_dir() . '/bgt-tts-' . $topic['id'] . '.txt';

    file_put_contents($tmp, $topic['speech']);

    $cmd = escapeshellarg($python) . ' -m edge_tts --voice ' . escapeshellarg($voice)
        . ' --file ' . escapeshellarg($tmp)
        . ' --write-media ' . escapeshellarg($file) . ' 2>&1';

    $output = [];
    exec($cmd, $output, $code);

    if ($code === 0 && is_file($file) && filesize($file) > 1000) {
        $seconds = trim((string) @shell_exec(
            'ffprobe -v error -show_entries format=duration -of csv=p=0 '
            . escapeshellarg($file) . ' 2>&1'
        ));
        printf("  ok   %-12s %6.1f KB  %ss\n", $topic['id'], filesize($file) / 1024, round((float) $seconds));
        $ok++;
    } else {
        printf("  FAIL %-12s %s\n", $topic['id'], implode(' ', array_slice($output, -2)));
        $failed++;
    }

    @unlink($tmp);
}

echo "\n$ok built, $skipped skipped, $failed failed.\n";
exit($failed > 0 ? 1 : 0);
