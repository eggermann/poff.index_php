<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/mcp/helpers.php';

echo json_encode(mcpBuildInfoRouteResponse('/pageoff/index.php#mcp', [
    'created' => false,
    'updated' => true,
    'config' => ['name' => 'pageoff', 'tree' => []],
    'configPath' => '/private/node/poff.config.toon',
]), JSON_UNESCAPED_SLASHES);
