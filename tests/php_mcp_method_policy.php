<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/mcp/helpers.php';

$cases = [
    ['create', 'GET'],
    ['create', 'POST'],
    ['edit-config', 'GET'],
    ['edit-config', 'PUT'],
    ['export-content', 'GET'],
    ['convert-offered', 'GET'],
    ['remote-reference-status', 'GET'],
    ['remote-reference-status', 'POST'],
];
$result = [];
foreach ($cases as [$route, $method]) {
    $result[$route . ':' . $method] = mcpHttpRouteMethodPolicy($route, $method);
}

echo json_encode($result, JSON_UNESCAPED_SLASHES);
