<?php
declare(strict_types=1);

/** Shared filesystem path checks used by local viewer and API adapters. */
final class PoffFilesystemPathPolicy
{
    /** Capture an already-resolved target. Callers remain responsible for path admission. */
    public static function captureIdentity(string $path, ?string $expectedType = null): ?array
    {
        if ($path === '') {
            return null;
        }

        clearstatcache(true, $path);
        $identity = @lstat($path);
        $resolved = realpath($path);
        if (!is_string($resolved) || !is_array($identity)
            || !isset($identity['mode'], $identity['dev'], $identity['ino'])) {
            return null;
        }

        $mode = $identity['mode'] & 0170000;
        $matchesType = match ($expectedType) {
            'file' => $mode === 0100000,
            'folder' => $mode === 0040000,
            null => true,
            default => false,
        };
        if (!$matchesType) {
            return null;
        }

        return [
            'path' => $resolved,
            'device' => (int) $identity['dev'],
            'inode' => (int) $identity['ino'],
        ];
    }

    public static function hasSymlinkComponent(string $rootDir, string $relativePath): bool
    {
        $root = realpath($rootDir);
        if (!is_string($root) || $root === '' || !is_dir($root)) {
            return true;
        }

        $normalized = str_replace('\\', '/', trim($relativePath, "/\\"));
        $currentPath = $root;
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                return true;
            }
            $currentPath .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($currentPath)) {
                return true;
            }
        }

        return false;
    }

    public static function hasNodeBoundaryMarker(string $directory): bool
    {
        foreach (['poff.node.json', '.poff-auth.php', 'auth.config.php'] as $marker) {
            $path = $directory . DIRECTORY_SEPARATOR . $marker;
            if (is_link($path) || is_file($path)) {
                return true;
            }
        }

        return false;
    }

    public static function crossesNodeBoundary(string $rootDir, string $relativePath): bool
    {
        $root = realpath($rootDir);
        if (!is_string($root) || $root === '' || !is_dir($root)) {
            return true;
        }

        $normalized = str_replace('\\', '/', trim($relativePath, "/\\"));
        $currentPath = $root;
        foreach (explode('/', $normalized) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                return true;
            }
            $currentPath .= DIRECTORY_SEPARATOR . $segment;
            if (is_dir($currentPath) && self::hasNodeBoundaryMarker($currentPath)) {
                return true;
            }
        }

        return false;
    }

    public static function containsNodeBoundaryBelow(string $directory, int $maxEntries = 5000, int $maxDepth = 24): bool
    {
        $root = realpath($directory);
        if (!is_string($root) || $root === '' || !is_dir($root)) {
            return true;
        }

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST,
                RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            $entriesSeen = 0;
            foreach ($iterator as $entry) {
                $entriesSeen++;
                if ($entriesSeen > max(0, $maxEntries) || $iterator->getDepth() + 1 > max(0, $maxDepth)) {
                    return true;
                }
                if (!$entry->isLink() && $entry->isDir() && self::hasNodeBoundaryMarker($entry->getPathname())) {
                    return true;
                }
            }
        } catch (Throwable) {
            return true;
        }

        return false;
    }
}
