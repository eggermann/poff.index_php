<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/viewer/utils/http.php';
require_once __DIR__ . '/../src/mcp/routes/prompt-template.php';

$urls = [
    'localHttp' => 'http://127.0.0.1:1234/v1/chat/completions',
    'remoteHttps' => 'https://api.example.test/v1/chat/completions',
    'file' => 'file:///etc/passwd',
    'ftp' => 'ftp://127.0.0.1/private',
    'javascript' => 'javascript:alert(1)',
    'missingHost' => 'https:///path',
];
$accepted = [];
foreach ($urls as $name => $url) {
    $accepted[$name] = cmsHttpNormalizeEndpoint($url) !== null;
}
$rejectedTransport = [
    'get' => cmsHttpGet($urls['file']),
    'post' => cmsHttpPost($urls['file'], [], []),
    'stream' => cmsHttpPostStream($urls['file'], [], []),
    'mcpPost' => mcpPromptHttpPost($urls['file'], [], []),
];
echo json_encode([
    'accepted' => $accepted,
    'rejectedTransport' => array_map(static fn(array $result): bool =>
        empty($result['ok']) && (int) ($result['status'] ?? -1) === 0 && ($result['body'] ?? null) === '',
        $rejectedTransport
    ),
], JSON_UNESCAPED_SLASHES);
