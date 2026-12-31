<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/auth.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/Converter.php';
require_once __DIR__ . '/../src/includes/viewer/render.php';
require_once __DIR__ . '/../src/mcp/helpers.php';
require_once __DIR__ . '/../src/mcp/routes/remote-content.php';
require_once __DIR__ . '/../src/mcp/routes/reconnect-node.php';
require_once __DIR__ . '/../src/mcp/routes/remote-reference-status.php';
require_once __DIR__ . '/../src/mcp/routes/remote-presentation.php';

$mode = $argv[1] ?? '';
$rootDir = $argv[2] ?? '';
$path = $argv[3] ?? '';
$payloadRaw = $argv[4] ?? '';

if ($rootDir === '') {
    fwrite(STDERR, "Missing root dir\n");
    exit(1);
}

if ($mode === 'cleanup-stage-probe') {
    $wideStage = $rootDir . DIRECTORY_SEPARATOR . '.poff-import-' . bin2hex(random_bytes(6));
    mkdir($wideStage, 0700, true);
    for ($index = 0; $index <= MCP_REMOTE_IMPORT_STAGE_MAX_ENTRIES; $index++) {
        file_put_contents($wideStage . DIRECTORY_SEPARATOR . 'entry-' . $index, 'x');
    }
    mcpRemoteRemoveTemporaryDirectory($wideStage);

    $nestedStage = $rootDir . DIRECTORY_SEPARATOR . '.poff-import-' . bin2hex(random_bytes(6));
    mkdir($nestedStage . DIRECTORY_SEPARATOR . '.layout' . DIRECTORY_SEPARATOR . 'unexpected', 0700, true);
    $nestedFile = $nestedStage . DIRECTORY_SEPARATOR . '.layout' . DIRECTORY_SEPARATOR . 'unexpected' . DIRECTORY_SEPARATOR . 'kept.txt';
    file_put_contents($nestedFile, 'preserve unsupported nested stage');
    mcpRemoteRemoveTemporaryDirectory($nestedStage);

    $source = $rootDir . '/from';
    $destination = $rootDir . '/to';
    mkdir($source . '/.layout', 0700, true);
    mkdir($destination, 0700);
    file_put_contents($source . '/note.txt', 'body');
    file_put_contents($source . '/.layout/style.css', 'body {}');
    $copied = mcpRemoteCopyImportDirectory($source, $destination)
        && file_get_contents($destination . '/note.txt') === 'body'
        && file_get_contents($destination . '/.layout/style.css') === 'body {}';
    file_put_contents($source . '/.layout/poff.node.json', 'independent');
    $blocked = $rootDir . '/blocked';
    mkdir($blocked, 0700);

    echo json_encode([
        'wideStageKept' => is_dir($wideStage),
        'wideEntryCount' => iterator_count(new FilesystemIterator($wideStage, FilesystemIterator::SKIP_DOTS)),
        'nestedStageKept' => is_dir($nestedStage),
        'nestedFileKept' => is_file($nestedFile),
        'fallbackCopy' => $copied,
        'markedCopyRefused' => !mcpRemoteCopyImportDirectory($source, $blocked) && mcpRemoteImportDirectoryIsEmpty($blocked),
    ]);
    exit(0);
}

$payload = $payloadRaw !== '' ? json_decode($payloadRaw, true) : [];
if (!is_array($payload)) {
    $payload = [];
}

