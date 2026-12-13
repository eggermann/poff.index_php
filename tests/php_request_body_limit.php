<?php
declare(strict_types=1);

require __DIR__ . '/../src/mcp/helpers.php';

$maxBytes = max(0, (int) ($argv[1] ?? 4));
$raw = (string) ($argv[2] ?? '');
$maxNodes = max(0, (int) ($argv[3] ?? MCP_JSON_MAX_REQUEST_NODES));
$maxDepth = max(0, (int) ($argv[4] ?? MCP_JSON_MAX_REQUEST_DEPTH));
if (isset($argv[3]) || isset($argv[4])) {
    echo json_encode([
        'tooComplex' => mcpJsonRequestExceedsStructureLimit($raw, $maxNodes, $maxDepth),
        'decoded' => mcpDecodeRequestData($raw, [], $maxBytes),
    ], JSON_UNESCAPED_SLASHES);
} else {
    echo json_encode(mcpDecodeRequestData($raw, [], $maxBytes), JSON_UNESCAPED_SLASHES);
}
