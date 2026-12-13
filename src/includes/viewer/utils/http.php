<?php

if (!defined('CMS_HTTP_MAX_RESPONSE_BYTES')) {
    define('CMS_HTTP_MAX_RESPONSE_BYTES', 16777216);
}

function cmsHttpOverrideResponse(string $globalKey, mixed ...$args): ?array
{
    $override = $GLOBALS[$globalKey] ?? null;
    if (!is_callable($override)) return null;
    $response = $override(...$args);
    return is_array($response) ? $response : null;
}

function cmsHttpPrepareTimeout(): string|false
{
    if (function_exists('set_time_limit')) @set_time_limit(CMS_HTTP_TIMEOUT_SECONDS + 30);
    $previous = ini_get('default_socket_timeout');
    if (function_exists('ini_set')) @ini_set('default_socket_timeout', (string) CMS_HTTP_TIMEOUT_SECONDS);
    return $previous;
}

function cmsHttpRestoreTimeout(string|false $previous): void
{
    if ($previous !== false && function_exists('ini_set')) @ini_set('default_socket_timeout', (string) $previous);
}

function cmsHttpNormalizeEndpoint(string $url): ?string
{
    $url = trim($url);
    $parts = parse_url($url);
    if (!is_array($parts)
        || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || trim((string) ($parts['host'] ?? '')) === '') {
        return null;
    }

    return $url;
}

function cmsHttpEndpointRejectedResponse(): array
{
    return [
        'ok' => false,
        'status' => 0,
        'statusLine' => '',
        'body' => '',
        'error' => 'Only HTTP and HTTPS endpoints are allowed.',
    ];
}

function cmsHttpStatusFromResponseHeaders(?array $headers): array
{
    $statusLine = (string) ($headers[0] ?? '');
    $status = preg_match('/\s(\d{3})\s/', $statusLine, $matches) === 1 ? (int) $matches[1] : 0;
    return [$status, $statusLine];
}

function cmsHttpReadBoundedStream(string $url, mixed $context, int $maxBytes, ?float $totalTimeoutSeconds = null): array
{
    $timeoutSeconds = max(0.001, $totalTimeoutSeconds ?? (float) CMS_HTTP_TIMEOUT_SECONDS);
    $deadline = microtime(true) + $timeoutSeconds;
    unset($http_response_header);
    $stream = @fopen($url, 'rb', false, $context);
    $headers = is_array($http_response_header ?? null) ? $http_response_header : [];
    if (!is_resource($stream)) {
        return ['body' => false, 'headers' => $headers, 'tooLarge' => false];
    }

    $body = '';
    $maxBytes = max(1, $maxBytes);
    while (!feof($stream)) {
        if (!cmsHttpSetRemainingStreamTimeout($stream, $deadline)) {
            fclose($stream);
            return ['body' => false, 'headers' => $headers, 'tooLarge' => false];
        }
        $remaining = $maxBytes + 1 - strlen($body);
        $chunk = fread($stream, min(8192, $remaining));
        if ($chunk === false) {
            fclose($stream);
            return ['body' => false, 'headers' => $headers, 'tooLarge' => false];
        }
        if ($chunk === '') {
            $metadata = stream_get_meta_data($stream);
            if (($metadata['timed_out'] ?? false) || !feof($stream)) {
                fclose($stream);
                return ['body' => false, 'headers' => $headers, 'tooLarge' => false];
            }
            break;
        }
        $metadata = stream_get_meta_data($stream);
        if (($metadata['timed_out'] ?? false) || microtime(true) >= $deadline) {
            fclose($stream);
            return ['body' => false, 'headers' => $headers, 'tooLarge' => false];
        }
        $body .= $chunk;
        if (strlen($body) > $maxBytes) {
            fclose($stream);
            return ['body' => '', 'headers' => $headers, 'tooLarge' => true];
        }
    }

    fclose($stream);
    return ['body' => $body, 'headers' => $headers, 'tooLarge' => false];
}

