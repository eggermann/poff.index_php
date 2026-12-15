<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/Converter.php';
require_once __DIR__ . '/../src/mcp/helpers.php';
require_once __DIR__ . '/../src/mcp/routes/converter-network.php';

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-offer-context-' . bin2hex(random_bytes(6));
if (!mkdir($root, 0700, true)) {
    throw new RuntimeException('Could not create disposable Node root.');
}
$_SERVER = [
    'HTTPS' => 'on',
    'HTTP_HOST' => 'ambient.example',
    'SCRIPT_NAME' => '/ambient.php',
];

try {
    $missingContext = handleConverterOffers([
        'rootDir' => $root,
        'input' => [],
    ]);
    if (($missingContext['ok'] ?? true) !== false
        || ($missingContext['error'] ?? '') !== 'Node URL must be provided by the request adapter.') {
        throw new RuntimeException('Converter offers accepted ambient request context.');
    }

    $explicitUrl = 'https://adapter.example/pageoff/index.php';
    $explicitContext = handleConverterOffers([
        'rootDir' => $root,
        'input' => [],
        'nodeUrl' => $explicitUrl,
        'nodeId' => 'adapter-node',
    ]);
    if (($explicitContext['node']['url'] ?? '') !== $explicitUrl
        || ($explicitContext['node']['endpoint'] ?? '') !== 'https://adapter.example/pageoff/index.php?mcp=1&route=convert-offered'
        || ($explicitContext['node']['id'] ?? '') !== 'adapter-node') {
        throw new RuntimeException('Converter offers did not preserve adapter-supplied Node identity and URL.');
    }

    echo json_encode(['ok' => true, 'explicitNodeContext' => true], JSON_THROW_ON_ERROR);
} finally {
    rmdir($root);
}
