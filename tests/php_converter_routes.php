<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/Converter.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/mcp/helpers.php';
require_once __DIR__ . '/../src/mcp/routes/converters.php';
require_once __DIR__ . '/../src/mcp/routes/convert.php';
require_once __DIR__ . '/../src/mcp/routes/converter-network.php';
require_once __DIR__ . '/../src/mcp/routes/create-converter.php';
require_once __DIR__ . '/../src/mcp/routes/converter-prompt.php';

$mode = $argv[1] ?? '';
$rootDir = $argv[2] ?? '';
$payloadRaw = $argv[3] ?? '';
$payload = $payloadRaw !== '' ? json_decode($payloadRaw, true) : [];
if (!is_array($payload)) {
    $payload = [];
}
if ($mode === 'bulk-output-budget') {
    $limit = MCP_BULK_CONVERT_MAX_OUTPUT_BYTES;
    echo json_encode([
        'limit' => $limit,
        'exactLimitFits' => mcpBulkConvertOutputFits($limit, 0),
        'oneByteOverLimitFits' => mcpBulkConvertOutputFits($limit + 1, 0),
        'outputAfterLimitFits' => mcpBulkConvertOutputFits(1, $limit),
        'remainingByteFits' => mcpBulkConvertOutputFits(1, $limit - 1),
        'negativeOutputFits' => mcpBulkConvertOutputFits(-1, 0),
        'negativeUsedFits' => mcpBulkConvertOutputFits(0, -1),
    ]);
    exit(0);
}
if (($payload['_testExpireBulkConvert'] ?? false) === true) {
    unset($payload['_testExpireBulkConvert']);
    $clockCalls = 0;
    $GLOBALS['__poff_mcp_bulk_convert_clock'] = static function () use (&$clockCalls): int {
        return $clockCalls++ === 0 ? 1000000000 : 241000000000;
    };
}

if ($mode === 'peer-nonce-concurrent') {
    putenv('POFF_CONVERTER_REPLAY_FILE=' . (string) ($payload['replayFile'] ?? ''));
    $readyPath = (string) ($payload['readyPath'] ?? '');
    $otherReadyPath = (string) ($payload['otherReadyPath'] ?? '');
    if ($readyPath === '' || $otherReadyPath === '') {
        fwrite(STDERR, "Concurrent nonce probe requires readiness paths.\n");
        exit(2);
    }
    file_put_contents($readyPath, 'ready', LOCK_EX);
    $deadline = microtime(true) + 5;
    while (!is_file($otherReadyPath) && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($otherReadyPath)) {
        fwrite(STDERR, "Concurrent nonce probe timed out before both workers were ready.\n");
        exit(3);
    }
    echo json_encode([
        'accepted' => PoffConverterPeerAuth::consumeNonce('race-peer', str_repeat('a', 32)),
    ]);
    exit(0);
}

if (in_array($mode, ['peer-execution-slot-worker', 'peer-execution-slot-probe'], true)) {
    $peerId = (string) ($payload['peerId'] ?? '');
    $slots = PoffConverterPeerAuth::acquireExecutionSlots($peerId);
    if ($slots === false) {
        echo json_encode(['acquired' => false]);
        exit(0);
    }

    if ($mode === 'peer-execution-slot-probe') {
        PoffConverterPeerAuth::releaseExecutionSlots($slots);
        echo json_encode(['acquired' => true]);
        exit(0);
    }

    $readyPath = (string) ($payload['readyPath'] ?? '');
    $releasePath = (string) ($payload['releasePath'] ?? '');
    if ($readyPath === '' || $releasePath === '') {
        PoffConverterPeerAuth::releaseExecutionSlots($slots);
        fwrite(STDERR, "Execution slot worker requires ready and release paths.\n");
        exit(2);
    }
    file_put_contents($readyPath, 'ready', LOCK_EX);
    $deadline = microtime(true) + 8;
    while (!is_file($releasePath) && microtime(true) < $deadline) {
        usleep(1000);
    }
    PoffConverterPeerAuth::releaseExecutionSlots($slots);
    echo json_encode(['acquired' => true, 'released' => is_file($releasePath)]);
    exit(0);
}

if (($payload['testUnavailableImagick'] ?? false) === true) {
    if (class_exists('Imagick')) {
        echo json_encode(['testSkipped' => true]);
        exit(0);
    }
    class Imagick {}
    unset($payload['testUnavailableImagick']);
}