function cmsHttpSetRemainingStreamTimeout(mixed $stream, float $deadline): bool
{
    $remaining = $deadline - microtime(true);
    if (!is_resource($stream) || $remaining <= 0) {
        return false;
    }
    $seconds = (int) floor($remaining);
    $microseconds = (int) ceil(($remaining - $seconds) * 1000000);
    if ($microseconds >= 1000000) {
        $seconds++;
        $microseconds = 0;
    }
    return @stream_set_timeout($stream, $seconds, $microseconds);
}

function cmsHttpPost(string $url, array $headers, array $payload): array
{
    $url = cmsHttpNormalizeEndpoint($url) ?? '';
    if ($url === '') return cmsHttpEndpointRejectedResponse();
    $override = cmsHttpOverrideResponse('__poff_prompt_http_post', $url, $headers, $payload);
    if ($override !== null) return $override;
    $previousSocketTimeout = cmsHttpPrepareTimeout();

    $headerLines = array_merge(['Content-Type: application/json'], $headers);
    $payloadJson = json_encode($payload);
    try {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headerLines),
                'content' => is_string($payloadJson) ? $payloadJson : '',
                'timeout' => CMS_HTTP_TIMEOUT_SECONDS,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
        ]);
        $read = cmsHttpReadBoundedStream($url, $context, CMS_HTTP_MAX_RESPONSE_BYTES);
    } finally {
        cmsHttpRestoreTimeout($previousSocketTimeout);
    }

    [$status, $statusLine] = cmsHttpStatusFromResponseHeaders($read['headers']);

    return [
        'ok' => !$read['tooLarge'] && $read['body'] !== false && $status >= 200 && $status < 300,
        'status' => $status,
        'statusLine' => $statusLine,
        'body' => is_string($read['body']) ? $read['body'] : '',
        'error' => $read['tooLarge'] ? 'Provider response exceeds the allowed size.' : '',
    ];
}

function cmsHttpGet(string $url, array $headers = []): array
{
    $url = cmsHttpNormalizeEndpoint($url) ?? '';
    if ($url === '') return cmsHttpEndpointRejectedResponse();
    $override = cmsHttpOverrideResponse('__poff_prompt_http_get', $url, $headers);
    if ($override !== null) return $override;
    $previousSocketTimeout = cmsHttpPrepareTimeout();

    try {
        if (function_exists('curl_init')) {
            $curl = curl_init($url);
            if ($curl === false) return ['ok' => false, 'status' => 0, 'statusLine' => '', 'body' => ''];

            $responseBody = '';
            $tooLarge = false;
            $status = 0;
            $statusLine = '';
            curl_setopt_array($curl, [
                CURLOPT_HTTPGET => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_HEADER => false,
                CURLOPT_TIMEOUT => CMS_HTTP_TIMEOUT_SECONDS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_WRITEFUNCTION => function ($curlHandle, $chunk) use (&$responseBody, &$tooLarge) {
                    if (strlen($responseBody) + strlen($chunk) > CMS_HTTP_MAX_RESPONSE_BYTES) {
                        $tooLarge = true;
                        return 0;
                    }
                    $responseBody .= $chunk;
                    return strlen($chunk);
                },
                CURLOPT_HEADERFUNCTION => function ($curlHandle, $headerLine) use (&$status, &$statusLine) {
                    $trimmed = trim($headerLine);
                    if ($trimmed !== '' && preg_match('/^HTTP\/\S+\s+(\d{3})\s*(.*)$/i', $trimmed, $matches)) {
                        $status = (int) $matches[1];
                        $statusLine = $trimmed;
                    }
                    return strlen($headerLine);
                },
            ]);

            $result = curl_exec($curl);
            if ($status === 0) {
                $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            }
            if ($statusLine === '') {
                $statusLine = 'HTTP ' . $status;
            }
            $error = curl_error($curl);
            curl_close($curl);

            return [
                'ok' => $result !== false && !$tooLarge && $status >= 200 && $status < 300,
                'status' => $status,
                'statusLine' => $statusLine,
                'body' => $responseBody,
                'error' => $tooLarge ? 'Provider response exceeds the allowed size.' : $error,
            ];
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", $headers),
                'timeout' => CMS_HTTP_TIMEOUT_SECONDS,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
        ]);
        $read = cmsHttpReadBoundedStream($url, $context, CMS_HTTP_MAX_RESPONSE_BYTES);
        [$status, $statusLine] = cmsHttpStatusFromResponseHeaders($read['headers']);

        return [
            'ok' => !$read['tooLarge'] && $read['body'] !== false && $status >= 200 && $status < 300,
            'status' => $status,
            'statusLine' => $statusLine,
            'body' => is_string($read['body']) ? $read['body'] : '',
            'error' => $read['tooLarge'] ? 'Provider response exceeds the allowed size.' : '',
        ];
    } finally {
        cmsHttpRestoreTimeout($previousSocketTimeout);
    }
}

