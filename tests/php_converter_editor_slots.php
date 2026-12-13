<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/Converter.php';

$root = (string) ($argv[1] ?? '');
$request = [
    'source' => ['path' => 'source.txt', 'mimeType' => 'text/plain'],
    'converter' => ['id' => 'converter/convert-text', 'format' => 'txt'],
];
if (($argv[2] ?? '') === 'attempt') {
    echo json_encode(Converter::convert($request, $root));
    exit;
}
$key = 'local-editor:' . hash('sha256', realpath($root) ?: $root);
$first = PoffConverterPeerAuth::acquireExecutionSlots($key);
$second = PoffConverterPeerAuth::acquireExecutionSlots($key);
if (!is_array($first) || !is_array($second)) throw new RuntimeException('Could not reserve test slots.');
try {
    $pipes = [];
    $process = proc_open([PHP_BINARY, __FILE__, $root, 'attempt'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Could not spawn isolated conversion probe.');
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $errors !== '') throw new RuntimeException($errors);
    $blocked = json_decode($output, true);
} finally {
    PoffConverterPeerAuth::releaseExecutionSlots($first);
    PoffConverterPeerAuth::releaseExecutionSlots($second);
}
$resumed = Converter::convert($request, $root);
echo json_encode([
    'blocked' => ($blocked['ok'] ?? true) === false && ($blocked['retryAfterSeconds'] ?? 0) === 5,
    'resumed' => ($resumed['ok'] ?? false) === true,
    'exactPixelBoundary' => PoffConverterImagePolicy::dimensionsWithinBudget([10000, 4000]),
    'pixelOverflow' => PoffConverterImagePolicy::dimensionsWithinBudget([10000, 4001]),
    'edgeOverflow' => PoffConverterImagePolicy::dimensionsWithinBudget([32769, 1]),
    'unknownDimensionsRejected' => !PoffConverterImagePolicy::dimensionsWithinBudget(null),
]);
