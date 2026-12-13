<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/mcp/helpers.php';

function originPolicyCase(array $server): bool
{
    $_SERVER = $server;
    return cmsRequestOriginIsAllowed();
}

$cases = [
    'same_origin' => originPolicyCase([
        'REQUEST_METHOD' => 'POST',
        'HTTPS' => 'on',
        'HTTP_HOST' => 'node.example:8443',
        'HTTP_ORIGIN' => 'https://node.example:8443',
    ]),
    'same_origin_default_port' => originPolicyCase([
        'REQUEST_METHOD' => 'POST',
        'REQUEST_SCHEME' => 'https',
        'HTTP_HOST' => 'node.example:443',
        'HTTP_ORIGIN' => 'https://node.example',
    ]),
    'same_origin_tls_proxy_request_scheme' => originPolicyCase([
        'REQUEST_METHOD' => 'POST',
        'REQUEST_SCHEME' => 'https',
        'SERVER_PORT' => '8080',
        'HTTP_HOST' => 'node.example',
        'HTTP_ORIGIN' => 'https://node.example',
    ]),
    'same_site_sibling_origin' => originPolicyCase([
        'REQUEST_METHOD' => 'POST',
        'HTTPS' => 'on',
        'HTTP_HOST' => 'node.example',
        'HTTP_ORIGIN' => 'https://editor.node.example',
        'HTTP_SEC_FETCH_SITE' => 'same-site',
    ]),
    'cross_origin' => originPolicyCase([
        'REQUEST_METHOD' => 'POST',
        'HTTPS' => 'on',
        'HTTP_HOST' => 'node.example',
        'HTTP_ORIGIN' => 'https://attacker.example',
    ]),
    'scheme_mismatch' => originPolicyCase([
        'REQUEST_METHOD' => 'POST',
        'HTTPS' => 'on',
        'HTTP_HOST' => 'node.example',
        'HTTP_ORIGIN' => 'http://node.example',
    ]),
    'invalid_origin_port' => originPolicyCase([
        'REQUEST_METHOD' => 'POST',
        'HTTPS' => 'on',
        'HTTP_HOST' => 'node.example',
        'HTTP_ORIGIN' => 'https://node.example:65536',
    ]),
    'opaque_origin' => originPolicyCase([
        'REQUEST_METHOD' => 'POST',
        'HTTPS' => 'on',
        'HTTP_HOST' => 'node.example',
        'HTTP_ORIGIN' => 'null',
    ]),
    'missing_origin_cross_site_metadata' => originPolicyCase([
        'REQUEST_METHOD' => 'POST',
        'HTTP_HOST' => 'node.example',
        'HTTP_SEC_FETCH_SITE' => 'cross-site',
    ]),
    'missing_origin_same_site_metadata' => originPolicyCase([
        'REQUEST_METHOD' => 'POST',
        'HTTP_HOST' => 'node.example',
        'HTTP_SEC_FETCH_SITE' => 'same-site',
    ]),
    'missing_origin_non_browser_client' => originPolicyCase([
        'REQUEST_METHOD' => 'POST',
        'HTTP_HOST' => 'node.example',
    ]),
    'safe_read' => originPolicyCase([
        'REQUEST_METHOD' => 'GET',
        'HTTP_HOST' => 'node.example',
        'HTTP_ORIGIN' => 'https://attacker.example',
    ]),
];

$rootDir = sys_get_temp_dir();
putenv('POFF_TEST_AUTH_BYPASS=1');
$_SERVER = [
    'REQUEST_METHOD' => 'POST',
    'HTTPS' => 'on',
    'HTTP_HOST' => 'node.example',
    'HTTP_ORIGIN' => 'https://attacker.example',
];
$mcpCrossOrigin = mcpEditorAccessState($rootDir);
$_SERVER['HTTP_ORIGIN'] = 'https://node.example';
$mcpSameOrigin = mcpEditorAccessState($rootDir);
$mcpInvalidTarget = mcpEditorAccessState($rootDir, '../outside');
$pathRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-mcp-path-' . bin2hex(random_bytes(6));
mkdir($pathRoot . DIRECTORY_SEPARATOR . 'allowed', 0700, true);
file_put_contents($pathRoot . DIRECTORY_SEPARATOR . '.edit.allow', '');
file_put_contents($pathRoot . DIRECTORY_SEPARATOR . 'allowed' . DIRECTORY_SEPARATOR . 'file.txt', '');
$mcpMissingLeaf = mcpEditorAccessState($pathRoot, 'allowed/missing.txt');
$mcpMissingParent = mcpEditorAccessState($pathRoot, 'allowed/missing/leaf.txt');
$mcpFileParent = mcpEditorAccessState($pathRoot, 'allowed/file.txt/leaf.txt');
unlink($pathRoot . DIRECTORY_SEPARATOR . 'allowed' . DIRECTORY_SEPARATOR . 'file.txt');
unlink($pathRoot . DIRECTORY_SEPARATOR . '.edit.allow');
rmdir($pathRoot . DIRECTORY_SEPARATOR . 'allowed');
rmdir($pathRoot);

$cases['mcp_cross_origin_denied'] = empty($mcpCrossOrigin['allowed'])
    && ($mcpCrossOrigin['error'] ?? '') === 'Cross-origin request denied.';
$cases['mcp_same_origin_allowed'] = !empty($mcpSameOrigin['allowed']);
$cases['mcp_invalid_target_denied'] = empty($mcpInvalidTarget['allowed'])
    && ($mcpInvalidTarget['error'] ?? '') === 'Invalid target path.';
$cases['mcp_missing_leaf_uses_existing_parent'] = !empty($mcpMissingLeaf['allowed']);
$cases['mcp_missing_parent_chain_denied'] = empty($mcpMissingParent['allowed'])
    && ($mcpMissingParent['error'] ?? '') === 'Invalid target path.';
$cases['mcp_file_cannot_be_missing_parent'] = empty($mcpFileParent['allowed'])
    && ($mcpFileParent['error'] ?? '') === 'Invalid target path.';

echo json_encode($cases, JSON_UNESCAPED_SLASHES);
