<?php

trait PoffConfigLayoutHelpers
{
    public static function configPath(string $dir): string
    {
        return rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'poff.config.json';
    }

    public static function fileConfigPath(string $dir, string $fileName): string
    {
        return rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.works' . DIRECTORY_SEPARATOR . $fileName . '.config.json';
    }

    public static function folderLayoutDir(string $dir): string
    {
        return rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.layout';
    }

    public static function fileLayoutDir(string $dir, string $fileName): string
    {
        return rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.works' . DIRECTORY_SEPARATOR . $fileName . '.layout';
    }

    public static function relativeLayoutPath(string $itemPath, bool $isFile): string
    {
        $normalized = str_replace('\\', '/', trim($itemPath, "/\\"));
        if (!$isFile) {
            return $normalized === '' ? '.layout' : $normalized . '/.layout';
        }

        if ($normalized === '') {
            return '.works/unknown.layout';
        }

        $fileName = basename($normalized);
        $dirName = dirname($normalized);
        if ($dirName === '.' || $dirName === DIRECTORY_SEPARATOR) {
            $dirName = '';
        }

        return ($dirName !== '' ? $dirName . '/' : '') . '.works/' . $fileName . '.layout';
    }

    public static function publicFolderLayoutPath(string $itemPath, bool $isFile): string
    {
        $normalized = str_replace('\\', '/', trim($itemPath, "/\\"));
        if ($normalized === '') {
            return '.layout';
        }

        if (!$isFile) {
            return $normalized . '/.layout';
        }

        $dirName = dirname($normalized);
        if ($dirName === '.' || $dirName === DIRECTORY_SEPARATOR) {
            return '.layout';
        }

        return trim($dirName, "/\\") . '/.layout';
    }

    public static function slugify(string $name): string
    {
        $slug = preg_replace('/[^a-z0-9]+/i', '-', strtolower($name));
        return trim($slug, '-') ?: 'untitled';
    }

    public static function defaultLayoutFiles(string $section): array
    {
        return [
            'template.hbs' => null,
            'style.css' => null,
            'script.js' => null,
            self::sectionTemplateFile($section) => null,
        ];
    }

    public static function serializeLayout(mixed $layout, string $section): array
    {
        $resolved = Worktype::normalizeLayout($layout, $section);
        $serialized = [
            'mode' => $resolved['mode'],
            'name' => $resolved['name'],
            'engine' => $resolved['engine'],
            'section' => $resolved['section'],
        ];

        foreach (['preset', 'model', 'stylePrompt'] as $key) {
            if (array_key_exists($key, $resolved)) {
                $serialized[$key] = $resolved[$key];
            }
        }

        if (($resolved['preset'] ?? '') === 'shared' && array_key_exists('sharedName', $resolved)) {
            $serialized['sharedName'] = $resolved['sharedName'];
        }

        return $serialized;
    }

    public static function sectionTemplateFile(string $section): string
    {
        return $section === 'works'
            ? 'works.hbs'
            : 'work.hbs';
    }

    public static function snapshotManagedLayoutDirectories(
        array $directories,
        int $maximumBytes = 33554432,
        ?array $names = null
    ): array|false
    {
        $snapshot = [];
        $totalBytes = 0;
        $managedNames = $names === null
            ? ['template.hbs', 'style.css', 'script.js', 'work.hbs', 'works.hbs']
            : array_values(array_unique($names));
        foreach ($managedNames as $name) {
            if (!is_string($name) || $name === '' || $name === '.' || $name === '..'
                || str_contains($name, '/') || str_contains($name, '\\')) {
                return false;
            }
        }
        foreach (array_values(array_unique($directories)) as $directory) {
            if (!is_string($directory) || $directory === '') {
                return false;
            }
            $parent = dirname($directory);
            if (is_link($directory) || (basename($parent) === '.works' && is_link($parent))) {
                return false;
            }
            $directoryExists = file_exists($directory);
            if ($directoryExists && !is_dir($directory)) {
                return false;
            }
            $directoryMode = $directoryExists ? @fileperms($directory) : false;
            if ($directoryExists && !is_int($directoryMode)) {
                return false;
            }
            $directorySnapshot = [
                'exists' => $directoryExists,
                'mode' => is_int($directoryMode) ? ($directoryMode & 0777) : null,
                'files' => [],
            ];
            foreach ($managedNames as $name) {
                $path = $directory . DIRECTORY_SEPARATOR . $name;
                if (is_link($path)) {
                    return false;
                }
                $exists = file_exists($path);
                if ($exists && !is_file($path)) {
                    return false;
                }
                if (!$exists) {
                    $directorySnapshot['files'][$name] = ['exists' => false];
                    continue;
                }
                $size = @filesize($path);
                $mode = @fileperms($path);
                if (!is_int($size) || $size < 0 || !is_int($mode) || $size > $maximumBytes - $totalBytes) {
                    return false;
                }
                $remainingBytes = max(0, $maximumBytes - $totalBytes);
                $contents = self::readSafeLayoutFileContents($directory, $name, $remainingBytes);
                if (!is_string($contents) || strlen($contents) !== $size) {
                    return false;
                }
                $totalBytes += $size;
                $directorySnapshot['files'][$name] = [
                    'exists' => true,
                    'contents' => $contents,
                    'mode' => $mode & 0777,
                ];
            }
            $snapshot[$directory] = $directorySnapshot;
        }

        return $snapshot;
    }

