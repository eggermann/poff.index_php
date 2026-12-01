<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/mcp/helpers.php';

$baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-mcp-info-readonly-' . bin2hex(random_bytes(8));
$rootDir = $baseDir . DIRECTORY_SEPARATOR . 'node';
mkdir($rootDir, 0700, true);
chdir($rootDir);
$missingPath = $rootDir . DIRECTORY_SEPARATOR . 'missing' . DIRECTORY_SEPARATOR . 'poff.config.toon';
$existingPath = $rootDir . DIRECTORY_SEPARATOR . 'poff.config.toon';
$currentTree = [[
    'type' => 'file',
    'name' => 'new.txt',
    'path' => 'new.txt',
]];

try {
    $missingState = mcpEnsureConfig($missingPath, $currentTree, false);
    $createdFileStayedMissing = !file_exists($missingPath) && !is_dir(dirname($missingPath));
    $missingInfo = mcpBuildInfoRouteResponse('/index.php#mcp', $missingState);

    $previousConfig = [
        'name' => 'node',
        'createdAt' => '2020-01-01T00:00:00+00:00',
        'updatedAt' => '2020-01-02T00:00:00+00:00',
        'treeHash' => 'stale-tree-hash',
        'tree' => [],
    ];
    $writeError = mcpWriteJsonFile($existingPath, $previousConfig);
    $before = (string) file_get_contents($existingPath);
    $updatedState = mcpEnsureConfig($existingPath, $currentTree, false);
    $updatedInfo = mcpBuildInfoRouteResponse('/index.php#mcp', $updatedState);
    $existingConfigUnchanged = file_get_contents($existingPath) === $before;

    file_put_contents($existingPath, str_repeat('x', MCP_CONFIG_MAX_BYTES + 1));
    $oversizedState = mcpEnsureConfig($existingPath, $currentTree, false);
    $oversizedConfigStayedUnchanged = filesize($existingPath) === MCP_CONFIG_MAX_BYTES + 1;

    echo json_encode([
        'writeFixtureSucceeded' => $writeError === null,
        'missingStateCreated' => $missingState['created'] ?? true,
        'missingStateWouldCreate' => $missingState['wouldCreate'] ?? false,
        'missingInfoFlags' => [
            $missingInfo['configCreated'] ?? null,
            $missingInfo['configWouldCreate'] ?? null,
        ],
        'missingConfigStayedMissing' => $createdFileStayedMissing,
        'updatedStateDetected' => ($updatedState['updated'] ?? true) === false,
        'updatedStateWouldUpdate' => ($updatedState['wouldUpdate'] ?? false) === true,
        'updatedInfoFlags' => [
            $updatedInfo['configUpdated'] ?? null,
            $updatedInfo['configWouldUpdate'] ?? null,
        ],
        'updatedStateReturnsLiveTree' => ($updatedState['config']['tree'] ?? null) === $currentTree,
        'existingConfigUnchanged' => $existingConfigUnchanged,
        'oversizedConfigRejected' => ($oversizedState['error'] ?? '') === 'Existing MCP config exceeds the safe read limit.',
        'oversizedConfigStayedUnchanged' => $oversizedConfigStayedUnchanged,
    ], JSON_UNESCAPED_SLASHES);
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($baseDir);
}
