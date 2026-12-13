<?php
declare(strict_types=1);

function cmsProjectRootDir(?string $hint = null): string
{
    return (string) (getenv('POFF_TEST_WORKTYPE_SCAN_ROOT') ?: '');
}

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';

$entriesVisited = 0;
$method = new ReflectionMethod(Worktype::class, 'collectSharedCategories');
$categories = $method->invokeArgs(null, [&$entriesVisited]);

echo json_encode([
    'entriesVisited' => $entriesVisited,
    'categories' => $categories,
], JSON_UNESCAPED_SLASHES);
