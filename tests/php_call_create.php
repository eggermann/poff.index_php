<?php
// Simple CLI helper to invoke handleCreate for tests
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/mcp/helpers.php';
require __DIR__ . '/../src/mcp/routes/create.php';

$rootDir = realpath((string) (getenv('POFF_CREATE_TEST_ROOT') ?: (__DIR__ . '/..')));
$dest = '';
$path = null;
$url = null;
$poffDir = getenv('POFF_BASE') ? rtrim(getenv('POFF_BASE'), '/\\') : null;

if (getenv('POFF_CREATE_TEST_PRIVATE_DNS') === '1') {
    $GLOBALS['__poff_converter_dns_lookup'] = static fn(string $host): array => [['ip' => '10.0.0.9']];
}

foreach ($argv as $arg) {
    if (str_starts_with($arg, '--dest=')) {
        $dest = substr($arg, 7);
    } elseif (str_starts_with($arg, '--path=')) {
        $path = substr($arg, 7);
    } elseif (str_starts_with($arg, '--url=')) {
        $url = substr($arg, 6);
    }
}

$result = handleCreate([
    'rootDir' => $rootDir,
    'dest' => $dest,
    'path' => $path,
    'url' => $url,
    'poffDir' => $poffDir,
]);

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