if ($mode === 'direct-grain-format') {
    require_once __DIR__ . '/../src/includes/worktypes/templates/converter/convert-pageoff-remote-image/converter.php';
    require_once __DIR__ . '/../src/includes/worktypes/templates/converter/convert-pageoff-remote-text/converter.php';
    require_once __DIR__ . '/../src/includes/worktypes/templates/converter/convert-text-editor/converter.php';
    $handler = match ($payload['grain'] ?? '') {
        'image' => 'pageoffRemoteImageConverterHandle',
        'text' => 'pageoffRemoteTextConverterHandle',
        'editor' => 'textEditorConverterHandle',
        default => null,
    };
    echo json_encode($handler !== null ? $handler($payload) : ['ok' => false]);
    exit(0);
}

if ($mode === 'direct-execution-time-limit') {
    require_once __DIR__ . '/../src/includes/worktypes/templates/converter/peer-auth.php';
    PoffConverterPeerAuth::requireExecutionTimeLimit();
    echo json_encode(['ok' => true]);
    exit(0);
}

if ($mode === 'peer-execution-slots') {
    $peerA = 'concurrency-a-' . bin2hex(random_bytes(8));
    $peerB = 'concurrency-b-' . bin2hex(random_bytes(8));
    $peerC = 'concurrency-c-' . bin2hex(random_bytes(8));
    $slots = [];
    try {
        $slots['a1'] = PoffConverterPeerAuth::acquireExecutionSlots($peerA);
        $slots['a2'] = PoffConverterPeerAuth::acquireExecutionSlots($peerA);
        $samePeerLimit = PoffConverterPeerAuth::acquireExecutionSlots($peerA);
        $slots['b1'] = PoffConverterPeerAuth::acquireExecutionSlots($peerB);
        $slots['b2'] = PoffConverterPeerAuth::acquireExecutionSlots($peerB);
        $globalLimit = PoffConverterPeerAuth::acquireExecutionSlots($peerC);
        if (is_array($slots['a1'])) {
            PoffConverterPeerAuth::releaseExecutionSlots($slots['a1']);
        }
        unset($slots['a1']);
        $capacityReturns = PoffConverterPeerAuth::acquireExecutionSlots($peerC);
        if (is_array($capacityReturns)) {
            $slots['c1'] = $capacityReturns;
        }
        echo json_encode([
            'perPeerSlots' => is_array($slots['a2']) && is_array($slots['b1']) && is_array($slots['b2']),
            'samePeerDenied' => $samePeerLimit === false,
            'globalDenied' => $globalLimit === false,
            'releasedSlotReused' => is_array($capacityReturns),
        ], JSON_THROW_ON_ERROR);
    } finally {
        foreach ($slots as $activeSlots) {
            if (is_array($activeSlots)) {
                PoffConverterPeerAuth::releaseExecutionSlots($activeSlots);
            }
        }
        if (is_array($samePeerLimit)) {
            PoffConverterPeerAuth::releaseExecutionSlots($samePeerLimit);
        }
        if (is_array($globalLimit)) {
            PoffConverterPeerAuth::releaseExecutionSlots($globalLimit);
        }
    }
    exit(0);
}

if ($mode === 'execution-time-limits') {
    echo json_encode([
        'local' => Converter::convert([], $rootDir),
        'offered' => Converter::convertOffered([], $rootDir),
    ], JSON_UNESCAPED_SLASHES);
    exit(0);
}

function createOptedInNetworkConverterFixture(string $engine = 'imagemagick', array $defaults = [], array $ui = []): string
{
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-converter-optin-' . bin2hex(random_bytes(8));
    $folder = $root . DIRECTORY_SEPARATOR . 'poff' . DIRECTORY_SEPARATOR . 'converters' . DIRECTORY_SEPARATOR . 'convert-image';
    if (!mkdir($folder, 0700, true)) {
        throw new RuntimeException('Unable to create converter test fixture.');
    }
    file_put_contents($folder . DIRECTORY_SEPARATOR . 'converter.json', json_encode([
        'type' => 'converter',
        'name' => 'convert-image',
        'label' => 'Convert Image',
        'accepts' => ['image/*'],
        'outputs' => ['image/webp', 'image/jpeg', 'image/png'],
        'formats' => ['webp', 'jpeg', 'png'],
        'engine' => $engine,
        'enabled' => true,
        'network' => ['publish' => true],
        'defaults' => array_replace(['format' => 'png', 'quality' => 'default'], $defaults),
        'ui' => $ui,
    ], JSON_UNESCAPED_SLASHES));
    return $root;
}

