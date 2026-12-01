<?php
declare(strict_types=1);

require __DIR__ . '/../src/mcp/helpers.php';

$maxBytes = max(0, (int) ($argv[1] ?? 4));
$raw = (string) ($argv[2] ?? '');
echo json_encode(mcpDecodeRequestData($raw, [], $maxBytes), JSON_UNESCAPED_SLASHES);
