<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/auth.php';

$cases = [
    'directHttps' => [
        'server' => ['HTTPS' => 'on', 'REQUEST_SCHEME' => 'http', 'SERVER_PORT' => '80'],
        'expected' => true,
    ],
    'httpsOffOnHttp' => [
        'server' => ['HTTPS' => 'off', 'REQUEST_SCHEME' => 'http', 'SERVER_PORT' => '80'],
        'expected' => false,
    ],
    'httpsOffOnTlsPort' => [
        'server' => ['HTTPS' => 'off', 'SERVER_PORT' => '443'],
        'expected' => true,
    ],
    'proxySchemeHttps' => [
        'server' => ['REQUEST_SCHEME' => 'https', 'SERVER_PORT' => '8080'],
        'expected' => true,
    ],
    'ambiguousCustomPort' => [
        'server' => ['SERVER_PORT' => '8080'],
        'expected' => false,
    ],
];

$results = [];
foreach ($cases as $name => $case) {
    $_SERVER = $case['server'];
    $results[$name] = cmsRequestIsSecure() === $case['expected'];
}

echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
