<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';

$rootDir = (string) ($argv[1] ?? '');
$path = cmsPromptDebugCapture($rootDir, ['requestPayload' => ['prompt' => 'private']]);
$directory = $path !== '' ? dirname($path) : '';
$result = [
    'path' => $path,
    'directoryMode' => $directory !== '' ? (fileperms($directory) & 0777) : null,
    'fileMode' => $path !== '' ? (fileperms($path) & 0777) : null,
];
if ($path !== '') {
    unlink($path);
    rmdir($directory);
}
echo json_encode($result, JSON_UNESCAPED_SLASHES);
