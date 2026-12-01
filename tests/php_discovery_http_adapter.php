<?php
declare(strict_types=1);

// The only content root is the disposable test directory supplied by the test.
$root = realpath((string) ($argv[1] ?? ''));
if (!is_string($root) || !is_dir($root)) throw new RuntimeException('Missing test Node.');
chdir($root);
$_GET = ['route' => 'converter-offers'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['HTTP_HOST'] = 'disposable.example';
register_shutdown_function(static function (): void {
    fwrite(STDERR, (string) http_response_code());
});
require __DIR__ . '/../src/mcp/server.php';
