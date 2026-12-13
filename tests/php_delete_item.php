<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit/delete.php';

$targetDir = $argv[1] ?? '';
$relativePath = $argv[2] ?? '';
$unmountOnly = filter_var($argv[3] ?? false, FILTER_VALIDATE_BOOLEAN);
$failStageKey = (string) ($argv[4] ?? '');
$mode = (string) ($argv[5] ?? '');

if ($mode === 'recover-only') {
    echo json_encode(cmsDeleteRecoverStagedResources($targetDir), JSON_UNESCAPED_SLASHES);
    exit(0);
}

if ($mode === 'hold-node-lock') {
    PoffConfig::withNodeMutationLock($targetDir, static function () use ($targetDir): void {
        file_put_contents($targetDir . DIRECTORY_SEPARATOR . '.delete-lock-ready', 'ready');
        $deadline = microtime(true) + 10;
        while (!is_file($targetDir . DIRECTORY_SEPARATOR . '.delete-lock-release') && microtime(true) < $deadline) {
            usleep(1000);
        }
    });
    exit(0);
}

if ($failStageKey !== '') {
    $GLOBALS['__poff_delete_renamer'] = static function (string $source, string $destination) use ($failStageKey): bool {
        if (basename($destination) === $failStageKey) {
            return false;
        }
        return rename($source, $destination);
    };
}

if ($failStageKey === 'crash-before-commit') {
    $GLOBALS['__poff_delete_after_move'] = static function (string $key): void {
        if ($key === 'content') {
            exit(74);
        }
    };
}

if ($failStageKey === 'crash-after-commit') {
    $GLOBALS['__poff_delete_after_commit'] = static function (): void {
        exit(75);
    };
}

if ($targetDir === '') {
    fwrite(STDERR, "Usage: php_delete_item.php <targetDir> <relativePath>\n");
    exit(1);
}

$result = cmsDeleteTarget($targetDir, $relativePath, $unmountOnly);
if (($result['errors'] ?? []) === []) {
    $refreshDir = (string) ($result['refreshDir'] ?? $targetDir);
    $result['config'] = PoffConfig::ensure($refreshDir);
}

echo json_encode($result, JSON_UNESCAPED_SLASHES);
