<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/mcp/helpers.php';
require_once __DIR__ . '/../src/mcp/routes/edit-config.php';

$rootDir = $argv[1] ?? '';
$path = $argv[2] ?? '';
$snapshot = json_decode($argv[3] ?? '', true);
$data = json_decode($argv[4] ?? '', true);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_HOST'] = 'node.example';
$_SERVER['HTTP_ORIGIN'] = 'http://node.example';
$_SERVER['SERVER_PORT'] = '80';

$result = mcpSaveEditConfigWithSnapshot(
    $rootDir,
    $path,
    is_array($snapshot) ? $snapshot : [],
    mcpParseEditConfigPayload(is_array($data) ? $data : [])
);
echo json_encode($result, JSON_UNESCAPED_SLASHES);
