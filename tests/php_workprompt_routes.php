<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/mcp/helpers.php';
require_once __DIR__ . '/../src/mcp/routes/workprompt.php';

$rootDir = $argv[1] ?? '';
$file = $argv[2] ?? '';
$style = $argv[3] ?? '';
$failureMode = $argv[4] ?? '';
if ($failureMode === 'fail-config-after-layout') {
    $layoutWrites = 0;
    $GLOBALS['__poff_managed_layout_writer'] = static function (string $path, string $contents) use (&$layoutWrites): int|false {
        $layoutWrites++;
        return file_put_contents($path, $contents, LOCK_EX);
    };
    $GLOBALS['__poff_config_json_writer'] = static function (string $path, string $contents) use (&$layoutWrites): int|false {
        return $layoutWrites > 0 ? false : file_put_contents($path, $contents, LOCK_EX);
    };
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_HOST'] = 'node.example';
$_SERVER['HTTP_ORIGIN'] = 'http://node.example';
$_SERVER['SERVER_PORT'] = '80';

try {
    $result = handleWorkPrompt([
        'rootDir' => $rootDir,
        'file' => $file,
        'style' => $style,
    ]);
} catch (McpRouteFailure $failure) {
    mcpJsonResponse($failure->payload(), $failure->status);
}
echo json_encode($result, JSON_UNESCAPED_SLASHES);
