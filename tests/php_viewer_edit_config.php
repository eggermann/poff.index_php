<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/auth.php';
require_once __DIR__ . '/../src/includes/edit-mode.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit.php';

$rootDir = realpath($argv[1] ?? '');
$relativePath = trim((string) ($argv[2] ?? ''), "/\\");
if (!is_string($rootDir) || !is_dir($rootDir)) {
    fwrite(STDERR, "Invalid Node root.\n");
    exit(1);
}

chdir($rootDir);
$_GET = ['edit' => (string) ($argv[3] ?? 'config'), 'path' => $relativePath];
$_POST = [];
$_SERVER['REQUEST_METHOD'] = strtoupper((string) ($argv[4] ?? 'GET'));
cmsHandleEditAction();
