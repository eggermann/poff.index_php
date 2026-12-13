<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/worktypes/templates/converter/image-operation.php';

$script = (string) ($argv[1] ?? '');
$startedPath = (string) ($argv[2] ?? '');
$latePath = (string) ($argv[3] ?? '');
$timeoutSeconds = filter_var($argv[4] ?? null, FILTER_VALIDATE_INT);
if ($script === '' || $startedPath === '' || $latePath === '' || !is_int($timeoutSeconds)) {
    fwrite(STDERR, "Usage: php_image_cli_timeout.php <script> <started> <late> <seconds>\n");
    exit(2);
}

$sourcePath = dirname($startedPath) . DIRECTORY_SEPARATOR . 'source.bin';
file_put_contents($sourcePath, 'image fixture');
putenv('POFF_IMAGE_TEST_STARTED=' . $startedPath);
$startedAt = microtime(true);
$output = PoffConverterImageOperation::convertWithCli(
    $sourcePath,
    'png',
    PoffConverterImageOperation::qualityPreset('default'),
    false,
    $script,
    $timeoutSeconds
);
echo json_encode([
    'timedOut' => $output === null,
    'elapsedMs' => (int) round((microtime(true) - $startedAt) * 1000),
    'sourceWasPreserved' => file_get_contents($sourcePath) === 'image fixture',
    'lateOutputExists' => is_file($latePath),
]);
