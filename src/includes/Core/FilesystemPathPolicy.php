<?php
declare(strict_types=1);

/** Shared filesystem path checks used by local viewer and API adapters. */
final class PoffFilesystemPathPolicy
{
    /** Operator and runtime state cannot be addressed as a public Work. */
    public static function isReservedWorkName(string $name): bool
    {
        $name = strtolower(trim($name));
        return in_array($name, [
            'poff.node.json', 'poff.config.json', 'poff.config.toon', 'auth.config.php',
            'edit.allow', 'edit.not-allow', '.edit.allow', '.edit.not-allow',
            '.works', '.layout', '.env',
        ], true) || str_starts_with($name, '.poff-') || str_starts_with($name, '.env.');
    }

    public static function isUnsafePublicServerFilename(string $name): bool
    {
        $basename = strtolower(basename(str_replace('\\', '/', trim($name))));
        return self::isServerControlName($basename) || self::isActiveContentName($basename);
    }

    private static function isServerControlName(string $basename): bool
    {
        if (self::isReservedWorkName($basename) || in_array($basename, ['.htaccess', '.user.ini', 'php.ini'], true)) {
            return true;
        }

        return preg_match('/(?:^|\\.)(?:php[0-9]*|phtml|pht|phar|phps|inc|cgi|pl|fcgi|fpl)(?:\\.|$)/i', $basename) === 1;
    }

    private static function isActiveContentName(string $basename): bool
    {
        $activeContentExtensions = ['html', 'htm', 'xhtml', 'shtml', 'svg', 'svgz', 'mht', 'mhtml', 'xml', 'xsl', 'xslt'];
        return in_array(strtolower(pathinfo($basename, PATHINFO_EXTENSION)), $activeContentExtensions, true);
    }

    /** Only the Work path is public. Its managed sidecars move separately. */
    public static function allowsWorkMove(string $source, string $destinationParent, string $name, string $type): bool
    {
        $source = trim($source, "/\\");
        $name = trim($name) !== '' ? trim($name) : basename($source);
        if ($source === '' || $name === '' || strpbrk($name, "/\\\0") !== false) {
            return false;
        }
        foreach ([$source, trim($destinationParent, "/\\"), $name] as $path) {
            if ($path === '') {
                continue;
            }
            foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
                $segment = strtolower(trim($segment));
                if ($segment === '' || str_starts_with($segment, '.') || $segment === 'node_modules'
                    || $segment === 'index.php' || self::isReservedWorkName($segment)) {
                    return false;
                }
            }
        }
        if ($type !== 'file') {
            return true;
        }
        $old = strtolower(basename($source));
        $new = strtolower($name);
        // Existing HTML/SVG Works can move without turning other files into active content.
        return !self::isServerControlName($old) && !self::isServerControlName($new)
            && (!self::isActiveContentName($new)
                || pathinfo($old, PATHINFO_EXTENSION) === pathinfo($new, PATHINFO_EXTENSION));
    }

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

    private static function canInspectDirectory(string $directory): bool
    {
        // POSIX requires both listing entries and searching the directory for markers.
        return is_readable($directory) && (PHP_OS_FAMILY === 'Windows' || is_executable($directory));
    }

    /** Treat incomplete scans like ownership boundaries. */
    public static function containsNodeBoundaryBelow(string $directory, int $maxEntries = 5000, int $maxDepth = 24): bool
    {
        $root = realpath($directory);
        if (!is_string($root) || $root === '' || !is_dir($root) || !self::canInspectDirectory($root)) {
            return true;
        }

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            $entriesSeen = 0;
            foreach ($iterator as $entry) {
                $entriesSeen++;
                if ($entriesSeen > max(0, $maxEntries) || $iterator->getDepth() + 1 > max(0, $maxDepth)) {
                    return true;
                }
                if (!$entry->isLink() && $entry->isDir()
                    && (!self::canInspectDirectory($entry->getPathname()) || self::hasNodeBoundaryMarker($entry->getPathname()))) {
                    return true;
                }
            }
        } catch (Throwable) {
            return true;
        }

        return false;
    }
}
