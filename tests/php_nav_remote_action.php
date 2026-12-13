<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/nav-render.php';

$root = $argv[1] ?? '';
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "Usage: php_nav_remote_action.php <root>\n");
    exit(1);
}

$nodeId = 'poff_node_0123456789abcdef0123456789abcdef';
$nested = ($argv[2] ?? '') === 'nested';
$item = [
    'name' => $nested ? 'Nested note' : 'Remote note',
    'title' => $nested ? 'Nested note' : 'Remote note',
    'path' => $nested ? 'Remote album/Nested note' : 'Remote note',
    'slug' => 'remote-note',
    'icon' => '',
    'link' => '#',
    'data_src' => $nested ? 'Remote album/Nested note' : 'Remote note',
    'externalWork' => true,
    'remoteNodeId' => $nodeId,
    'remoteWorkId' => $nested ? 'poff_2222222222222222' : 'poff_1111111111111111',
];

$treeEntry = $nested
    ? [
        'name' => 'Remote album',
        'title' => 'Remote album',
        'path' => 'Remote album',
        'type' => 'folder',
        'externalWork' => true,
        'remoteNodeId' => $nodeId,
        'remoteWorkId' => 'poff_3333333333333333',
        'children' => [$item],
    ]
    : $item;
file_put_contents($root . '/poff.config.json', json_encode(['id' => 'poff_nav_parent', 'tree' => [$treeEntry]]));

echo cmsNavRenderItem($item, true, true, $root);
