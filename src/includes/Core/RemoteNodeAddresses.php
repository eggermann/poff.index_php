<?php
declare(strict_types=1);

require_once __DIR__ . '/../NodeIdentity.php';

final class PoffRemoteNodeAddresses
{
    private const FILE_NAME = '.poff-node-addresses.json';
    private const LOCK_NAME = '.poff-node-addresses.lock';
    private const MAX_FILE_BYTES = 1048576;
    private const MAX_ADDRESSES = 5000;

    public static function normalizeUrl(mixed $value): string
    {
        $url = is_string($value) ? trim($value) : '';
        if ($url === '' || preg_match('/[[:space:][:cntrl:]\\\\]/', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return '';
        }
        return $url;
    }

    public static function load(string $rootDir): array
    {
        try {
            return self::read($rootDir);
        } catch (RuntimeException) {
            return [];
        }
    }

    public static function confirmedNodeUrl(array $addresses, array $reference): string
    {
        if (($reference['externalNode'] ?? false) !== true || !empty($reference['remoteWorkId'])
            || !empty($reference['externalWork'])) {
            return '';
        }
        $nodeId = PoffNodeIdentity::normalizeId($reference['remoteNodeId'] ?? null);
        return $nodeId === '' ? '' : self::normalizeUrl($addresses[$nodeId] ?? '');
    }

    public static function parentLinkUrl(array $addresses, array $reference): string
    {
        $confirmed = self::confirmedNodeUrl($addresses, $reference);
        return $confirmed !== '' ? $confirmed : self::normalizeUrl($reference['linkUrl'] ?? null);
    }

    public static function workUrl(array $addresses, array $reference): string
    {
        $nodeId = PoffNodeIdentity::normalizeId($reference['remoteNodeId'] ?? null);
        $workId = $reference['remoteWorkId'] ?? null;
        if ($nodeId === '' || !is_string($workId) || !preg_match('/^poff_[a-z0-9._-]{1,120}$/iD', $workId)) {
            return '';
        }
        $address = self::normalizeUrl($addresses[$nodeId] ?? '');
        return $address === '' ? '' : $address . '?' . http_build_query([
            'ajax' => 'resolve',
            'nodeId' => $nodeId,
            'workId' => $workId,
            'open' => '1',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Empty means this peer has no address. Do not treat read failures as first contact. */
    public static function addressForUpdate(string $rootDir, string $nodeId): string
    {
        return self::storedAddress(self::read($rootDir), $nodeId);
    }

    private static function storedAddress(array $addresses, string $nodeId): string
    {
        if (!array_key_exists($nodeId, $addresses)) {
            return '';
        }
        $current = $addresses[$nodeId];
        if (!is_string($current) || self::normalizeUrl($current) !== $current || $current === '') {
            throw new RuntimeException('Invalid stored node address.');
        }
        return $current;
    }

    public static function remember(string $rootDir, string $nodeId, string $url, ?string $expectedAddress = null): void
    {
        $nodeId = PoffNodeIdentity::normalizeId($nodeId);
        $url = self::normalizeUrl($url);
        $resolvedRoot = realpath($rootDir);
        if ($nodeId === '' || $url === '' || $resolvedRoot === false || !is_dir($resolvedRoot)) {
            throw new RuntimeException('Invalid node address.');
        }

        $lockPath = self::path($resolvedRoot, self::LOCK_NAME);
        $lock = is_link($lockPath) ? false : @fopen($lockPath, 'c');
        if (!is_resource($lock)) {
            throw new RuntimeException('Unable to lock node addresses.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Unable to lock node addresses.');
            }
            $addresses = self::read($resolvedRoot);
            if (($addresses[$nodeId] ?? null) === $url) {
                return;
            }
            // Another confirmation of this same URL is already a success above.
            // A different value for this peer means our probe is stale.
            if ($expectedAddress !== null && self::storedAddress($addresses, $nodeId) !== $expectedAddress) {
                throw new RuntimeException('The node address changed during verification. Check the current address and retry.');
            }
            $addresses[$nodeId] = $url;
            if (count($addresses) > self::MAX_ADDRESSES) {
                throw new RuntimeException('Node address list exceeds the safe entry limit.');
            }
            $temporary = @tempnam($resolvedRoot, '.poff-node-address-');
            if ($temporary === false) {
                throw new RuntimeException('Unable to create node address file.');
            }
            try {
                // tempnam can silently choose the system temporary directory.
                if (realpath(dirname($temporary)) !== $resolvedRoot) {
                    throw new RuntimeException('Unable to save node addresses.');
                }
                $json = json_encode($addresses, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
                if (strlen($json) > self::MAX_FILE_BYTES) {
                    throw new RuntimeException('Node address list exceeds the safe read limit.');
                }
                $writer = $GLOBALS['__poff_remote_node_addresses_writer'] ?? null;
                $written = is_callable($writer)
                    ? $writer($temporary, $json)
                    : @file_put_contents($temporary, $json);
                if ($written !== strlen($json)
                    || !@rename($temporary, self::path($resolvedRoot, self::FILE_NAME))) {
                    throw new RuntimeException('Unable to save node addresses.');
                }
            } finally {
                if (is_file($temporary)) {
                    @unlink($temporary);
                }
            }
        } finally {
            fclose($lock);
        }
    }

    private static function path(string $rootDir, string $name): string
    {
        return rtrim($rootDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
    }

    private static function read(string $rootDir): array
    {
        $path = self::path($rootDir, self::FILE_NAME);
        if (is_link($path)) {
            throw new RuntimeException('Invalid node address file.');
        }
        if (!file_exists($path)) {
            return [];
        }
        $stream = @fopen($path, 'rb');
        if (!is_resource($stream)) {
            throw new RuntimeException('Invalid node address file.');
        }
        try {
            $stat = fstat($stream);
            if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
                throw new RuntimeException('Invalid node address file.');
            }
            $value = stream_get_contents($stream, self::MAX_FILE_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if (is_string($value) && strlen($value) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('Node address list exceeds the safe read limit.');
        }
        $addresses = is_string($value) ? json_decode($value, true) : null;
        if (!is_array($addresses)) {
            throw new RuntimeException('Invalid node address file.');
        }
        if (count($addresses) > self::MAX_ADDRESSES) {
            throw new RuntimeException('Node address list exceeds the safe entry limit.');
        }
        return $addresses;
    }
}
