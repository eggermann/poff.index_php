<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';

$maxItems = PoffConfig::MAX_FOLDER_TREE_ITEMS;
$maxDepth = PoffConfig::MAX_FOLDER_TREE_DEPTH;

$normalBudget = null;
$normal = cmsResolveConfiguredTreeItemInList(
    [['name' => 'target', 'path' => 'target']],
    'target',
    '',
    false,
    $normalBudget
);

$oversizedTree = [['name' => 'target', 'path' => 'target']];
for ($entry = 1; $entry <= $maxItems; $entry++) {
    $oversizedTree[] = ['name' => 'padding-' . $entry, 'path' => 'padding-' . $entry];
}
$oversizedBudget = null;
$oversized = cmsResolveConfiguredTreeItemInList(
    $oversizedTree,
    'target',
    '',
    false,
    $oversizedBudget
);

$withinDepthTree = ['name' => 'target', 'path' => 'target'];
$withinDepthPath = ['target'];
for ($level = $maxDepth - 1; $level >= 0; $level--) {
    $name = 'branch-' . $level;
    $withinDepthTree = ['name' => $name, 'path' => $name, 'children' => [$withinDepthTree]];
    array_unshift($withinDepthPath, $name);
}
$withinDepthBudget = null;
$withinDepth = cmsResolveConfiguredTreeItemInList(
    [$withinDepthTree],
    implode('/', $withinDepthPath),
    '',
    false,
    $withinDepthBudget
);

$overDepthTree = ['name' => 'target', 'path' => 'target'];
$overDepthPath = ['target'];
for ($level = $maxDepth; $level >= 0; $level--) {
    $name = 'branch-' . $level;
    $overDepthTree = ['name' => $name, 'path' => $name, 'children' => [$overDepthTree]];
    array_unshift($overDepthPath, $name);
}
$overDepthBudget = null;
$overDepth = cmsResolveConfiguredTreeItemInList(
    [$overDepthTree],
    implode('/', $overDepthPath),
    '',
    false,
    $overDepthBudget
);

echo json_encode([
    'normalPath' => $normal['resolvedPath'] ?? null,
    'normalBudget' => $normalBudget,
    'oversizedRejected' => $oversized === null && !empty($oversizedBudget['overflow']),
    'withinDepthPath' => $withinDepth['resolvedPath'] ?? null,
    'withinDepthAccepted' => is_array($withinDepth) && empty($withinDepthBudget['overflow']),
    'withinDepthBudget' => $withinDepthBudget,
    'overDepthRejected' => $overDepth === null && !empty($overDepthBudget['overflow']),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