function removeConverterTestDirectory(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {
            removeConverterTestDirectory($entry->getPathname());
        } else {
            @unlink($entry->getPathname());
        }
    }
    @rmdir($path);
}

function signTestConverterPeerRequest(array $requestPayload, string $replayFile, int $timestampOffset = 0): void
{
    $peerId = 'test-consumer';
    $secret = 'test-shared-secret-32-bytes-long';
    $timestamp = (string) (time() + $timestampOffset);
    $nonce = bin2hex(random_bytes(16));
    putenv('POFF_CONVERTER_TRUSTED_PEERS=' . json_encode([$peerId => $secret]));
    putenv('POFF_CONVERTER_REPLAY_FILE=' . $replayFile);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_POFF_NODE_ID'] = $peerId;
    $_SERVER['HTTP_X_POFF_TIMESTAMP'] = $timestamp;
    $_SERVER['HTTP_X_POFF_NONCE'] = $nonce;
    $_SERVER['HTTP_X_POFF_SIGNATURE'] = Converter::peerRequestSignature($requestPayload, $timestamp, $nonce, $secret);
}

if ($mode === 'atomic-replace') {
    $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-converter-atomic-' . bin2hex(random_bytes(6));
    mkdir($directory, 0700);
    $target = $directory . DIRECTORY_SEPARATOR . 'result.txt';
    $outside = $directory . DIRECTORY_SEPARATOR . 'outside.txt';
    $link = $directory . DIRECTORY_SEPARATOR . 'linked.txt';
    $readOnly = $directory . DIRECTORY_SEPARATOR . 'read-only.txt';
    file_put_contents($target, 'before');
    chmod($target, 0640);
    file_put_contents($outside, 'outside-before');
    file_put_contents($readOnly, 'read-only-before');
    chmod($readOnly, 0440);

    $replace = new ReflectionMethod(Converter::class, 'replaceExistingFileAtomically');
    $replace->setAccessible(true);
    $regularWritten = $replace->invoke(null, $target, 'after');
    $modePreserved = (fileperms($target) & 0777) === 0640;
    $regularContentMatches = $regularWritten && file_get_contents($target) === 'after';
    $linkCreated = symlink($outside, $link);
    $linkRejected = !$replace->invoke(null, $link, 'should-not-write');
    $linkPreserved = is_link($link) && file_get_contents($outside) === 'outside-before';
    $readOnlyRejected = !$replace->invoke(null, $readOnly, 'should-not-write');
    $readOnlyPreserved = file_get_contents($readOnly) === 'read-only-before';

    @unlink($link);
    @unlink($target);
    @unlink($outside);
    @chmod($readOnly, 0600);
    @unlink($readOnly);
    @rmdir($directory);
    echo json_encode([
        'regularWritten' => $regularContentMatches,
        'modePreserved' => $modePreserved,
        'linkCreated' => $linkCreated,
        'linkRejected' => $linkRejected,
        'linkPreserved' => $linkPreserved,
        'readOnlyRejected' => $readOnlyRejected,
        'readOnlyPreserved' => $readOnlyPreserved,
    ]);
    exit(0);
}

