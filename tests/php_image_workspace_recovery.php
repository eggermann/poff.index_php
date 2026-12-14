<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/worktypes/templates/converter/image-operation.php';

$mode = (string) ($argv[1] ?? '');
$targetPath = (string) ($argv[2] ?? '');
$releasePath = (string) ($argv[3] ?? '');

if ($mode === 'hold') {
    $workspace = PoffConverterImageOperation::privateWorkspace();
    $externalPath = dirname($targetPath) . DIRECTORY_SEPARATOR . 'external-sentinel';
    if (!is_string($workspace)
        || !mkdir($workspace . DIRECTORY_SEPARATOR . 'nested', 0700)
        || file_put_contents($workspace . DIRECTORY_SEPARATOR . 'residue.tmp', 'temporary') === false
        || file_put_contents($workspace . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'nested.tmp', 'temporary') === false
        || file_put_contents($externalPath, 'outside') === false
        || !symlink($externalPath, $workspace . DIRECTORY_SEPARATOR . 'external-link')
        || !touch($workspace, time() - 90000)
        || file_put_contents($targetPath, $workspace) === false) {
        fwrite(STDERR, "Could not prepare held image workspace.\n");
        exit(1);
    }
    $deadline = microtime(true) + 15;
    while (!is_file($releasePath) && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($releasePath)) {
        fwrite(STDERR, "Held image workspace timed out.\n");
        exit(1);
    }
    exit(0);
}

if ($mode === 'probe') {
    $workspace = PoffConverterImageOperation::privateWorkspace();
    if (!is_string($workspace)) {
        fwrite(STDERR, "Could not create probe image workspace.\n");
        exit(1);
    }
    echo json_encode([
        'targetExists' => is_dir($targetPath),
        'probeExists' => is_dir($workspace),
    ], JSON_UNESCAPED_SLASHES);
    exit(0);
}

fwrite(STDERR, "Invalid image workspace test mode.\n");
exit(2);

