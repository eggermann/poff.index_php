<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/render.php';

$rootDir = $argv[1] ?? '';
$_GET['nodeId'] = $argv[2] ?? '';
$_GET['workId'] = $argv[3] ?? '';
ob_start();
register_shutdown_function(static function (): void {
    $body = ob_get_clean();
    echo json_encode([
        'status' => http_response_code(),
        'body' => is_string($body) ? json_decode($body, true) : null,
    ], JSON_UNESCAPED_SLASHES);
});

cmsHandleSnapshotRoute($rootDir);
