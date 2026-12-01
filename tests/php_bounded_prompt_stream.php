<?php
declare(strict_types=1);

require __DIR__ . '/../src/mcp/routes/prompt-template.php';

$limit = max(1, (int) ($argv[1] ?? 4));
$contents = (string) ($argv[2] ?? '');
$stream = fopen('php://temp', 'w+b');
fwrite($stream, $contents);
rewind($stream);
$result = mcpPromptReadBoundedStream($stream, $limit);
fclose($stream);
echo json_encode($result, JSON_UNESCAPED_SLASHES);
