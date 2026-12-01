<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/viewer/utils/core.php';
require_once __DIR__ . '/../src/mcp/helpers.php';

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-mcp-tree-limit-' . bin2hex(random_bytes(6));
mkdir($root, 0755, true);
$entryRejected = false;
$depthRejected = false;

try {
    $wide = $root . DIRECTORY_SEPARATOR . 'wide';
    mkdir($wide);
    for ($index = 0; $index <= MCP_FILE_TREE_MAX_DIRECTORY_ENTRIES; $index++) {
        file_put_contents($wide . DIRECTORY_SEPARATOR . 'item-' . $index, 'x');
    }
    try {
        mcpBuildFileTree($root, $root);
    } catch (LengthException $error) {
        $entryRejected = true;
    }

    $deepRoot = $root . DIRECTORY_SEPARATOR . 'deep';
    mkdir($deepRoot);
    $current = $deepRoot;
    for ($depth = 0; $depth <= MCP_FILE_TREE_MAX_DEPTH; $depth++) {
        $current .= DIRECTORY_SEPARATOR . 'level-' . $depth;
        mkdir($current);
    }
    try {
        mcpBuildFileTree($deepRoot, $deepRoot);
    } catch (LengthException $error) {
        $depthRejected = true;
    }

    echo json_encode([
        'entryRejected' => $entryRejected,
        'depthRejected' => $depthRejected,
    ]);
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($root);
}
