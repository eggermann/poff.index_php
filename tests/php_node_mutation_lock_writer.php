<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';

$rootDir = (string) ($argv[1] ?? '');
$source = trim((string) ($argv[2] ?? ''), "/\\");
$destination = trim((string) ($argv[3] ?? ''), "/\\");
if ($rootDir === '' || $source === '' || $destination === '') {
    fwrite(STDERR, "Missing mutation arguments.\n");
    exit(2);
}

$sourcePath = rtrim($rootDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $source);
$destinationPath = rtrim($rootDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $destination);
$moved = PoffConfig::withNodeMutationLock($rootDir, static fn(): bool => @rename($sourcePath, $destinationPath));
echo $moved ? 'moved' : 'failed';
exit($moved ? 0 : 1);
