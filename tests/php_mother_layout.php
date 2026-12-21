<?php
declare(strict_types=1);

// Render a fixture through the source layout helpers, without booting a Node.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';

[$root, $path, $kind, $tree, $shared] = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
if (!chdir($root)) {
    exit(1);
}
define('POFF_BASE_DIR', getcwd());
$file = $kind !== 'folder';
$config = $shared ? ['work' => ['layout' => ['preset' => 'shared', 'sharedName' => $shared]]] : [];
$directory = realpath($file ? dirname($path) : ($path ?: '.'));
$config = !$shared && !$file
    ? PoffConfig::read($directory)
    : PoffConfig::hydrateConfigLayout($config, $directory, $file ? basename($path) : null);
$layout = PoffConfig::prepareLayoutForView($config['work']['layout'], $path, $file, $file ? 'work' : 'works');
$html = Worktype::render($kind, [
    'path' => $path,
    'title' => basename($path) ?: 'Mother',
    'work' => ['layout' => $layout, 'template' => $kind],
    'tree' => $tree,
    'itemCount' => count($tree),
    'hasItems' => (bool) $tree,
    'showInlineTextPreview' => true,
    'textContent' => 'File preview',
]);
echo json_encode([
    'html' => $html,
    'sectionBase' => $layout['sectionBaseHref'] ?? '',
    'css' => $layout['cssHref'] ?? '',
    'js' => $layout['jsHref'] ?? '',
    'choices' => array_column($config['work']['layout']['sharedLayouts'] ?? [], 'name'),
    'storage' => $layout['storage'],
], JSON_THROW_ON_ERROR);
