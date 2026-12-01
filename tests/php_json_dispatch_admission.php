<?php
declare(strict_types=1);
$root = realpath((string) ($argv[1] ?? ''));
if (!is_string($root) || !is_dir($root)) throw new RuntimeException('Missing disposable Node.');
chdir($root);
$_GET = ['route' => (string) ($argv[2] ?? 'info')];
$_SERVER['REQUEST_METHOD'] = (string) ($argv[3] ?? 'GET');
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['HTTP_HOST'] = 'disposable.example';
$_SERVER['CONTENT_LENGTH'] = '999999999';
putenv('POFF_TEST_AUTH_BYPASS=0');
register_shutdown_function(static function (): void { fwrite(STDERR, (string) http_response_code()); });
if (($argv[4] ?? '') === 'standalone') {
    require __DIR__ . '/../src/mcp/server.php';
} else {
    require __DIR__ . '/../src/mcp/dispatcher.php';
    $response = mcpDispatchJsonRoute($_GET['route'], $root, '/index.php#mcp', null, $root . '/poff.config.toon');
    mcpJsonResponse($response ?? ['route' => 'info']);
}