    public static function restoreManagedLayoutDirectories(array $snapshot): bool
    {
        $success = true;
        foreach ($snapshot as $directory => $directorySnapshot) {
            if (!is_string($directory) || !is_array($directorySnapshot) || is_link($directory)) {
                $success = false;
                continue;
            }
            if (!is_dir($directory)) {
                if (file_exists($directory) || !@mkdir($directory, 0755, true)) {
                    $success = false;
                    continue;
                }
            }
            if (is_link($directory) || (basename(dirname($directory)) === '.works' && is_link(dirname($directory)))) {
                $success = false;
                continue;
            }
            foreach (($directorySnapshot['files'] ?? []) as $name => $fileSnapshot) {
                if (!is_string($name) || $name === '' || $name === '.' || $name === '..'
                    || str_contains($name, '/') || str_contains($name, '\\') || !is_array($fileSnapshot)) {
                    $success = false;
                    continue;
                }
                $path = $directory . DIRECTORY_SEPARATOR . $name;
                if (is_link($path)) {
                    $success = false;
                    continue;
                }
                if (empty($fileSnapshot['exists'])) {
                    if (file_exists($path) && (!is_file($path) || !@unlink($path))) {
                        $success = false;
                    }
                    continue;
                }
                $contents = $fileSnapshot['contents'] ?? null;
                $mode = $fileSnapshot['mode'] ?? null;
                if (!is_string($contents) || !is_int($mode)) {
                    $success = false;
                    continue;
                }
                $temporaryPath = @tempnam($directory, '.poff-layout-rollback-');
                if (!is_string($temporaryPath) || $temporaryPath === '') {
                    $success = false;
                    continue;
                }
                $written = @file_put_contents($temporaryPath, $contents, LOCK_EX);
                $restored = $written === strlen($contents)
                    && @chmod($temporaryPath, $mode)
                    && !is_link($path)
                    && @rename($temporaryPath, $path);
                if (!$restored) {
                    $success = false;
                }
                if (is_file($temporaryPath)) {
                    @unlink($temporaryPath);
                }
            }
            if (!empty($directorySnapshot['exists']) && is_int($directorySnapshot['mode'] ?? null)) {
                if (!@chmod($directory, $directorySnapshot['mode'])) {
                    $success = false;
                }
            } elseif (empty($directorySnapshot['exists']) && self::isDirectoryEmpty($directory)) {
                if (!@rmdir($directory)) {
                    $success = false;
                }
            }
        }

        return $success;
    }

