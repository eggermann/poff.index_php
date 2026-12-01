<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/viewer/utils/targets.php';
require_once __DIR__ . '/../src/includes/viewer/utils/core.php';
require_once __DIR__ . '/../src/mcp/helpers.php';

$root = $argv[1] ?? '';
$path = $argv[2] ?? '';
if ($path === '--tree') {
    echo json_encode(mcpBuildFileTree($root, $root), JSON_UNESCAPED_SLASHES);
    exit;
}
if ($path === '--nav') {
    echo json_encode(cmsResolveViewerNavDirectory($root, (string) ($argv[3] ?? '')), JSON_UNESCAPED_SLASHES);
    exit;
}
if ($path === '--snapshot') {
    echo json_encode(cmsResolveViewerSnapshotTarget($root, (string) ($argv[3] ?? '')), JSON_UNESCAPED_SLASHES);
    exit;
}
if ($path === '--target') {
    echo json_encode(cmsResolveTarget($root, (string) ($argv[3] ?? '')), JSON_UNESCAPED_SLASHES);
    exit;
}
echo json_encode(cmsResolvePhysicalTarget($root, $path), JSON_UNESCAPED_SLASHES);
