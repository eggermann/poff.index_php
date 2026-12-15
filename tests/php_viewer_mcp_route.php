<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';

$rootDir = $argv[1] ?? '';
$route = $argv[2] ?? 'info';
$payloadRaw = $argv[3] ?? '';
$payload = $payloadRaw !== '' ? json_decode($payloadRaw, true) : [];
if (!is_array($payload)) {
    $payload = [];
}
$testPeerAuth = !empty($payload['_testPeerAuth']);
$testStandalone = !empty($payload['_testStandalone']);
unset($payload['_testPeerAuth']);
unset($payload['_testStandalone']);
if ($testPeerAuth) {
    require_once __DIR__ . '/../src/includes/Converter.php';
    $peerId = 'test-consumer';
    $secret = 'test-shared-secret-32-bytes-long';
    $replayFile = tempnam(sys_get_temp_dir(), 'poff-viewer-converter-replay-');
    $timestamp = (string) time();
    $nonce = bin2hex(random_bytes(16));
    putenv('POFF_CONVERTER_TRUSTED_PEERS=' . json_encode([$peerId => $secret]));
    putenv('POFF_CONVERTER_REPLAY_FILE=' . (string) $replayFile);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_X_POFF_NODE_ID'] = $peerId;
    $_SERVER['HTTP_X_POFF_TIMESTAMP'] = $timestamp;
    $_SERVER['HTTP_X_POFF_NONCE'] = $nonce;
    $_SERVER['HTTP_X_POFF_SIGNATURE'] = Converter::peerRequestSignature($payload, $timestamp, $nonce, $secret);
    register_shutdown_function(static function () use ($replayFile): void {
        if (is_string($replayFile) && $replayFile !== '') {
            @unlink($replayFile);
        }
    });
}
$testFailConfigAfterLayout = !empty($payload['_testFailConfigWriteAfterLayout']);
$testReportStatus = !empty($payload['_testReportStatus']);
$testQuery = is_array($payload['_testQuery'] ?? null) ? $payload['_testQuery'] : [];
unset($payload['_testFailConfigWriteAfterLayout'], $payload['_testReportStatus'], $payload['_testQuery']);
if ($testFailConfigAfterLayout) {
    $layoutWrites = 0;
    $GLOBALS['__poff_managed_layout_writer'] = static function (string $path, string $contents) use (&$layoutWrites): int|false {
        $layoutWrites++;
        return file_put_contents($path, $contents, LOCK_EX);
    };
    $GLOBALS['__poff_config_json_writer'] = static function (string $path, string $contents) use (&$layoutWrites): int|false {
        return $layoutWrites > 0 ? false : file_put_contents($path, $contents, LOCK_EX);
    };
}

if ($rootDir !== '') {
    chdir($rootDir);
}

$_GET = [
    'mcp' => '1',
    'route' => $route,
] + $testQuery;
$_POST = $payload;
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['REQUEST_METHOD'] = strtoupper((string) ($payload['_method'] ?? 'POST'));
unset($_POST['_method']);

if ($testReportStatus) {
    register_shutdown_function(static function (): void {
        fwrite(STDERR, (string) http_response_code());
    });
}
require $testStandalone
    ? __DIR__ . '/../src/mcp/server.php'
    : __DIR__ . '/../src/includes/viewer.php';
