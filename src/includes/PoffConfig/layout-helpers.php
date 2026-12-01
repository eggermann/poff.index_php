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

    public static function writeManagedLayoutFiles(string $layoutDir, array $managedFiles): void
    {
        if (self::layoutDirectoryIsLinked($layoutDir)) {
            return;
        }

        foreach ($managedFiles as $name => $contents) {
            if ($contents === null) {
                continue;
            }

            $targetPath = $layoutDir . DIRECTORY_SEPARATOR . $name;
            if (is_link($targetPath)) {
                continue;
            }
            if (trim($contents) === '') {
                if (is_file($targetPath)) {
                    unlink($targetPath);
                }
                continue;
            }

            if (!is_dir($layoutDir)) {
                mkdir($layoutDir, 0755, true);
            }

            if (self::layoutDirectoryIsLinked($layoutDir) || is_link($targetPath) || !is_dir($layoutDir)) {
                continue;
            }
            $targetExists = file_exists($targetPath);
            $permissions = $targetExists ? @fileperms($targetPath) : (0666 & ~umask());
            if (!is_int($permissions)
                || ($targetExists && (!is_file($targetPath) || ($permissions & 0222) === 0 || !is_writable($targetPath)))) {
                continue;
            }
            $temporaryPath = @tempnam($layoutDir, '.poff-layout-');
            if ($temporaryPath === false) {
                continue;
            }
            try {
                if (@file_put_contents($temporaryPath, $contents, LOCK_EX) !== strlen($contents)
                    || !@chmod($temporaryPath, $permissions & 0777)
                    || is_link($targetPath)
                    || !@rename($temporaryPath, $targetPath)) {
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

        return $base . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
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

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($layoutDir, FilesystemIterator::SKIP_DOTS)
        );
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

        $entries = scandir($dir);
        if ($entries === false) {
            return false;
        }

        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                return false;
            }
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

    public static function readSafeLayoutFileContents(string $layoutDir, string $fileName): ?string
    {
        if (!self::isSafeLayoutFile($layoutDir, $fileName)) {
            return null;
        }
        $path = rtrim($layoutDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
        $stream = @fopen($path, 'rb');
        if (!is_resource($stream)) {
            return null;
        }
        try {
            $stat = fstat($stream);
            if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
                return null;
            }
            $contents = stream_get_contents($stream, self::MAX_LAYOUT_TEXT_FILE_BYTES + 1);
        } finally {
            fclose($stream);
        }
        return is_string($contents) && strlen($contents) <= self::MAX_LAYOUT_TEXT_FILE_BYTES
            ? $contents
            : null;
    }
}
