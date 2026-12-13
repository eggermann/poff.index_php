<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/mcp/routes/prompt-template.php';
require_once __DIR__ . '/../src/includes/Converter/Remote.php';

$url = (string) ($argv[1] ?? '');
$timeoutSeconds = (float) ($argv[2] ?? 0.35);
if ($url === '' || $timeoutSeconds <= 0) {
    fwrite(STDERR, "Usage: php_http_stream_deadline.php <url> <seconds>\n");
    exit(2);
}

$makeContext = static fn () => stream_context_create([
    'http' => [
        'method' => 'GET',
        'timeout' => max(0.001, $timeoutSeconds),
        'ignore_errors' => true,
        'follow_location' => 0,
        'max_redirects' => 0,
    ],
]);

$startedAt = microtime(true);
$viewerResult = cmsHttpReadBoundedStream($url, $makeContext(), 1024, $timeoutSeconds);
$viewerElapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

$startedAt = microtime(true);
$promptDeadline = $startedAt + $timeoutSeconds;
$promptStream = @fopen($url, 'rb', false, $makeContext());
$promptResult = mcpPromptReadBoundedStream($promptStream, 1024, $promptDeadline);
if (is_resource($promptStream)) {
    fclose($promptStream);
}
$promptElapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

class ConverterRemoteStreamDeadlineHarness
{
    use ConverterRemote;

    private static function statusFromHeaders(array $headers): int
    {
        foreach ($headers as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', (string) $header, $matches)) {
                return (int) $matches[1];
            }
        }
        return 0;
    }
}

$method = new ReflectionMethod(ConverterRemoteStreamDeadlineHarness::class, 'readHttpResponse');
$method->setAccessible(true);
$startedAt = microtime(true);
$remoteResult = $method->invoke(null, $url, $makeContext(), 1024, $timeoutSeconds);
$remoteElapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

echo json_encode([
    'viewerTimedOut' => $viewerResult['body'] === false,
    'viewerElapsedMs' => $viewerElapsedMs,
    'promptTimedOut' => $promptResult['body'] === false,
    'promptElapsedMs' => $promptElapsedMs,
    'converterTimedOut' => $remoteResult['body'] === false,
    'converterElapsedMs' => $remoteElapsedMs,
], JSON_UNESCAPED_SLASHES);
