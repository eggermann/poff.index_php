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
$testFailConfigAfterLayout = !empty($payload['_testFailConfigWriteAfterLayout']);
$testReportStatus = !empty($payload['_testReportStatus']);
$testStandalone = !empty($payload['_testStandalone']);
$testQuery = is_array($payload['_testQuery'] ?? null) ? $payload['_testQuery'] : [];
unset($payload['_testFailConfigWriteAfterLayout'], $payload['_testReportStatus'], $payload['_testStandalone'], $payload['_testQuery']);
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
