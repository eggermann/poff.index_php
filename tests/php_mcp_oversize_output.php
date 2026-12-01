<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/mcp/helpers.php';

register_shutdown_function(static function (): void {
    fwrite(STDERR, 'HTTP_STATUS=' . http_response_code());
});

mcpJsonResponse(['payload' => str_repeat('x', MCP_JSON_MAX_RESPONSE_BYTES)]);
