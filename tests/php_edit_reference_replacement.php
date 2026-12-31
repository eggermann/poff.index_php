<?php
declare(strict_types=1);

// Deterministically replace the selected edge between context preparation and lock acquisition.
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit.php';

$root = realpath($argv[1]);
$action = $argv[2];
$_GET = ['edit' => $action, 'path' => 'pin'];
$_POST = ['destination' => 'plain', 'unmountOnly' => $action === 'delete'];
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$ctx = cmsBuildEditActionContext($root);
if ($ctx['targetType'] !== 'remote-reference') {
    throw new RuntimeException('Expected a reference context.');
}
if ($argv[3] === 'physical') {
    file_put_contents($root . '/pin', 'new local file');
} else {
    $configPath = $root . '/poff.config.json';
    $config = json_decode(file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
    $config['tree'][0]['remoteWorkId'] = 'poff_replacement';
    file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR));
}
if ($action === 'move') {
    cmsHandleEditMoveAction($ctx);
} else {
    cmsHandleEditDeleteAction($ctx);
}
