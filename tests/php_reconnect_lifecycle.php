<?php
declare(strict_types=1);

// Run an intervening operation at the point where a network probe returns.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/mcp/routes/reconnect-node.php';

$workspace = $argv[1];
$scenario = $argv[2];
$root = $workspace . '/receiver';
if (!mkdir($root, 0700) || !mkdir($workspace . '/sessions', 0700)) {
    throw new RuntimeException('Expected an empty temporary workspace.');
}
session_save_path($workspace . '/sessions');
putenv('POFF_TEST_AUTH_BYPASS=0');
putenv('POFF_AUTH_STATE_DIR=' . $workspace . '/credentials');
$hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
file_put_contents($root . '/.poff-auth.php', "<?php return ['passwordHash' => '$hash'];");
$store = new PoffCredentials($root);
$credential = $store->issue('editor', ['editor']);
$_SERVER['HTTP_X_POFF_EDITOR_AUTH'] = $credential['token'];
PoffNodeIdentity::ensure($root);
$peer = 'poff_node_1234567890abcdef1234567890abcdef';
$other = 'poff_node_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
$initial = 'https://original.example/';
$proposed = 'https://first.example/';
$newer = 'https://second.example/';
$map = $root . '/.poff-node-addresses.json';
if ($scenario === 'invalid-before') {
    file_put_contents($map, json_encode([$peer => null], JSON_THROW_ON_ERROR));
} elseif (!in_array($scenario, ['first-contact', 'invalid-during'], true)) {
    PoffRemoteNodeAddresses::remember($root, $peer, $initial);
}
$probed = false;
$answer = handleReconnectNode($root, ['nodeId' => $peer, 'url' => $proposed], 'POST',
    static function (string $url) use ($root, $scenario, $store, $credential, $peer, $other, $newer, $map, &$probed): string {
        $probed = true;
        if ($scenario === 'revoked') {
            if (!$store->revokeToken($credential['token'])) {
                throw new LogicException('Could not revoke the test credential.');
            }
        } elseif ($scenario === 'invalid-during') {
            file_put_contents($map, json_encode([$peer => null], JSON_THROW_ON_ERROR));
        } elseif ($scenario === 'rotated') {
            PoffNodeIdentity::rotate($root);
        } else {
            $node = $scenario === 'other-peer' ? $other : $peer;
            $address = $scenario === 'same-destination' ? $url : $newer;
            $update = handleReconnectNode($root, ['nodeId' => $node, 'url' => $address], 'POST',
                static fn(): string => $node);
            if (!$update['ok']) {
                throw new LogicException('Second editor update failed.');
            }
        }
        return $peer;
    });
$addresses = PoffRemoteNodeAddresses::load($root);
echo json_encode([
    'probed' => $probed, 'ok' => $answer['ok'], 'error' => $answer['error'] ?? '',
    'peer' => array_key_exists($peer, $addresses) ? $addresses[$peer] : '', 'other' => $addresses[$other] ?? '',
], JSON_THROW_ON_ERROR);
