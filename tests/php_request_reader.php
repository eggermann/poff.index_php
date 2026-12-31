<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/mcp/helpers.php';

foreach ([['{}', 150000000], ['', 0], ['x', 0], [str_repeat('x', 131073), 131072],
          [str_repeat('y', 200000), 65536], [str_repeat('z', 65536), 65536]] as [$body, $limit]) {
    $stream = fopen('php://memory', 'w+b');
    fwrite($stream, $body);
    rewind($stream);
    $actual = mcpReadRequestBytes($stream, $limit);
    if ($actual !== substr($body, 0, $limit + 1) || ftell($stream) !== strlen($actual)) {
        throw new RuntimeException('Incorrect request length or overflow sentinel');
    }
    fclose($stream);
}
echo "ok\n";
