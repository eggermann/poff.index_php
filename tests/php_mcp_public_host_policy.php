<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/auth.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/Converter.php';
require_once __DIR__ . '/../src/includes/viewer/render.php';
require_once __DIR__ . '/../src/mcp/helpers.php';
require_once __DIR__ . '/../src/mcp/routes/create.php';
require_once __DIR__ . '/../src/mcp/routes/remote-content.php';

$hosts = [
    '',
    'localhost',
    'service.localhost',
    '127.0.0.1',
    '10.0.0.1',
    '192.168.1.1',
    '169.254.10.1',
    '8.8.8.8',
    '::1',
    'fe80::1',
    'fc00::1',
    'fd00::1',
    '2606:4700:4700::1111',
];
$results = [];
foreach ($hosts as $host) {
    $results[$host] = [
        'core' => PoffPublicHostPolicy::isPrivate($host),
        'create' => mcpUrlHostIsPrivate($host),
        'remote' => mcpRemoteUrlHostIsPrivate($host),
        'legacy' => mcp_url_host_is_private($host),
    ];
}

echo json_encode($results, JSON_UNESCAPED_SLASHES);
