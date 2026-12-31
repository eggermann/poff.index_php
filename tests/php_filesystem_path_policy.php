<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/viewer/utils/targets.php';
require_once __DIR__ . '/../src/includes/viewer/utils/core.php';
require_once __DIR__ . '/../src/mcp/helpers.php';
require_once __DIR__ . '/../src/includes/edit-mode.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/Converter.php';
require_once __DIR__ . '/../src/includes/viewer/render.php';

$root = sys_get_temp_dir() . '/poff-path-policy-' . bin2hex(random_bytes(6));
$outside = $root . '-outside';
mkdir($root, 0700, true);
mkdir($outside, 0700, true);
mkdir($root . '/folder', 0700, true);
file_put_contents($root . '/folder/item.txt', 'item');
$nestedNode = $root . '/nested';
mkdir($nestedNode . '/child/converters/owned', 0700, true);
mkdir($nestedNode . '/converters/leak', 0700, true);
mkdir($root . '/converters/parent-text', 0700, true);
mkdir($root . '/isolated-install/converters', 0700, true);
file_put_contents($nestedNode . '/poff.node.json', '{}');
file_put_contents($nestedNode . '/poff.config.json', json_encode(['id' => 'poff_nested_owner']));
file_put_contents($nestedNode . '/secret.txt', 'private');
file_put_contents($nestedNode . '/child/converters/owned/converter.json', json_encode(['type' => 'converter', 'name' => 'owned']));
file_put_contents($nestedNode . '/child/converters/owned/poff.config.json', json_encode([
    'id' => 'owned-converter',
    'work' => ['type' => 'converter', 'template' => 'converter'],
]));
file_put_contents($nestedNode . '/converters/leak/converter.json', json_encode(['type' => 'converter', 'name' => 'leak']));
file_put_contents($root . '/converters/parent-text/converter.json', json_encode([
    'type' => 'converter',
    'name' => 'parent-text',
    'engine' => 'text-copy',
    'accepts' => ['text/plain'],
    'outputs' => ['text/plain'],
    'formats' => ['txt'],
    'defaults' => ['format' => 'txt'],
]));
file_put_contents($root . '/isolated-install/converters/poff.node.json', '{}');
mkdir($root . '/denied', 0700, true);
file_put_contents($root . '/denied/.edit.not-allow', '');
$linkCreated = symlink($outside, $root . '/linked');