if ($mode === 'outbound-request-size') {
    $encoder = new ReflectionMethod(Converter::class, 'encodeBoundedJson');
    $encoder->setAccessible(true);
    $smallPayload = ['x' => '1234'];
    echo json_encode([
        'configuredLimit' => Converter::MAX_REMOTE_REQUEST_BYTES,
        'atLimit' => $encoder->invoke(null, $smallPayload, 12),
        'overLimit' => $encoder->invoke(null, $smallPayload, 11),
    ], JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'available') {
    echo json_encode(Converter::availableFor(
        (string) ($payload['mimeType'] ?? ''),
        (string) ($payload['kind'] ?? ''),
        (string) ($payload['extension'] ?? ''),
        $rootDir
    ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'discover') {
    echo json_encode(Converter::discover($rootDir), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'ensure-default') {
    echo json_encode(Converter::ensureDefaultConverterFolder(
        $rootDir,
        (string) ($payload['name'] ?? 'convert-image')
    ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'ensure-visible') {
    echo json_encode(Converter::ensureVisibleConverterFolder(
        $rootDir,
        (string) ($payload['name'] ?? 'convert-image')
    ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'discovery-metrics') {
    $method = new ReflectionMethod(Converter::class, 'discoverySnapshot');
    echo json_encode($method->invoke(null, $rootDir)['metrics'], JSON_THROW_ON_ERROR);
    exit(0);
}

if ($mode === 'template-package') {
    echo json_encode(Converter::templatePackage($payload['converter'] ?? '', $rootDir), JSON_THROW_ON_ERROR);
    exit(0);
}

if ($mode === 'normalize') {
    echo json_encode(Converter::normalizeSelectedConverter($payload), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'build-payload') {
    echo json_encode(Converter::buildPayload(
        is_array($payload['source'] ?? null) ? $payload['source'] : [],
        is_array($payload['converter'] ?? null) ? $payload['converter'] : []
    ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'converter-prompt') {
    echo json_encode(handleConverterPrompt([
        'rootDir' => $rootDir,
        'path' => (string) ($payload['path'] ?? ''),
    ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'create-converter') {
    $failure = $payload['_testStarterWriteFailure'] ?? null;
    unset($payload['_testStarterWriteFailure']);
    if ($failure === 'after-stage-mkdir') {
        $GLOBALS['__poff_converter_install_stage_hook'] = static function (): never {
            echo json_encode(['interrupted' => true]);
            exit(0);
        };
    }
    if (in_array($failure, ['short-write', 'interrupted'], true)) {
        $GLOBALS['__poff_config_json_writer'] = static function (string $temporaryPath, string $config) use ($failure): int|false {
            $written = file_put_contents($temporaryPath, substr($config, 0, 10));
            if ($failure === 'interrupted') {
                echo json_encode(['interrupted' => true]);
                exit(0);
            }
            return $written;
        };
    }
    echo json_encode(handleCreateConverter([
        'rootDir' => $rootDir,
        'path' => (string) ($payload['path'] ?? ''),
        'payload' => $payload,
    ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'save') {
    echo json_encode(handleSaveConvertedWork([
        'rootDir' => $rootDir,
        'payload' => $payload,
    ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'convert-core') {
    echo json_encode(Converter::convert($payload, $rootDir), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'convert') {
    $mockHttpPost = $payload['mockHttpPost'] ?? null;
    $captureRemotePayload = (bool) ($payload['captureRemotePayload'] ?? false);
    $capturedRemotePayload = null;
    if (is_array($mockHttpPost)) {
        $GLOBALS['__poff_converter_http_post'] = static function (string $url, array $headers, array $requestPayload) use ($mockHttpPost, &$capturedRemotePayload): array {
            $capturedRemotePayload = $requestPayload;
            return [
                'ok' => (bool) ($mockHttpPost['ok'] ?? true),
                'status' => (int) ($mockHttpPost['status'] ?? 200),
                'body' => json_encode($mockHttpPost['body'] ?? [], JSON_UNESCAPED_SLASHES),
            ];
        };
        unset($payload['mockHttpPost']);
    }
    unset($payload['captureRemotePayload']);
    $result = handleConvert([
        'rootDir' => $rootDir,
        'payload' => $payload,
    ]);
    if ($captureRemotePayload) {
        $result['_capturedRemotePayload'] = $capturedRemotePayload;
    }
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'offers') {
    $networkFixture = ($payload['testNetworkPublishOptIn'] ?? false) === true
        ? createOptedInNetworkConverterFixture(
            'imagemagick',
            is_array($payload['testOfferDefaults'] ?? null) ? $payload['testOfferDefaults'] : [],
            is_array($payload['testOfferUi'] ?? null) ? $payload['testOfferUi'] : []
        )
        : '';
    unset($payload['testNetworkPublishOptIn']);
    unset($payload['testOfferDefaults'], $payload['testOfferUi']);
    if (($payload['enableImageMagickCli'] ?? false) === true) {
        putenv('POFF_ENABLE_IMAGEMAGICK_CLI=1');
        unset($payload['enableImageMagickCli']);
    }
    echo json_encode(handleConverterOffers([
        'rootDir' => $networkFixture !== '' ? $networkFixture : $rootDir,
        'input' => $payload,
        'nodeUrl' => (string) ($payload['nodeUrl'] ?? 'https://provider.example/index.php'),
        'nodeId' => (string) ($payload['nodeId'] ?? 'provider-example'),
    ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    removeConverterTestDirectory($networkFixture);
    exit(0);
}

if ($mode === 'remote-catalog') {
    if (isset($payload['mockCatalog']) && is_array($payload['mockCatalog'])) {
        $mockCatalog = $payload['mockCatalog'];
        $GLOBALS['__poff_converter_catalog_post'] = static function (string $url, array $requestPayload) use ($mockCatalog): array {
            return [
                'ok' => true,
                'status' => 200,
                'body' => json_encode($mockCatalog, JSON_UNESCAPED_SLASHES),
            ];
        };
        unset($payload['mockCatalog']);
    }
    echo json_encode(handleRemoteConverters([
        'rootDir' => $rootDir,
        'input' => $payload,
    ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'register-node') {
    $mockRegistry = is_array($payload['mockRegistry'] ?? null) ? $payload['mockRegistry'] : [];
    $captured = [];
    $GLOBALS['__poff_registry_post'] = static function (string $url, array $requestPayload) use ($mockRegistry, &$captured): array {
        $captured = [
            'url' => $url,
            'payload' => $requestPayload,
        ];
        return [
            'ok' => (bool) ($mockRegistry['ok'] ?? true),
            'status' => (int) ($mockRegistry['status'] ?? 200),
            'body' => json_encode($mockRegistry['body'] ?? [
                'allowed' => true,
                'pendingApproval' => true,
                'uploaded' => [['pendingApproval' => true]],
            ], JSON_UNESCAPED_SLASHES),
        ];
    };
    unset($payload['mockRegistry']);
    $result = handleRegisterPoffNode([
        'rootDir' => $rootDir,
        'input' => $payload,
    ]);
    $result['_capturedRegistry'] = $captured;
    echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if (in_array($mode, ['convert-offered', 'convert-offered-unsigned', 'peer-auth-replay', 'peer-auth-expired', 'peer-auth-tampered', 'peer-auth-duplicate-secret', 'peer-auth-key-rotation'], true)) {
    $networkFixture = ($payload['testNetworkPublishOptIn'] ?? false) === true
        ? createOptedInNetworkConverterFixture()
        : '';
    unset($payload['testNetworkPublishOptIn']);
    if (($payload['enableImageMagickCli'] ?? false) === true) {
        putenv('POFF_ENABLE_IMAGEMAGICK_CLI=1');
        unset($payload['enableImageMagickCli']);
    }
    $timestampOffset = (int) ($payload['testPeerTimestampOffset'] ?? 0);
    unset($payload['testPeerTimestampOffset']);
    $replayFile = tempnam(sys_get_temp_dir(), 'poff-converter-replay-test-');
    if ($mode !== 'convert-offered-unsigned') {
        signTestConverterPeerRequest($payload, (string) $replayFile, $timestampOffset);
    }
    if ($mode === 'peer-auth-replay') {
        $result = [
            'first' => mcpConverterAuthenticatePeer($payload),
            'second' => mcpConverterAuthenticatePeer($payload),
        ];
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        @unlink($replayFile);
        removeConverterTestDirectory($networkFixture);
        exit(0);
    }
    if ($mode === 'peer-auth-expired') {
        $result = mcpConverterAuthenticatePeer($payload);
        echo json_encode(['authenticated' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        @unlink($replayFile);
        removeConverterTestDirectory($networkFixture);
        exit(0);
    }
    if ($mode === 'peer-auth-tampered') {
        $payload['source']['name'] = 'tampered-after-signing.tiff';
        $result = mcpConverterAuthenticatePeer($payload);
        echo json_encode(['authenticated' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        @unlink($replayFile);
        removeConverterTestDirectory($networkFixture);
        exit(0);
    }
    if ($mode === 'peer-auth-duplicate-secret') {
        $peerId = (string) $_SERVER['HTTP_X_POFF_NODE_ID'];
        $trusted = json_decode((string) getenv('POFF_CONVERTER_TRUSTED_PEERS'), true);
        $secret = (string) ($trusted[$peerId] ?? '');
        $trusted['second-peer'] = $secret;
        putenv('POFF_CONVERTER_TRUSTED_PEERS=' . json_encode($trusted));
        $_SERVER['HTTP_X_POFF_NODE_ID'] = 'second-peer';
        $result = mcpConverterAuthenticatePeer($payload);
        echo json_encode(['authenticated' => $result], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        @unlink($replayFile);
        removeConverterTestDirectory($networkFixture);
        exit(0);
    }
    if ($mode === 'peer-auth-key-rotation') {
        $oldPeerId = (string) $_SERVER['HTTP_X_POFF_NODE_ID'];
        $oldSecret = 'test-shared-secret-32-bytes-long';
        $oldAccepted = mcpConverterAuthenticatePeer($payload);
        $newPeerId = 'test-consumer-v2';
        $newSecret = 'replacement-shared-secret-32-bytes';
        putenv('POFF_CONVERTER_TRUSTED_PEERS=' . json_encode([
            $oldPeerId => $oldSecret,
            $newPeerId => $newSecret,
        ]));
        $signForPeer = static function (string $peerId, string $secret) use ($payload): void {
            $timestamp = (string) time();
            $nonce = bin2hex(random_bytes(16));
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['HTTP_X_POFF_NODE_ID'] = $peerId;
            $_SERVER['HTTP_X_POFF_TIMESTAMP'] = $timestamp;
            $_SERVER['HTTP_X_POFF_NONCE'] = $nonce;
            $_SERVER['HTTP_X_POFF_SIGNATURE'] = Converter::peerRequestSignature($payload, $timestamp, $nonce, $secret);
        };
        $signForPeer($newPeerId, $newSecret);
        $newAcceptedDuringOverlap = mcpConverterAuthenticatePeer($payload);

        putenv('POFF_CONVERTER_TRUSTED_PEERS=' . json_encode([$newPeerId => $newSecret]));
        $signForPeer($oldPeerId, $oldSecret);
        $oldAcceptedAfterRemoval = mcpConverterAuthenticatePeer($payload);

        putenv('POFF_CONVERTER_TRUSTED_PEERS=' . json_encode([]));
        $signForPeer($newPeerId, $newSecret);
        $newAcceptedAfterRemoval = mcpConverterAuthenticatePeer($payload);
        echo json_encode([
            'oldAcceptedBeforeRotation' => $oldAccepted,
            'newAcceptedDuringOverlap' => $newAcceptedDuringOverlap,
            'oldAcceptedAfterRemoval' => $oldAcceptedAfterRemoval,
            'newAcceptedAfterRemoval' => $newAcceptedAfterRemoval,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        @unlink($replayFile);
        removeConverterTestDirectory($networkFixture);
        exit(0);
    }
    echo json_encode(handleConvertOffered([
        'rootDir' => $networkFixture !== '' ? $networkFixture : $rootDir,
        'payload' => $payload,
    ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    @unlink($replayFile);
    removeConverterTestDirectory($networkFixture);
    exit(0);
}

if ($mode === 'bulk-convert') {
    if (($payload['enableImageMagickCli'] ?? false) === true) {
        putenv('POFF_ENABLE_IMAGEMAGICK_CLI=1');
        unset($payload['enableImageMagickCli']);
    }
    echo json_encode(handleBulkConvert([
        'rootDir' => $rootDir,
        'payload' => $payload,
    ]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'remote-security') {
    echo json_encode([
        'error' => Converter::validateRemoteEndpoint((string) ($payload['url'] ?? '')),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'peer-replay-retention') {
    $path = tempnam(sys_get_temp_dir(), 'poff-replay-retention-');
    $peer = 'retention-test-peer';
    $nonce = str_repeat('a', 32);
    $key = hash('sha256', $peer . "\n" . $nonce);
    file_put_contents($path, json_encode([$key => ['time' => time() - 301]]));
    putenv('POFF_CONVERTER_REPLAY_FILE=' . $path);
    echo json_encode(['accepted' => mcpConverterConsumePeerNonce($peer, $nonce)]);
    @unlink($path);
    exit(0);
}

if ($mode === 'dns-resolve') {
    $addresses = array_values((array) ($payload['addresses'] ?? []));
    $GLOBALS['__poff_converter_dns_lookup'] = static fn(string $host): array => $addresses;
    echo json_encode(Converter::resolveRemoteAddresses((string) ($payload['host'] ?? 'provider.example')), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'pinned-http-probe') {
    $addresses = array_values((array) ($payload['addresses'] ?? []));
    $GLOBALS['__poff_converter_dns_lookup'] = static fn(string $host): array => $addresses;
    echo json_encode(Converter::httpRequestPinned(
        'GET',
        (string) ($payload['url'] ?? ''),
        null,
        ['Accept: application/json'],
        10,
        1024,
        true
    ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit(0);
}

fwrite(STDERR, "Unsupported mode\n");
exit(1);
