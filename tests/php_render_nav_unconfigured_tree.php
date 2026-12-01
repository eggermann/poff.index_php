<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/auth.php';

$baseDir = realpath((string) ($argv[1] ?? ''));
if (!is_string($baseDir) || !is_dir($baseDir)) {
    fwrite(STDERR, "Invalid base dir\n");
    exit(1);
}

$_GET['ajax'] = 'nav';
$currentRelativePath = '';
$currentAbsolutePath = $baseDir;
$currentScript = 'index.php';
$folderPoffConfig = ['tree' => null, 'title' => 'Test'];
include __DIR__ . '/../src/includes/nav.php';