function cmsHttpGetPublic(string $url, array $headers = [], int $maxResponseBytes = 8388608): array
{
    $override = cmsHttpOverrideResponse('__poff_public_http_get', $url, $headers, $maxResponseBytes);
    if ($override !== null) return $override;

    require_once __DIR__ . '/../../Converter.php';
    $response = Converter::httpRequestPinned(
        'GET',
        $url,
        null,
        $headers,
        10,
        max(1, $maxResponseBytes)
    );

    $status = (int) ($response['status'] ?? 0);
    return [
        'ok' => (bool) ($response['ok'] ?? false),
        'status' => $status,
        'statusLine' => 'HTTP ' . $status,
        'body' => (string) ($response['body'] ?? ''),
        'error' => (string) ($response['error'] ?? ''),
    ];
}

function cmsHttpPostStream(string $url, array $headers, array $payload, ?callable $onChunk = null): array
{
    $url = cmsHttpNormalizeEndpoint($url) ?? '';
    if ($url === '') return cmsHttpEndpointRejectedResponse();
    $override = cmsHttpOverrideResponse('__poff_prompt_http_post_stream', $url, $headers, $payload, $onChunk);
    if ($override !== null) return $override;
    $previousSocketTimeout = cmsHttpPrepareTimeout();

    $headerLines = array_merge(['Content-Type: application/json'], $headers);
    $responseBody = '';
    $tooLarge = false;
    $status = 0;
    $statusLine = '';
    try {
        if (!function_exists('curl_init')) {
            $response = cmsHttpPost($url, $headers, $payload);
            $responseBody = (string) ($response['body'] ?? '');
            if (is_callable($onChunk) && $responseBody !== '') $onChunk($responseBody);
            return $response;
        }

        $curl = curl_init($url);
        if ($curl === false) return ['ok' => false, 'status' => 0, 'statusLine' => '', 'body' => ''];

        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_TIMEOUT => CMS_HTTP_TIMEOUT_SECONDS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_WRITEFUNCTION => function ($curlHandle, $chunk) use (&$responseBody, &$tooLarge, $onChunk) {
                if (strlen($responseBody) + strlen($chunk) > CMS_HTTP_MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $responseBody .= $chunk;
                if (is_callable($onChunk)) {
                    $onChunk($chunk);
                }
                return strlen($chunk);
            },
            CURLOPT_HEADERFUNCTION => function ($curlHandle, $headerLine) use (&$status, &$statusLine) {
                $trimmed = trim($headerLine);
                if ($trimmed !== '' && preg_match('/^HTTP\/\S+\s+(\d{3})\s*(.*)$/i', $trimmed, $matches)) {
                    $status = (int) $matches[1];
                    $statusLine = $trimmed;
                }
                return strlen($headerLine);
            },
        ]);

        $ok = curl_exec($curl);
        if ($status === 0) {
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        }
        if ($statusLine === '') {
            $statusLine = 'HTTP ' . $status;
        }
        $error = curl_error($curl);
        curl_close($curl);

        return [
            'ok' => $ok !== false && !$tooLarge && $status >= 200 && $status < 300,
            'status' => $status,
            'statusLine' => $statusLine,
            'body' => $responseBody,
            'error' => $tooLarge ? 'Provider response exceeds the allowed size.' : $error,
        ];
    } finally {
        cmsHttpRestoreTimeout($previousSocketTimeout);
    }
}

