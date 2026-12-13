<?php
declare(strict_types=1);

$url = (string) ($argv[1] ?? '');
$timeoutSeconds = (float) ($argv[2] ?? 0.35);
if ($url === '' || $timeoutSeconds <= 0) {
    fwrite(STDERR, "Usage: php_http_open_timeout.php <url> <seconds>\n");
    exit(2);
}

$context = stream_context_create([
    'http' => [
        'timeout' => $timeoutSeconds,
        'ignore_errors' => true,
        'follow_location' => 0,
        'max_redirects' => 0,
    ],
]);
$startedAt = microtime(true);
$stream = @fopen($url, 'rb', false, $context);
$opened = is_resource($stream);
$elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);
if ($opened) {
    fclose($stream);
}

echo json_encode([
    'opened' => $opened,
    'elapsedMs' => $elapsedMs,
], JSON_UNESCAPED_SLASHES);
