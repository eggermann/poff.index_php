<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/viewer/utils/core.php';
require_once __DIR__ . '/../src/includes/viewer/utils/targets.php';
require_once __DIR__ . '/../src/includes/auth.php';
require_once __DIR__ . '/../src/mcp/helpers.php';

$nodeDirectory = realpath((string) ($argv[1] ?? ''));
$queryBase = (string) ($argv[2] ?? '');
$operatorBase = (string) ($argv[3] ?? '');
if (!is_string($nodeDirectory) || !is_dir($nodeDirectory)) {
    throw new RuntimeException('Missing disposable Node directory.');
}
if ($operatorBase !== '') {
    define('POFF_BASE_DIR', $operatorBase);
}
$_GET = ['base' => $queryBase];
$_POST = ['base' => $queryBase];
$_REQUEST = ['base' => $queryBase];

// Execute only the initialization excerpt from builder SOURCE, with __DIR__
// bound to the disposable installation. Never build/read a generated index.
$builder = file_get_contents(__DIR__ . '/../build/build.php');
if (!preg_match('/\/\/ Initialize path variables[^\n]*\n(.*?)\$currentScript =/s', $builder, $match)) {
    throw new RuntimeException('Node initialization source block not found.');
}
$initialization = str_replace('__DIR__', var_export($nodeDirectory, true), $match[1]);
eval($initialization);
if (($argv[4] ?? '') === 'layout') {
    require_once __DIR__ . '/../src/includes/PoffConfig.php';
    require_once __DIR__ . '/../src/includes/Worktype.php';
    $categories = new ReflectionMethod(Worktype::class, 'collectSharedCategories');
    echo json_encode([
        'categories' => $categories->invoke(null),
        'root' => cmsProjectRootDir(),
        'hint' => cmsProjectRootDir($queryBase),
        'inherited' => PoffConfig::hydrateConfigLayout([], $baseDir . '/album/room')['work']['layout']['inheritedDirectory'] ?? null,
        'layout' => PoffConfig::resolveOriginalLayoutDirectory('album/.layout', $baseDir),
        'child' => PoffConfig::resolveRelativeDirectory('child/album/.layout'),
    ], JSON_THROW_ON_ERROR);
    exit;
}
if (($argv[4] ?? '') === 'config') {
    require_once __DIR__ . '/../vendor/autoload.php';
    require_once __DIR__ . '/../src/includes/functions.php';
    require_once __DIR__ . '/../src/includes/MediaType.php';
    require_once __DIR__ . '/../src/includes/Worktype.php';
    require_once __DIR__ . '/../src/includes/PoffConfig.php';
    require_once __DIR__ . '/../src/includes/viewer/utils.php';
    require_once __DIR__ . '/../src/includes/viewer/edit.php';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['HTTP_X_POFF_EDITOR_AUTH'] = trim(stream_get_contents(STDIN));
    $_GET['edit'] = 'config';
    $_GET['path'] = 'marker.txt';
    cmsHandleEditAction($baseDir);
    exit(1);
}
$viewerTarget = cmsResolvePhysicalTarget($baseDir, 'marker.txt');
$mcpTarget = mcpResolveFileInsideRoot($baseDir, 'marker.txt');
echo json_encode([
    'root' => $baseDir,
    'viewerMarker' => is_array($viewerTarget) ? file_get_contents($viewerTarget['path']) : null,
    'mcpMarker' => is_string($mcpTarget) ? file_get_contents($mcpTarget) : null,
    'authScope' => cmsAuthSessionKey($baseDir),
], JSON_UNESCAPED_SLASHES);
