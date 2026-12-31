<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../../includes/Core/RemoteNodeAddresses.php';
require_once __DIR__ . '/../../includes/Converter.php';

function handleReconnectNode(string $rootDir, array $input, string $method, ?callable $fetchIdentity = null): array
{
    if ($method !== 'POST') {
        return ['ok' => false, 'error' => 'Use POST to update a node address.'];
    }

    $access = mcpEditorAccessState($rootDir);
    if (!$access['allowed']) {
        return ['ok' => false] + $access;
    }

    $nodeId = PoffNodeIdentity::normalizeId($input['nodeId'] ?? null);
    $url = PoffRemoteNodeAddresses::normalizeUrl($input['url'] ?? null);
    if ($nodeId === '' || $url === '') {
        return ['ok' => false, 'error' => 'Supply the node ID and its HTTPS entrypoint URL.'];
    }

    try {
        $localId = PoffNodeIdentity::read($rootDir);
        if ($localId === $nodeId) {
            return ['ok' => false, 'error' => 'This is the local node ID.'];
        }
        $previous = PoffRemoteNodeAddresses::addressForUpdate($rootDir, $nodeId);
        // Keep the network request outside both local locks.
        $fetchIdentity ??= 'mcpFetchRemoteNodeIdentity';
        $reportedId = $fetchIdentity($url);
        if (PoffNodeIdentity::normalizeId($reportedId) !== $nodeId) {
            return ['ok' => false, 'error' => 'The address did not confirm the expected node ID.'];
        }
        return PoffConfig::withNodeMutationLock($rootDir, static function () use (
            $rootDir, $localId, $nodeId, $url, $previous
        ): array {
            $access = mcpEditorAccessState($rootDir);
            if (!$access['allowed']) {
                return ['ok' => false, 'error' => 'Editor access expired or was revoked.'] + $access;
            }
            if (PoffNodeIdentity::read($rootDir) !== $localId) {
                return ['ok' => false, 'error' => 'Local node identity changed during verification. Reconnect again.'];
            }
            PoffRemoteNodeAddresses::remember($rootDir, $nodeId, $url, $previous);
            return ['ok' => true, 'nodeId' => $nodeId, 'url' => $url];
        });
    } catch (RuntimeException $exception) {
        return ['ok' => false, 'error' => $exception->getMessage()];
    }
}

function mcpFetchRemoteNodeIdentity(string $url): ?string
{
    $url = PoffRemoteNodeAddresses::normalizeUrl($url);
    if ($url === '') {
        return null;
    }

    $response = Converter::httpRequestPinned(
        'GET',
        $url . (str_contains($url, '?') ? '&' : '?') . 'ajax=node-identity',
        null,
        ['Accept: application/json'],
        5,
        4096
    );
    if (($response['ok'] ?? false) !== true || (int) ($response['status'] ?? 0) !== 200) {
        return null;
    }

    $payload = json_decode((string) ($response['body'] ?? ''), true);
    return is_string($payload['nodeId'] ?? null) ? $payload['nodeId'] : null;
}