try {
    $paths = [
        '' => false,
        '.' => false,
        'folder/item.txt' => false,
        '../outside/item.txt' => true,
        'linked/item.txt' => true,
    ];
    if (!$linkCreated) {
        throw new RuntimeException('Unable to create symlink regression fixture.');
    }

    foreach ($paths as $path => $expected) {
        $core = PoffFilesystemPathPolicy::hasSymlinkComponent($root, $path);
        $viewer = cmsPathHasSymlinkComponent($root, $path);
        $mcp = mcpPathHasSymlinkComponent($root, $path);
        if ($core !== $expected || $viewer !== $expected || $mcp !== $expected) {
            throw new RuntimeException('Filesystem path policy mismatch for ' . $path);
        }
    }

    if (!PoffFilesystemPathPolicy::hasSymlinkComponent($root . '/missing-root', 'folder/item.txt')) {
        throw new RuntimeException('Missing root was not rejected.');
    }

    $scopeCases = [
        [$root . '/folder', $root, true],
        [$root . '/nested/child', $root, false],
        [$nestedNode . '/child', $nestedNode, true],
        [$outside, $root, false],
        [$root . '/folder', $root . '/missing-scope', false],
        [$root . '/denied', $root, false],
    ];
    foreach ($scopeCases as [$directory, $scopeRoot, $expected]) {
        if (cmsEditModeAllowedForDirectory($directory, $scopeRoot) !== $expected) {
            throw new RuntimeException('Editor scope policy mismatch for ' . $directory . ' in ' . $scopeRoot);
        }
    }
    $nodeBoundaryCases = [
        [cmsResolvePhysicalTarget($root, 'nested/child') === null, true],
        [mcpResolveDirectoryInsideRoot($root, 'nested/child') === null, true],
        [cmsResolvePhysicalTarget($nestedNode, 'child') !== null, true],
        [mcpResolveDirectoryInsideRoot($nestedNode, 'child') !== null, true],
    ];
    foreach ($nodeBoundaryCases as [$actual, $expected]) {
        if ($actual !== $expected) {
            throw new RuntimeException('Viewer and MCP path resolvers disagree with Node ownership boundaries.');
        }
    }
    $parentNodeMatches = PoffConfig::findWorkLocationsById($root, 'poff_nested_owner');
    $childNodeMatches = PoffConfig::findWorkLocationsById($nestedNode, 'poff_nested_owner');
    $mcpTree = mcpBuildFileTree($root, $root);
    if ($parentNodeMatches !== [] || count($childNodeMatches) !== 1
        || array_filter($mcpTree, static fn(array $item): bool => ($item['name'] ?? '') === 'nested') !== []) {
        throw new RuntimeException('Node discovery or MCP tree crossed into an independently marked Node.');
    }
    $parentConverterLookup = Converter::definitionFromFolder($root, 'nested/converters/leak');
    $parentConverterDirectory = Converter::discoverInDirectory($root, 'nested/converters');
    $childConverterLookup = Converter::definitionFromFolder($nestedNode, 'child/converters/owned');
    $childConverterDirectory = Converter::discoverInDirectory($nestedNode, 'child/converters');
    $childConverterView = cmsBuildFolderViewerSnapshotPayload(
        'child/converters/owned',
        $nestedNode . '/child/converters/owned',
        $nestedNode
    );
    $childConverterViewerTarget = cmsResolveConverterDefinitionViewerTarget(
        'child/converters/owned/converter.json',
        $nestedNode . '/child/converters/owned/converter.json',
        $nestedNode
    );
    $parentConversion = Converter::convert([
        'converter' => ['id' => 'converter/parent-text', 'format' => 'txt'],
        'source' => ['path' => 'nested/secret.txt', 'name' => 'secret.txt', 'mimeType' => 'text/plain'],
    ], $root);
    $parentGeneratedSave = Converter::saveGeneratedWork([
        'ok' => true,
        'source' => ['path' => 'nested/secret.txt'],
        'output' => ['name' => 'converted.txt', 'mimeType' => 'text/plain', 'size' => 9, 'bodyBase64' => base64_encode('converted')],
        'target' => ['mode' => 'new-hidden-work'],
    ], $root);
    $installAcrossNode = Converter::ensureVisibleConverterFolder($root . '/isolated-install', 'should-not-install');
    if ($parentConverterLookup !== null || $parentConverterDirectory !== []
        || !is_array($childConverterLookup) || $childConverterDirectory === []
        || ($childConverterView['type'] ?? '') !== 'converter'
        || !is_array($childConverterViewerTarget)
        || ($parentConversion['ok'] ?? false) === true
        || ($parentGeneratedSave['ok'] ?? false) === true
        || is_file($nestedNode . '/converted.txt')
        || ($installAcrossNode['ok'] ?? false) === true
        || is_dir($root . '/isolated-install/converters/should-not-install')
        || !is_file($root . '/isolated-install/converters/poff.node.json')) {
        throw new RuntimeException('Converter discovery crossed a Node boundary or rejected its own Node root.');
    }
    if (!PoffFilesystemPathPolicy::containsNodeBoundaryBelow($root)
        || PoffFilesystemPathPolicy::containsNodeBoundaryBelow($nestedNode)) {
        throw new RuntimeException('Nested Node subtree boundary scan failed.');
    }

    if (PHP_OS_FAMILY !== 'Windows') {
        $scanRoot = $root . '/scan';
        $restricted = $scanRoot . '/restricted';
        mkdir($restricted . '/owner', 0700, true);
        file_put_contents($restricted . '/owner/poff.node.json', '{}');
        try {
            foreach ([0000, 0400, 0100] as $mode) {
                chmod($restricted, $mode);
                clearstatcache(true);
                if (!PoffFilesystemPathPolicy::containsNodeBoundaryBelow($scanRoot)
                    || !PoffFilesystemPathPolicy::containsNodeBoundaryBelow($restricted)) {
                    throw new RuntimeException('Incomplete ownership scan accepted with mode ' . decoct($mode));
                }
            }
        } finally {
            chmod($restricted, 0700);
            clearstatcache(true);
        }
        unlink($restricted . '/owner/poff.node.json');
        if (PoffFilesystemPathPolicy::containsNodeBoundaryBelow($scanRoot)) {
            throw new RuntimeException('Readable, unmarked subtree rejected after permission restoration.');
        }
    }

    echo json_encode([
        'pathsChecked' => count($paths),
        'editorScopesChecked' => count($scopeCases),
        'nodeBoundaryResolversChecked' => count($nodeBoundaryCases),
        'nodeDiscoveryChecks' => 13,
        'adaptersAgree' => true,
    ], JSON_THROW_ON_ERROR);
} finally {
    $removeTree = static function (string $path) use (&$removeTree): void {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $entry) {
            $removeTree($entry->getPathname());
        }
        rmdir($path);
    };
    $removeTree($root);
    $removeTree($outside);
}
