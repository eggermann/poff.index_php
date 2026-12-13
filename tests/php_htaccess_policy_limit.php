<?php
declare(strict_types=1);

define('CMS_HTACCESS_FRAME_POLICY_MAX_BYTES', 128);
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit.php';

$targetDir = sys_get_temp_dir() . '/poff-htaccess-limit-' . bin2hex(random_bytes(6));
mkdir($targetDir, 0700, true);
$path = $targetDir . DIRECTORY_SEPARATOR . '.htaccess';
$contents = str_repeat('x', CMS_HTACCESS_FRAME_POLICY_MAX_BYTES + 1);
file_put_contents($path, $contents);

try {
    cmsEnsureHtaccessFrameAncestorForUrl($targetDir, 'https://client.example');
    echo json_encode([
        'oversizedPolicyPreserved' => file_get_contents($path) === $contents,
        'noTempFilesRemain' => count(glob($targetDir . DIRECTORY_SEPARATOR . '.poff-htaccess-*') ?: []) === 0,
    ], JSON_UNESCAPED_SLASHES);
} finally {
    @unlink($path);
    @rmdir($targetDir);
}
