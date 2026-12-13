<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/worktypes/templates/converter/image-operation.php';

$root = (string) ($argv[1] ?? '');
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "Invalid image sequence test directory.\n");
    exit(2);
}

$sourcePath = $root . DIRECTORY_SEPARATOR . 'source.image';
$scriptPath = $root . DIRECTORY_SEPARATOR . 'fake-imagemagick';
$capturePath = $root . DIRECTORY_SEPARATOR . 'sequence-limit.txt';
if (file_put_contents($sourcePath, 'source-image') === false) {
    fwrite(STDERR, "Could not write source fixture.\n");
    exit(1);
}

$script = <<<'SCRIPT'
#!/usr/bin/env php
<?php
$temporaryPath = (string) getenv('MAGICK_TEMPORARY_PATH');
$capture = json_encode([
    'sequenceLimit' => getenv('MAGICK_LIST_LENGTH_LIMIT'),
    'temporaryDirectoryPrivate' => is_dir($temporaryPath) && ((fileperms($temporaryPath) & 0077) === 0),
    'temporaryPath' => $temporaryPath,
], JSON_UNESCAPED_SLASHES);
file_put_contents((string) getenv('POFF_IMAGE_SEQUENCE_CAPTURE'), (string) $capture);
file_put_contents((string) end($argv), 'frame-limited-image');
SCRIPT;
if (file_put_contents($scriptPath, $script) === false || !chmod($scriptPath, 0700)) {
    fwrite(STDERR, "Could not write ImageMagick process fixture.\n");
    exit(1);
}
putenv('POFF_IMAGE_SEQUENCE_CAPTURE=' . $capturePath);

$output = PoffConverterImageOperation::convertWithCli(
    $sourcePath,
    'png',
    PoffConverterImageOperation::qualityPreset('default'),
    false,
    $scriptPath,
    3
);

$captured = is_file($capturePath) ? json_decode((string) file_get_contents($capturePath), true) : null;
echo json_encode([
    'outputCreated' => $output === 'frame-limited-image',
    'sequenceLimit' => is_array($captured) ? ($captured['sequenceLimit'] ?? null) : null,
    'temporaryDirectoryPrivate' => is_array($captured) && ($captured['temporaryDirectoryPrivate'] ?? false) === true,
    'temporaryDirectoryRemoved' => is_array($captured)
        && is_string($captured['temporaryPath'] ?? null)
        && !file_exists($captured['temporaryPath']),
], JSON_UNESCAPED_SLASHES);
