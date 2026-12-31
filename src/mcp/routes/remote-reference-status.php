<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../../includes/viewer/utils.php';
require_once __DIR__ . '/../../includes/PoffConfig.php';
require_once __DIR__ . '/../../includes/NodeIdentity.php';
require_once __DIR__ . '/../../includes/Core/RemoteNodeAddresses.php';
require_once __DIR__ . '/../../includes/Converter.php';

function handleRemoteReferenceStatus(
    string $rootDir,
    array $input,
    string $method,
    ?callable $fetchRemote = null
): array {
    if (strtoupper($method) !== 'POST') {
        return ['ok' => false, 'error' => 'Use POST to check a remote reference.'];
    }

    $path = trim((string) ($input['path'] ?? ''), "/\\");
    $reference = cmsResolveConfiguredRemoteTreeReference($rootDir, $path);
    if (!is_array($reference)) {
        return ['ok' => false, 'error' => 'Remote reference not found.'];
    }

    $access = mcpEditorAccessState($rootDir, (string) ($reference['parentRelativePath'] ?? ''));
    if (!$access['allowed']) {
        return ['ok' => false] + $access;
    }

    $nodeId = PoffNodeIdentity::normalizeId($reference['remoteNodeId'] ?? null);
    $workId = PoffConfig::normalizeWorkId($reference['remoteWorkId'] ?? null);
    $hasWorkIdentity = ($reference['hasStableReference'] ?? false) === true;
    $hasNodeIdentity = ($reference['hasStableNodeReference'] ?? false) === true;
    if ($nodeId === '' || (!$hasWorkIdentity && !$hasNodeIdentity)) {
        return mcpRemoteReferenceStatusResult('unknown');
    }

    // Older clients supply only the path. Never probe a replacement for a selected edge.
    if (array_key_exists('reference', $input)) {
        $expected = $input['reference'];
        if (!is_array($expected) || ($expected['nodeId'] ?? null) !== $nodeId
            || ($expected['workId'] ?? null) !== $workId) {
            return ['ok' => false, 'staleTarget' => true, 'error' => 'Mounted reference changed. Reload before checking.'];
        }
    }

    $addresses = PoffRemoteNodeAddresses::load($rootDir);
    $address = PoffRemoteNodeAddresses::normalizeUrl($addresses[$nodeId] ?? null);
    if ($address === '') {
        return mcpRemoteReferenceStatusResult('unknown');
    }

    $query = $hasWorkIdentity
        ? ['ajax' => 'resolve', 'nodeId' => $nodeId, 'workId' => $workId]
        : ['ajax' => 'node-identity'];
    $url = $address . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $fetchRemote ??= static fn(string $target): array => Converter::httpRequestPinned(
        'GET',
        $target,
        null,
        ['Accept: application/json'],
        5,
        8192
    );

    try {
        $response = $fetchRemote($url);
    } catch (Throwable) {
        return mcpRemoteReferenceStatusResult('unavailable');
    }
    if (!is_array($response) || ($response['ok'] ?? false) !== true) {
        return mcpRemoteReferenceStatusResult('unavailable');
    }

    $payload = json_decode((string) ($response['body'] ?? ''), true);
    if (!is_array($payload)) {
        return mcpRemoteReferenceStatusResult('unknown');
    }

    if ($hasWorkIdentity) {
        if (($payload['resolved'] ?? null) === false) {
            return mcpRemoteReferenceStatusResult('unavailable');
        }
        if (($payload['resolved'] ?? null) !== true) {
            return mcpRemoteReferenceStatusResult('unknown');
        }
        $reportedNodeId = PoffNodeIdentity::normalizeId($payload['nodeId'] ?? null);
        $reportedWorkId = PoffConfig::normalizeWorkId($payload['workId'] ?? null);
        if ($reportedNodeId === '' || $reportedWorkId === '') {
            return mcpRemoteReferenceStatusResult('unknown');
        }
        if (!hash_equals($nodeId, $reportedNodeId) || !hash_equals($workId, $reportedWorkId)) {
            return mcpRemoteReferenceStatusResult('identity-conflict');
        }
        return mcpRemoteReferenceStatusResult('available');
    }

    $reportedNodeId = PoffNodeIdentity::normalizeId($payload['nodeId'] ?? null);
    if ($reportedNodeId === '') {
        return mcpRemoteReferenceStatusResult('unknown');
    }
    return mcpRemoteReferenceStatusResult(
        hash_equals($nodeId, $reportedNodeId) ? 'available' : 'identity-conflict'
    );
}

function mcpRemoteReferenceStatusResult(string $status): array
{
    $labels = [
        'available' => 'Available',
        'unavailable' => 'Unavailable',
        'identity-conflict' => 'Identity conflict',
        'unknown' => 'Unknown',
    ];
    return [
        'ok' => true,
        'status' => $status,
        'label' => $labels[$status] ?? $labels['unknown'],
    ];
}