if ($mode === 'recover-layout') {
    try {
        $recovered = PoffConfig::withNodeMutationLock($rootDir, static fn(): bool => true);
    } catch (Throwable) {
        $recovered = false;
    }
    $targetFile = (string) ($payload['targetFile'] ?? '');
    $layoutDir = PoffConfig::fileLayoutDir($rootDir, $targetFile);
    $config = PoffConfig::readFileConfig($rootDir, $targetFile);
    echo json_encode([
        'recovered' => $recovered,
        'work' => @file_get_contents($layoutDir . DIRECTORY_SEPARATOR . 'work.hbs'),
        'style' => @file_get_contents($layoutDir . DIRECTORY_SEPARATOR . 'style.css'),
        'configTitle' => $config['title'] ?? null,
        'presentationSource' => $config['work']['presentationSource']['url'] ?? null,
        'journalExists' => is_file($rootDir . DIRECTORY_SEPARATOR . '.works' . DIRECTORY_SEPARATOR . '.poff-layout-recovery.json'),
    ]);
    exit(0);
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

if (PHP_SAPI === 'cli' && in_array($mode, ['reconnect', 'reference-status'], true)
    && ($argv[5] ?? '') === '--editor-stdin') {
    putenv('POFF_TEST_AUTH_BYPASS=0');
    $_SERVER['HTTP_X_POFF_EDITOR_AUTH'] = trim(stream_get_contents(STDIN));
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

if ($mode === 'reference-status') {
    if (($payload['authenticated'] ?? true) === false) {
        putenv('POFF_TEST_AUTH_BYPASS=0');
    }
    $requests = [];
    $mockResponse = is_array($payload['mockResponse'] ?? null) ? $payload['mockResponse'] : [];
    $result = handleRemoteReferenceStatus(
        $rootDir,
        $payload,
        (string) ($payload['method'] ?? 'POST'),
        static function (string $url) use (&$requests, $mockResponse): array {
            $requests[] = $url;
            return [
                'ok' => (bool) ($mockResponse['ok'] ?? true),
                'status' => (int) ($mockResponse['status'] ?? 200),
                'body' => array_key_exists('rawBody', $mockResponse)
                    ? (string) $mockResponse['rawBody']
                    : json_encode($mockResponse['body'] ?? [], JSON_UNESCAPED_SLASHES),
            ];
        }
    );
    echo json_encode(['result' => $result, 'requests' => $requests], JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'export') {
    if (isset($payload['_testPauseAfterExportProjection']) && is_array($payload['_testPauseAfterExportProjection'])) {
        $readyPath = (string) ($payload['_testPauseAfterExportProjection']['readyPath'] ?? '');
        $releasePath = (string) ($payload['_testPauseAfterExportProjection']['releasePath'] ?? '');
        $GLOBALS['__poff_remote_export_after_projection'] = static function () use ($readyPath, $releasePath): void {
            if ($readyPath !== '') {
                file_put_contents($readyPath, 'ready');
            }
            $deadline = microtime(true) + 10;
            while ($releasePath !== '' && !is_file($releasePath) && microtime(true) < $deadline) {
                usleep(1000);
            }
            if ($releasePath === '' || !is_file($releasePath)) {
                throw new RuntimeException('Timed out waiting to release export snapshot test barrier.');
            }
        };
    }
    if (!empty($payload['_testReplaceWorkBeforeIdentityCommit'])) {
        $GLOBALS['__poff_remote_export_before_identity_commit'] = static function (
            string $nodeRoot,
            string $relativePath,
            string $targetDir
        ): void {
            PoffConfig::withNodeMutationLock($nodeRoot, static function () use ($nodeRoot, $relativePath, $targetDir): void {
                $movedDir = $nodeRoot . DIRECTORY_SEPARATOR . 'albums-before-replacement';
                if ($relativePath !== 'albums' || !rename($targetDir, $movedDir)
                    || !mkdir($targetDir)
                    || file_put_contents(PoffConfig::configPath($targetDir), json_encode([
                        'id' => 'poff_replacement_folder',
                        'folderName' => 'albums',
                        'tree' => [],
                    ])) === false) {
                    throw new RuntimeException('Could not simulate Folder Move during export.');
                }
            });
        };
    }
    if (!empty($payload['_testRotateNodeBeforeIdentityCommit'])) {
        $GLOBALS['__poff_remote_export_before_identity_commit'] = static function (string $nodeRoot): void {
            PoffNodeIdentity::rotate($nodeRoot);
        };
    }
    $baseUrl = trim((string) ($payload['baseUrl'] ?? ''));
    if ($baseUrl === '') {
        $baseUrl = mcpRequestExportBaseUrl();
    }
    $result = handleExportContent([
        'rootDir' => $rootDir,
        'path' => $path,
        'nodeId' => $payload['nodeId'] ?? '',
        'workId' => $payload['workId'] ?? '',
        'baseUrl' => $baseUrl,
        'sourceId' => $payload['sourceId'] ?? '',
    ]);
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'import') {
    $crashImportAt = trim((string) ($payload['_crashImportAt'] ?? ''));
    $importStageBarrier = trim((string) ($payload['_importStageBarrier'] ?? ''));
    $localNodeIdBeforeMountCommit = PoffNodeIdentity::normalizeId($payload['_localNodeIdBeforeMountCommit'] ?? null);
    unset($payload['_crashImportAt'], $payload['_importStageBarrier'], $payload['_localNodeIdBeforeMountCommit']);
    if ($localNodeIdBeforeMountCommit !== '') {
        $GLOBALS['__poff_remote_before_mount_commit'] = static function (string $nodeRoot) use ($localNodeIdBeforeMountCommit): void {
            PoffConfig::withNodeMutationLock($nodeRoot, static function () use ($nodeRoot, $localNodeIdBeforeMountCommit): void {
                $writeError = mcpWriteJsonFile(PoffNodeIdentity::path($nodeRoot), [
                    'schemaVersion' => 1,
                    'id' => $localNodeIdBeforeMountCommit,
                    'createdAt' => date('c'),
                ]);
                if ($writeError !== null) {
                    throw new RuntimeException('Could not simulate Node identity change before mount commit.');
                }
            });
        };
    }
    if ($crashImportAt !== '' || $importStageBarrier !== '') {
        $GLOBALS['__poff_remote_import_stage_hook'] = static function (string $point) use ($crashImportAt, $importStageBarrier): void {
            if ($crashImportAt === $point) {
                exit(74);
            }
            if ($importStageBarrier !== '' && $point === 'stage-ready') {
                file_put_contents($importStageBarrier . '.ready.' . getmypid(), 'ready');
                $deadline = microtime(true) + 10;
                while (!is_file($importStageBarrier . '.start') && microtime(true) < $deadline) {
                    usleep(1000);
                }
                if (!is_file($importStageBarrier . '.start')) {
                    fwrite(STDERR, "Remote import stage test barrier timed out.\n");
                    exit(1);
                }
            }
        };
    }
    if (($payload['simulateShortWrite'] ?? false) === true) {
        $GLOBALS['__poff_mcp_remote_copy_writer'] = static function (string $path, string $contents): int|false {
            return file_put_contents($path, substr($contents, 0, max(0, strlen($contents) - 1)));
        };
    }
    $mockResponseBarrier = trim((string) ($payload['_mockResponseBarrier'] ?? ''));
    unset($payload['_mockResponseBarrier']);
    $waitForMockResponse = static function () use ($mockResponseBarrier): void {
        if ($mockResponseBarrier === '') {
            return;
        }
        file_put_contents($mockResponseBarrier . '.ready.' . getmypid(), 'ready');
        $deadline = microtime(true) + 10;
        while (!is_file($mockResponseBarrier . '.start') && microtime(true) < $deadline) {
            usleep(1000);
        }
        if (!is_file($mockResponseBarrier . '.start')) {
            fwrite(STDERR, "Remote response test barrier timed out.\n");
            exit(1);
        }
    };
    $remoteRequests = [];
    if (isset($payload['mockResponses']) && is_array($payload['mockResponses'])) {
        $mockResponses = $payload['mockResponses'];
        $GLOBALS['__poff_mcp_remote_http_get'] = static function (string $url, array $headers) use ($mockResponses, $waitForMockResponse, &$remoteRequests): array {
            $waitForMockResponse();
            $remoteRequests[] = $url;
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
        $GLOBALS['__poff_mcp_remote_http_get'] = static function (string $url, array $headers) use ($mockResponse, $waitForMockResponse, &$remoteRequests): array {
            $waitForMockResponse();
            $remoteRequests[] = $url;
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
        ...array_intersect_key($payload, ['destinationWorkId' => true]),
        'rootDir' => $rootDir,
        'path' => $path,
        'url' => (string) ($payload['url'] ?? ''),
        'sourceId' => (string) ($payload['sourceId'] ?? ''),
        'replace' => (bool) ($payload['replace'] ?? false),
        'mode' => (string) ($payload['mode'] ?? 'follow'),
        'mountPath' => (string) ($payload['mountPath'] ?? ''),
        'destinationName' => (string) ($payload['destinationName'] ?? ''),
        'createPlayer' => (bool) ($payload['createPlayer'] ?? false),
    ]);
    if (!empty($payload['captureRemoteRequests'])) {
        $result['remoteRequests'] = $remoteRequests;
    }
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'presentation') {
    $crashAfterLayoutFile = trim((string) ($payload['_crashPresentationAfterLayoutFile'] ?? ''));
    $crashDuringBackup = !empty($payload['_crashPresentationDuringBackup']);
    $crashAfterCommit = !empty($payload['_crashPresentationAfterConfigCommit']);
    unset($payload['_crashPresentationAfterLayoutFile'], $payload['_crashPresentationDuringBackup'], $payload['_crashPresentationAfterConfigCommit']);
    if ($crashAfterLayoutFile !== '' || $crashDuringBackup) {
        $GLOBALS['__poff_remote_presentation_after_publish'] = static function (string $path) use ($crashAfterLayoutFile, $crashDuringBackup): void {
            if ($crashDuringBackup && str_contains($path, '.poff-presentation-backup-stage-')) {
                exit(74);
            }
            if (str_ends_with($path, '.layout' . DIRECTORY_SEPARATOR . $crashAfterLayoutFile)) {
                exit(74);
            }
        };
    }
    if ($crashAfterCommit) {
        $GLOBALS['__poff_remote_presentation_after_config_commit'] = static function (): void {
            exit(75);
        };
    }
    if (($payload['simulateShortWrite'] ?? false) === true) {
        $GLOBALS['__poff_mcp_remote_presentation_writer'] = static function (string $path, string $contents): int|false {
            return file_put_contents($path, substr($contents, 0, max(0, strlen($contents) - 1)), LOCK_EX);
        };
    }
    if (isset($payload['currentHost'])) {
        $_SERVER['HTTP_HOST'] = (string) $payload['currentHost'];
        $_SERVER['SERVER_PORT'] = (string) ($payload['currentPort'] ?? 80);
        if (($payload['currentScheme'] ?? 'http') === 'https') {
            $_SERVER['HTTPS'] = 'on';
        } else {
            unset($_SERVER['HTTPS']);
        }
        if (isset($payload['currentRequestScheme'])) {
            $_SERVER['REQUEST_SCHEME'] = (string) $payload['currentRequestScheme'];
        } else {
            unset($_SERVER['REQUEST_SCHEME']);
        }
    }
    $remoteRequests = [];
    $mockResponseBarrier = trim((string) ($payload['_mockResponseBarrier'] ?? ''));
    unset($payload['_mockResponseBarrier']);
    $waitForMockResponse = static function () use ($mockResponseBarrier): void {
        if ($mockResponseBarrier === '') {
            return;
        }
        file_put_contents($mockResponseBarrier . '.ready.' . getmypid(), 'ready');
        $deadline = microtime(true) + 10;
        while (!is_file($mockResponseBarrier . '.start') && microtime(true) < $deadline) {
            usleep(1000);
        }
        if (!is_file($mockResponseBarrier . '.start')) {
            fwrite(STDERR, "Remote presentation test barrier timed out.\n");
            exit(1);
        }
    };
    if (isset($payload['mockResponses']) && is_array($payload['mockResponses'])) {
        $mockResponses = $payload['mockResponses'];
        $GLOBALS['__poff_mcp_remote_http_get'] = static function (
            string $url,
            array $headers,
            int $maxResponseBytes = 8388608,
            bool $allowPrivate = false
        ) use ($mockResponses, &$remoteRequests, $waitForMockResponse): array {
            $waitForMockResponse();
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
        'requestOrigin' => [
            'host' => trim((string) ($_SERVER['HTTP_HOST'] ?? '')),
            'scheme' => cmsRequestScheme(),
        ],
        'input' => [
            'path' => $path,
            'url' => (string) ($payload['url'] ?? ''),
            'action' => (string) ($payload['action'] ?? 'inspect'),
            'confirmReplace' => $payload['confirmReplace'] ?? false,
            'trustRemoteScript' => $payload['trustRemoteScript'] ?? false,
            ...array_intersect_key($payload, ['reviewRevision' => true]),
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
