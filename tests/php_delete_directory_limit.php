<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit/delete.php';

$path = (string) ($argv[1] ?? '');
echo json_encode([
    'deleted' => cmsDeletePathRecursive($path),
    'exists' => is_dir($path),
    'fileCount' => is_dir($path) ? count(glob($path . DIRECTORY_SEPARATOR . '*') ?: []) : 0,
]);