function cmsPromptDebugCapture(string $rootDir, array $entry): string
{
    $rootIdentity = realpath($rootDir) ?: $rootDir;
    $rootKey = substr(hash('sha256', $rootIdentity), 0, 16);
    $baseDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'poff-prompt-debug-' . $rootKey;
    if (is_link($baseDir)) {
        return '';
    }
    if (!is_dir($baseDir) && !@mkdir($baseDir, 0700)) {
        return '';
    }
    if (!is_dir($baseDir) || is_link($baseDir) || !@chmod($baseDir, 0700)) {
        return '';
    }

    $workspace = basename(rtrim($rootDir, DIRECTORY_SEPARATOR));
    $workspace = preg_replace('/[^a-z0-9._-]+/i', '-', (string) $workspace) ?: 'workspace';
    $targetPath = $baseDir . DIRECTORY_SEPARATOR . $workspace . '-last-local-prompt.json';
    $entry['capturedAt'] = date('c');
    $encoded = json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        return '';
    }

    $temporaryPath = @tempnam($baseDir, '.prompt-');
    if (!is_string($temporaryPath) || $temporaryPath === '') {
        return '';
    }
    try {
        if (realpath(dirname($temporaryPath)) !== realpath($baseDir)
            || !@chmod($temporaryPath, 0600)
            || @file_put_contents($temporaryPath, $encoded, LOCK_EX) !== strlen($encoded)
            || !@rename($temporaryPath, $targetPath)) {
            return '';
        }
        @chmod($targetPath, 0600);
        return $targetPath;
    } finally {
        if (is_file($temporaryPath)) {
            @unlink($temporaryPath);
        }
    }

}

function cmsPromptNormalizeErrorText(string $text): string
{
    $normalized = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
    $normalized = preg_replace('/sk-[A-Za-z0-9_-]{12,}/', 'sk-***', $normalized) ?? $normalized;
    $normalized = preg_replace('/AIza[0-9A-Za-z_-]{12,}/', 'AIza***', $normalized) ?? $normalized;
    $normalized = trim($normalized, " \t\n\r\0\x0B.:");
    if ($normalized === '') return '';
    if (strlen($normalized) > 220) {
        $normalized = substr($normalized, 0, 217) . '...';
    }

    return $normalized;
}

function cmsPromptExtractErrorDetail(mixed $value): string
{
    if (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed === '') return '';
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            $detail = cmsPromptExtractErrorDetail($decoded);
            if ($detail !== '') return $detail;
        }
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $trimmed, $matches)) {
            return cmsPromptNormalizeErrorText((string) $matches[1]);
        }

        return cmsPromptNormalizeErrorText($trimmed);
    }

    if (!is_array($value)) return '';

    foreach (['message', 'detail', 'error', 'details'] as $key) {
        if (array_key_exists($key, $value)) {
            $detail = cmsPromptExtractErrorDetail($value[$key]);
            if ($detail !== '') return $detail;
        }
    }

    foreach ($value as $item) {
        $detail = cmsPromptExtractErrorDetail($item);
        if ($detail !== '') return $detail;
    }

    return '';
}

function cmsFormatPromptHttpError(string $label, array $response): string
{
    $status = (int) ($response['status'] ?? 0);
    $detail = cmsPromptExtractErrorDetail($response['body'] ?? '');
    $message = $label . ' request failed';
    if ($status > 0) {
        $message .= ' (HTTP ' . $status . ')';
    }
    if ($detail !== '') {
        $message .= ': ' . $detail;
    }

    return $message . '.';
}
