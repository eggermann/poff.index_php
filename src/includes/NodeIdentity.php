<?php
declare(strict_types=1);

final class PoffNodeIdentity
{
    private const FILE_NAME = 'poff.node.json';
    private const LOCK_FILE_NAME = '.poff-node-identity.lock';
    private const MAX_IDENTITY_BYTES = 4096;

    public static function path(string $rootDir): string
    {
        return rtrim($rootDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . self::FILE_NAME;
    }

    public static function normalizeId(mixed $value): string
    {
        $id = trim(is_string($value) ? $value : '');
        return preg_match('/^poff_node_[a-f0-9]{32}$/', $id) === 1 ? $id : '';
    }

    public static function read(string $rootDir): ?string
    {
        $resolvedRoot = realpath($rootDir);
        if (!is_string($resolvedRoot) || $resolvedRoot === '' || !is_dir($resolvedRoot)) {
            return null;
        }

        $identityPath = self::path($resolvedRoot);
        if (!file_exists($identityPath) && !is_link($identityPath)) {
            return null;
        }
        if (is_link($identityPath) || !is_file($identityPath)) {
            throw new RuntimeException('PageOff node identity file is invalid.');
        }

        return self::readId($identityPath);
    }

    public static function ensure(string $rootDir): string
    {
        $resolvedRoot = realpath($rootDir);
        if (!is_string($resolvedRoot) || $resolvedRoot === '' || !is_dir($resolvedRoot)) {
            throw new RuntimeException('PageOff node root is not an existing directory.');
        }

        $lockPath = $resolvedRoot . DIRECTORY_SEPARATOR . self::LOCK_FILE_NAME;
        if (is_link($lockPath)) {
            throw new RuntimeException('Could not lock PageOff node identity.');
        }
        $lockHandle = @fopen($lockPath, 'c');
        if (!is_resource($lockHandle)) {
            throw new RuntimeException('Could not lock PageOff node identity.');
        }

        try {
            if (!flock($lockHandle, LOCK_EX)) {
                throw new RuntimeException('Could not lock PageOff node identity.');
            }

            $identityPath = self::path($resolvedRoot);
            if (is_file($identityPath)) {
                return self::readId($identityPath);
            }
            if (is_link($identityPath)) {
                throw new RuntimeException('PageOff node identity file is invalid.');
            }

            $identity = [
                'schemaVersion' => 1,
                'id' => self::newId(),
                'createdAt' => date('c'),
            ];
            return self::writeIdentity($resolvedRoot, $identity);
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    public static function rotate(string $rootDir): array
    {
        if (!class_exists('PoffConfig', false)) {
            require_once __DIR__ . '/PoffConfig.php';
        }

        return PoffConfig::withNodeMutationLock(
            $rootDir,
            static fn(): array => self::rotateWithIdentityLock($rootDir)
        );
    }

    private static function rotateWithIdentityLock(string $rootDir): array
    {
        $resolvedRoot = realpath($rootDir);
        if (!is_string($resolvedRoot) || $resolvedRoot === '' || !is_dir($resolvedRoot)) {
            throw new RuntimeException('PageOff node root is not an existing directory.');
        }

        $lockPath = $resolvedRoot . DIRECTORY_SEPARATOR . self::LOCK_FILE_NAME;
        if (is_link($lockPath)) {
            throw new RuntimeException('Could not lock PageOff node identity.');
        }
        $lockHandle = @fopen($lockPath, 'c');
        if (!is_resource($lockHandle)) {
            throw new RuntimeException('Could not lock PageOff node identity.');
        }

        try {
            if (!flock($lockHandle, LOCK_EX)) {
                throw new RuntimeException('Could not lock PageOff node identity.');
            }

            $identityPath = self::path($resolvedRoot);
            if (is_link($identityPath) || !is_file($identityPath)) {
                throw new RuntimeException('PageOff node identity file is missing or invalid.');
            }

            $current = self::readIdentity($identityPath);
            $previousId = is_array($current) ? self::normalizeId($current['id'] ?? null) : '';
            if ($previousId === '') {
                throw new RuntimeException('PageOff node identity file is invalid.');
            }
            $identity = [
                'schemaVersion' => 1,
                'id' => self::newId(),
                'createdAt' => is_array($current) && is_string($current['createdAt'] ?? null)
                    ? $current['createdAt']
                    : date('c'),
                'rotatedAt' => date('c'),
            ];
            $newId = self::writeIdentity($resolvedRoot, $identity);

            return [
                'previousId' => $previousId,
                'id' => $newId,
            ];
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    private static function newId(): string
    {
        return 'poff_node_' . bin2hex(random_bytes(16));
    }

    private static function writeIdentity(string $rootDir, array $identity): string
    {
        $identityPath = self::path($rootDir);
        $temporaryPath = tempnam($rootDir, '.poff-node-identity-');
        if (!is_string($temporaryPath) || $temporaryPath === '') {
            throw new RuntimeException('Could not create PageOff node identity file.');
        }

        try {
            $json = json_encode($identity, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $contents = is_string($json) ? $json . "\n" : '';
            $writer = $GLOBALS['__poff_node_identity_writer'] ?? null;
            $written = is_callable($writer)
                ? $writer($temporaryPath, $contents)
                : @file_put_contents($temporaryPath, $contents);
            if (!is_string($json) || !is_int($written) || $written !== strlen($contents)) {
                throw new RuntimeException('Could not write PageOff node identity file.');
            }
            if (!rename($temporaryPath, $identityPath)) {
                throw new RuntimeException('Could not store PageOff node identity file.');
            }
        } finally {
            if (is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }

        return (string) ($identity['id'] ?? '');
    }

    private static function readId(string $identityPath): string
    {
        $decoded = self::readIdentity($identityPath);
        $id = is_array($decoded) ? self::normalizeId($decoded['id'] ?? null) : '';
        if ($id === '') {
            throw new RuntimeException('PageOff node identity file is invalid.');
        }

        return $id;
    }

    private static function readIdentity(string $identityPath): ?array
    {
        if (is_link($identityPath) || !is_file($identityPath)) {
            throw new RuntimeException('PageOff node identity file is invalid.');
        }
        $stream = @fopen($identityPath, 'rb');
        if (!is_resource($stream)) {
            throw new RuntimeException('PageOff node identity file is invalid.');
        }
        try {
            $stat = fstat($stream);
            if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
                throw new RuntimeException('PageOff node identity file is invalid.');
            }
            $contents = stream_get_contents($stream, self::MAX_IDENTITY_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if (!is_string($contents) || strlen($contents) > self::MAX_IDENTITY_BYTES) {
            throw new RuntimeException('PageOff node identity file exceeds the safe read limit.');
        }
        $decoded = json_decode($contents, true);
        return is_array($decoded) ? $decoded : null;
    }
}