    public static function writeManagedLayoutFiles(string $layoutDir, array $managedFiles): bool
    {
        if (self::layoutDirectoryIsLinked($layoutDir)) {
            return false;
        }

        $snapshotNames = [];
        foreach ($managedFiles as $name => $contents) {
            if ($contents !== null) {
                $snapshotNames[] = $name;
            }
        }
        $snapshot = self::snapshotManagedLayoutDirectories([$layoutDir], 33554432, $snapshotNames);
        if ($snapshot === false) {
            return false;
        }

        $success = true;
        foreach ($managedFiles as $name => $contents) {
            if ($contents === null) {
                continue;
            }

            $targetPath = $layoutDir . DIRECTORY_SEPARATOR . $name;
            if (is_link($targetPath)) {
                $success = false;
                continue;
            }
            if (trim($contents) === '') {
                if (is_file($targetPath)) {
                    if (!@unlink($targetPath)) {
                        $success = false;
                    }
                } elseif (file_exists($targetPath)) {
                    $success = false;
                }
                continue;
            }

            if (!is_dir($layoutDir)) {
                if (!@mkdir($layoutDir, 0755, true) && !is_dir($layoutDir)) {
                    $success = false;
                    continue;
                }
            }

            if (self::layoutDirectoryIsLinked($layoutDir) || is_link($targetPath) || !is_dir($layoutDir)) {
                $success = false;
                continue;
            }
            $targetExists = file_exists($targetPath);
            $permissions = $targetExists ? @fileperms($targetPath) : (0666 & ~umask());
            if (!is_int($permissions)
                || ($targetExists && (!is_file($targetPath) || ($permissions & 0222) === 0 || !is_writable($targetPath)))) {
                $success = false;
                continue;
            }
            $temporaryPath = @tempnam($layoutDir, '.poff-layout-');
            if ($temporaryPath === false) {
                $success = false;
                continue;
            }
            try {
                $writer = $GLOBALS['__poff_managed_layout_writer'] ?? null;
                $written = is_callable($writer)
                    ? $writer($temporaryPath, $contents)
                    : @file_put_contents($temporaryPath, $contents, LOCK_EX);
                if (!is_int($written) || $written !== strlen($contents)
                    || !@chmod($temporaryPath, $permissions & 0777)
                    || is_link($targetPath)
                    || !@rename($temporaryPath, $targetPath)) {
                    $success = false;
                    continue;
                }
            } finally {
                if (is_file($temporaryPath)) {
                    @unlink($temporaryPath);
                }
            }
        }

        if (self::isDirectoryEmpty($layoutDir)) {
            @rmdir($layoutDir);
        }

        if (!$success) {
            self::restoreManagedLayoutDirectories($snapshot);
            return false;
        }

        return true;
    }

    private static function layoutDirectoryIsLinked(string $layoutDir): bool
    {
        if (is_link($layoutDir)) {
            return true;
        }

        $worksDirectory = dirname($layoutDir);
        return basename($worksDirectory) === '.works' && is_link($worksDirectory);
    }

    public static function resolveRelativeDirectory(string $relativeDir): ?string
    {
        $base = realpath(cmsProjectRootDir());
        if ($base === false) {
            return null;
        }

        $normalized = str_replace('\\', '/', trim($relativeDir, "/\\"));
        if ($normalized === '') {
            return null;
        }

        $parts = array_filter(explode('/', $normalized), static fn(string $part): bool => $part !== '');
        foreach ($parts as $part) {
            if ($part === '.' || $part === '..') {
                return null;
            }
        }
        if ($parts === []) {
            return null;
        }

        $candidate = $base;
        foreach ($parts as $part) {
            $candidate .= DIRECTORY_SEPARATOR . $part;
            if (is_link($candidate) || !is_dir($candidate)
                || (defined('POFF_RUNTIME_NODE_ROOT') && PoffFilesystemPathPolicy::hasNodeBoundaryMarker($candidate))) {
                return null;
            }
        }

        $resolved = realpath($candidate);
        $basePrefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!is_string($resolved) || !str_starts_with($resolved, $basePrefix)) {
            return null;
        }

