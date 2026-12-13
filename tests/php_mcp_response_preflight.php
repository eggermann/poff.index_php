<?php
declare(strict_types=1);

define('MCP_JSON_MAX_RESPONSE_BYTES', (int) ($argv[1] ?? 62));
require_once __DIR__ . '/../src/mcp/helpers.php';

register_shutdown_function(static function (): void {
    fwrite(STDERR, 'HTTP_STATUS=' . http_response_code());
});

$payload = match ($argv[2] ?? 'control') {
    'unicode' => ['x' => 'é'],
    'emoji' => ['x' => '💩'],
    'invalid' => ['x' => "\xC3("],
    'nested' => ['a' => ['b' => 'x']],
    default => ['x' => str_repeat("\x01", 8)],
};

mcpJsonResponse($payload);
