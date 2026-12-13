<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/Core/RemoteNodeAddresses.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/nav-render.php';

$nodeId = 'poff_node_0123456789abcdef0123456789abcdef';
$item = [
    'name' => 'Remote album',
    'title' => 'Remote album',
    'path' => 'album',
    'slug' => 'remote-album',
    'type' => 'folder',
    'externalWork' => true,
    'remoteNodeId' => $nodeId,
    'remoteWorkId' => 'poff_aaaaaaaaaaaaaaaa',
    '_directLocalTreeEntry' => true,
    'pageLink' => 'https://old-origin.example/index.php?view=1&path=album',
    'icon' => '',
    'link' => '?path=album',
];
$mappedUrl = cmsNavExternalFolderUrl($item, [$nodeId => 'https://new-origin.example/index.php']);
$fallbackUrl = cmsNavExternalFolderUrl($item, []);
$mappedOpenUrl = cmsNavFolderOpenUrl($item, [$nodeId => 'https://new-origin.example/index.php']);
$fallbackOpenUrl = cmsNavFolderOpenUrl($item, []);
$unsafeUrl = cmsNavExternalFolderUrl(array_merge($item, ['pageLink' => 'javascript:alert(1)']), []);
$item['externalFolderUrl'] = $mappedOpenUrl;
$mappedMarkup = cmsNavRenderItem($item, true, false, sys_get_temp_dir());
$item['externalFolderUrl'] = $fallbackOpenUrl;
$fallbackMarkup = cmsNavRenderItem($item, true, false, sys_get_temp_dir());

echo json_encode([
    'mappedUrl' => $mappedUrl,
    'fallbackUrl' => $fallbackUrl,
    'mappedOpensLocally' => $mappedOpenUrl === '',
    'fallbackOpenUrl' => $fallbackOpenUrl,
    'unsafeUrl' => $unsafeUrl,
    'mappedMarkup' => $mappedMarkup,
    'fallbackMarkup' => $fallbackMarkup,
], JSON_UNESCAPED_SLASHES);
