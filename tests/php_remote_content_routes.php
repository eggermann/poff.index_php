<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/Converter.php';
require_once __DIR__ . '/../src/includes/viewer/render.php';
require_once __DIR__ . '/../src/mcp/helpers.php';
require_once __DIR__ . '/../src/mcp/routes/remote-content.php';
require_once __DIR__ . '/../src/mcp/routes/reconnect-node.php';
require_once __DIR__ . '/../src/mcp/routes/remote-presentation.php';

$mode = $argv[1] ?? '';
$rootDir = $argv[2] ?? '';
$path = $argv[3] ?? '';
$payloadRaw = $argv[4] ?? '';

if ($rootDir === '') {
    fwrite(STDERR, "Missing root dir\n");
    exit(1);
}

$payload = $payloadRaw !== '' ? json_decode($payloadRaw, true) : [];
if (!is_array($payload)) {
    $payload = [];
}

if ($mode === 'remote-http-probe') {
    $mockDns = is_array($payload['mockDns'] ?? null) ? $payload['mockDns'] : [];
    $GLOBALS['__poff_converter_dns_lookup'] = static function (string $host) use ($mockDns): array {
        return array_map(static fn(string $address): array => ['ip' => $address], $mockDns[$host] ?? []);
    };
    echo json_encode(mcpRemoteHttpGet((string) ($payload['url'] ?? ''), [], 1024));
    exit(0);
}

if ($mode === 'reconnect-fetch-probe') {
    $mockDns = is_array($payload['mockDns'] ?? null) ? $payload['mockDns'] : [];
    $GLOBALS['__poff_converter_dns_lookup'] = static function (string $host) use ($mockDns): array {
        return array_map(static fn(string $address): array => ['ip' => $address], $mockDns[$host] ?? []);
    };
    echo json_encode(['nodeId' => mcpFetchRemoteNodeIdentity((string) ($payload['url'] ?? ''))]);
    exit(0);
}

if ($mode === 'reconnect') {
    if (($payload['authenticated'] ?? true) === false) {
        putenv('POFF_TEST_AUTH_BYPASS=0');
    }
    $probe = array_key_exists('probeNodeId', $payload)
        ? static fn(string $url): ?string => $url === $payload['url'] ? $payload['probeNodeId'] : null
        : null;
    echo json_encode(handleReconnectNode($rootDir, $payload, $payload['method'] ?? 'POST', $probe));
    exit(0);
}

if ($mode === 'export') {
    $result = handleExportContent([
        'rootDir' => $rootDir,
        'path' => $path,
        'baseUrl' => $payload['baseUrl'] ?? '',
        'sourceId' => $payload['sourceId'] ?? '',
    ]);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'import') {
    if (isset($payload['mockResponses']) && is_array($payload['mockResponses'])) {
        $mockResponses = $payload['mockResponses'];
        $GLOBALS['__poff_mcp_remote_http_get'] = static function (string $url, array $headers) use ($mockResponses): array {
            $mockResponse = isset($mockResponses[$url]) && is_array($mockResponses[$url])
                ? $mockResponses[$url]
                : [];
            $body = array_key_exists('bodyRaw', $mockResponse)
                ? (string) $mockResponse['bodyRaw']
                : json_encode($mockResponse['body'] ?? [], JSON_UNESCAPED_SLASHES);
            return [
                'status' => (int) ($mockResponse['status'] ?? 404),
                'headers' => $headers,
                'body' => $body,
            ];
        };
    } elseif (isset($payload['mockResponse']) && is_array($payload['mockResponse'])) {
        $mockResponse = $payload['mockResponse'];
        $GLOBALS['__poff_mcp_remote_http_get'] = static function (string $url, array $headers) use ($mockResponse): array {
            return [
                'status' => (int) ($mockResponse['status'] ?? 200),
                'headers' => $headers,
                'body' => json_encode($mockResponse['body'] ?? [], JSON_UNESCAPED_SLASHES),
            ];
        };
    }

    $testBarrier = trim((string) ($payload['_testBarrier'] ?? ''));
    unset($payload['_testBarrier']);
    if ($testBarrier !== '') {
        file_put_contents($testBarrier . '.ready.' . getmypid(), 'ready');
        $deadline = microtime(true) + 10;
        while (!is_file($testBarrier . '.start') && microtime(true) < $deadline) {
            usleep(1000);
        }
        if (!is_file($testBarrier . '.start')) {
            fwrite(STDERR, "Remote import test barrier timed out.\n");
            exit(1);
        }
    }

    $result = handleImportRemote([
        'rootDir' => $rootDir,
        'path' => $path,
        'url' => (string) ($payload['url'] ?? ''),
        'sourceId' => (string) ($payload['sourceId'] ?? ''),
        'replace' => (bool) ($payload['replace'] ?? false),
        'mode' => (string) ($payload['mode'] ?? 'follow'),
        'destinationName' => (string) ($payload['destinationName'] ?? ''),
        'createPlayer' => (bool) ($payload['createPlayer'] ?? false),
    ]);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'presentation') {
    if (isset($payload['currentHost'])) {
        $_SERVER['HTTP_HOST'] = (string) $payload['currentHost'];
        $_SERVER['SERVER_PORT'] = (string) ($payload['currentPort'] ?? 80);
        if (($payload['currentScheme'] ?? 'http') === 'https') {
            $_SERVER['HTTPS'] = 'on';
        } else {
            unset($_SERVER['HTTPS']);
        }
    }
    $remoteRequests = [];
    if (isset($payload['mockResponses']) && is_array($payload['mockResponses'])) {
        $mockResponses = $payload['mockResponses'];
        $GLOBALS['__poff_mcp_remote_http_get'] = static function (
            string $url,
            array $headers,
            int $maxResponseBytes = 8388608,
            bool $allowPrivate = false
        ) use ($mockResponses, &$remoteRequests): array {
            $remoteRequests[] = [
                'url' => $url,
                'maxResponseBytes' => $maxResponseBytes,
                'allowPrivate' => $allowPrivate,
            ];
            $mockResponse = isset($mockResponses[$url]) && is_array($mockResponses[$url])
                ? $mockResponses[$url]
                : [];
            return [
                'status' => (int) ($mockResponse['status'] ?? 404),
                'headers' => $headers,
                'body' => json_encode($mockResponse['body'] ?? [], JSON_UNESCAPED_SLASHES),
            ];
        };
    }

    $result = handleRemoteWorkPresentation([
        'rootDir' => $rootDir,
        'input' => [
            'path' => $path,
            'url' => (string) ($payload['url'] ?? ''),
            'action' => (string) ($payload['action'] ?? 'inspect'),
            'confirmReplace' => (bool) ($payload['confirmReplace'] ?? false),
            'trustRemoteScript' => (bool) ($payload['trustRemoteScript'] ?? false),
        ],
    ]);
    if (!empty($payload['captureRemotePolicy'])) {
        $result['remoteRequests'] = $remoteRequests;
    }
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

fwrite(STDERR, "Unsupported mode\n");
exit(1);
