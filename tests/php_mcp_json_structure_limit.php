<?php
declare(strict_types=1);

require __DIR__ . '/../src/mcp/helpers.php';

register_shutdown_function(static function (): void {
    fwrite(STDERR, 'HTTP_STATUS=' . http_response_code());
});

$raw = '[' . implode(',', array_fill(0, MCP_JSON_MAX_REQUEST_NODES + 1, '0')) . ']';
mcpRequireRequestDataWithinLimit(mcpDecodeRequestData($raw, [], strlen($raw)));
echo '{"unexpected":"request structure was accepted"}';
