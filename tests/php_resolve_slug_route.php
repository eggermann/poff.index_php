<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';

$rootDir = $argv[1] ?? '';
$slug = $argv[2] ?? '';
try {
    $result = cmsResolveSlugRouteInTree($rootDir, '', $slug, 0, ($argv[3] ?? '') === 'editor');
} catch (LengthException) {
    $result = ['limit' => true];
}
echo json_encode($result, JSON_UNESCAPED_SLASHES);