        return $resolved;
    }

    public static function resolveOriginalLayoutDirectory(string $relativeDir, string $nodeRoot): ?string
    {
        $directory = self::resolveRelativeDirectory($relativeDir);
        $root = realpath($nodeRoot);
        if ($directory === null || !is_string($root)) {
            return null;
        }

        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (!str_starts_with($directory, $prefix)) {
            return null;
        }
        $name = basename($directory);
        if ($name !== self::DEFAULT_LAYOUT_FOLDER
            && !(basename(dirname($directory)) === '.works' && str_ends_with($name, '.layout'))) {
            return null;
        }
        $owner = self::presentationNodeRoot($directory);
        if (is_string($owner) && $owner !== $root && str_starts_with($owner, $prefix)) {
            return null;
        }

        return $directory;
    }

    public static function encodeRelativePath(string $path): string
    {
        $parts = explode('/', str_replace('\\', '/', $path));
        $encoded = array_map(static fn(string $part): string => rawurlencode($part), $parts);

        return implode('/', $encoded);
    }

    public static function relativePathFromBase(string $path, string $base): string
    {
        $normalizedPath = str_replace('\\', '/', rtrim($path, DIRECTORY_SEPARATOR));
        $normalizedBase = str_replace('\\', '/', rtrim($base, DIRECTORY_SEPARATOR));
        if ($normalizedPath === $normalizedBase) {
            return '.';
        }
        if (str_starts_with($normalizedPath, $normalizedBase . '/')) {
            return substr($normalizedPath, strlen($normalizedBase) + 1);
        }

        return ltrim($normalizedPath, '/');
    }

    public static function scanLayoutAssets(string $layoutDir): array
    {
        $assets = [];
        $files = [];
        if (!self::isSafeLayoutDirectory($layoutDir)) {
            return [$assets, $files];
        }

        $directories = new RecursiveDirectoryIterator($layoutDir, FilesystemIterator::SKIP_DOTS);
        $nodeBoundedDirectories = new RecursiveCallbackFilterIterator(
            $directories,
            static fn(SplFileInfo $entry): bool => !$entry->isLink()
                && (!$entry->isDir()
                    || !PoffFilesystemPathPolicy::hasNodeBoundaryMarker($entry->getPathname()))
        );
        $iterator = new RecursiveIteratorIterator($nodeBoundedDirectories);
        $entriesSeen = 0;
        $totalBytes = 0;

        foreach ($iterator as $fileInfo) {
            $entriesSeen++;
            if ($entriesSeen > self::MAX_FOLDER_TREE_ITEMS || $iterator->getDepth() > self::MAX_FOLDER_TREE_DEPTH) {
                return [[], []];
            }
            if (!$fileInfo->isFile() || $fileInfo->isLink()) {
                continue;
            }

            $pathName = $fileInfo->getPathname();
            $relativePath = substr($pathName, strlen($layoutDir) + 1);
            if ($relativePath === false || $relativePath === '') {
                continue;
            }

            $relativePath = str_replace('\\', '/', $relativePath);
            if (in_array($relativePath, ['template.hbs', 'style.css', 'script.js'], true)) {
                continue;
            }

            $size = $fileInfo->getSize();
            if ($size < 0 || $size > self::MAX_LAYOUT_ASSET_BYTES - $totalBytes) {
                return [[], []];
            }
            $totalBytes += $size;

            $asset = [
                'name' => basename($relativePath),
                'path' => $relativePath,
                'size' => $size,
                'updatedAt' => date('c', $fileInfo->getMTime()),
            ];
            $assets[] = $asset;
            $files[$relativePath] = $relativePath;
        }

        usort($assets, static fn(array $left, array $right): int => strcasecmp((string) ($left['path'] ?? ''), (string) ($right['path'] ?? '')));

        return [$assets, $files];
    }

    public static function isDirectoryEmpty(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }

        $directory = @opendir($dir);
        if (!is_resource($directory)) {
            return false;
        }

        try {
            while (($entry = readdir($directory)) !== false) {
                if ($entry !== '.' && $entry !== '..') {
                    return false;
                }
            }
        } finally {
            closedir($directory);
        }

        return true;
    }

    public static function hasWrapperFiles(string $layoutDir): bool
    {
        if (!self::isSafeLayoutDirectory($layoutDir)) {
            return false;
        }

        foreach (['template.hbs', 'style.css', 'script.js'] as $fileName) {
            if (self::isSafeLayoutFile($layoutDir, $fileName)) {
                return true;
            }
        }

        return false;
    }

    public static function isSafeLayoutDirectory(string $layoutDir): bool
    {
        $parentDirectory = dirname($layoutDir);
        return !is_link($layoutDir)
            && !(basename($parentDirectory) === '.works' && is_link($parentDirectory));
    }

    public static function isSafeLayoutFile(string $layoutDir, string $fileName): bool
    {
        $path = rtrim($layoutDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
        return self::isSafeLayoutDirectory($layoutDir) && !is_link($path) && is_file($path);
    }

    public static function readSafeLayoutFileContents(
        string $layoutDir,
        string $fileName,
        ?int $maxBytes = null
    ): ?string
    {
        $maxBytes ??= self::MAX_LAYOUT_TEXT_FILE_BYTES;
        if ($maxBytes < 0 || !self::isSafeLayoutFile($layoutDir, $fileName)) {
            return null;
        }
        $path = rtrim($layoutDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
        $pathState = @lstat($path);
        if (!is_array($pathState) || (($pathState['mode'] ?? 0) & 0170000) !== 0100000) {
            return null;
        }
        $stream = @fopen($path, 'rb');
        if (!is_resource($stream)) {
            return null;
        }
        try {
            $stat = @fstat($stream);
            if (!is_array($stat)
                || (($stat['mode'] ?? 0) & 0170000) !== 0100000
                || (int) ($stat['dev'] ?? -1) !== (int) ($pathState['dev'] ?? -2)
                || (int) ($stat['ino'] ?? -1) !== (int) ($pathState['ino'] ?? -2)
                || (int) ($stat['size'] ?? $maxBytes + 1) > $maxBytes) {
                return null;
            }
            $contents = stream_get_contents($stream, $maxBytes + 1);
            $finalStat = @fstat($stream);
        } finally {
            fclose($stream);
        }
        return is_string($contents)
            && is_array($finalStat)
            && (int) ($finalStat['size'] ?? -1) === strlen($contents)
            && strlen($contents) <= $maxBytes
            ? $contents
            : null;
    }
}
