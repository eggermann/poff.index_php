<?php

trait PoffConfigCoreHelpers
{
    private static function withMetadataWriteLock(string $configPath, callable $callback): mixed
    {
        $configDirectoryPath = dirname($configPath);
        $unresolvedSegments = [];
        $existingDirectoryPath = $configDirectoryPath;
        while (!is_dir($existingDirectoryPath) || is_link($existingDirectoryPath)) {
            $parentPath = dirname($existingDirectoryPath);
            if ($parentPath === $existingDirectoryPath) {
                throw new RuntimeException('Could not lock PageOff metadata.');
            }
            array_unshift($unresolvedSegments, basename($existingDirectoryPath));
            $existingDirectoryPath = $parentPath;
        }
        $resolvedExistingDirectory = realpath($existingDirectoryPath);
        if (!is_string($resolvedExistingDirectory) || $resolvedExistingDirectory === '') {
            throw new RuntimeException('Could not lock PageOff metadata.');
        }
        $configDirectory = rtrim($resolvedExistingDirectory, DIRECTORY_SEPARATOR);
        if ($unresolvedSegments !== []) {
            $configDirectory .= DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $unresolvedSegments);
        }

        $processUser = function_exists('posix_geteuid') ? (string) posix_geteuid() : (string) getmyuid();
        $lockDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'poff-config-locks-' . hash('sha256', $processUser);
        if (!is_dir($lockDirectory) && !@mkdir($lockDirectory, 0700) && !is_dir($lockDirectory)) {
            throw new RuntimeException('Could not lock PageOff metadata.');
        }
        if (is_link($lockDirectory) || !is_dir($lockDirectory)) {
            throw new RuntimeException('Could not lock PageOff metadata.');
        }
        @chmod($lockDirectory, 0700);

        $lockPath = $lockDirectory . DIRECTORY_SEPARATOR . hash(
            'sha256',
            $configDirectory
        ) . '.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException('Could not lock PageOff metadata.');
        }
        $lockHandle = @fopen($lockPath, 'c');
        if (!is_resource($lockHandle)) {
            throw new RuntimeException('Could not lock PageOff metadata.');
        }
        @chmod($lockPath, 0600);

        try {
            if (!flock($lockHandle, LOCK_EX)) {
                throw new RuntimeException('Could not lock PageOff metadata.');
            }
            return $callback();
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /** Serialize operations that move a Work while editor saves may still target its old path. */
    public static function withNodeMutationLock(string $nodeRoot, callable $callback): mixed
    {
        $resolvedRoot = realpath($nodeRoot);
        if (!is_string($resolvedRoot) || $resolvedRoot === '' || !is_dir($resolvedRoot)) {
            throw new RuntimeException('Could not lock PageOff Node mutations.');
        }

        $processUser = function_exists('posix_geteuid') ? (string) posix_geteuid() : (string) getmyuid();
        $lockDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'poff-node-mutation-locks-' . hash('sha256', $processUser);
        if (!is_dir($lockDirectory) && !@mkdir($lockDirectory, 0700) && !is_dir($lockDirectory)) {
            throw new RuntimeException('Could not lock PageOff Node mutations.');
        }
        if (is_link($lockDirectory) || !is_dir($lockDirectory)) {
            throw new RuntimeException('Could not lock PageOff Node mutations.');
        }
        @chmod($lockDirectory, 0700);

        $lockPath = $lockDirectory . DIRECTORY_SEPARATOR . hash('sha256', $resolvedRoot) . '.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException('Could not lock PageOff Node mutations.');
        }
        $lockHandle = @fopen($lockPath, 'c');
        if (!is_resource($lockHandle)) {
            throw new RuntimeException('Could not lock PageOff Node mutations.');
        }
        @chmod($lockPath, 0600);

        try {
            if (!flock($lockHandle, LOCK_EX)) {
                throw new RuntimeException('Could not lock PageOff Node mutations.');
            }
            if (class_exists('PoffNodeMutationRecovery')
                && !PoffNodeMutationRecovery::recover($resolvedRoot)) {
                throw new RuntimeException('Node mutation recovery required.');
            }
            if (class_exists('PoffRemoteReferenceMoveRecovery')
                && !PoffRemoteReferenceMoveRecovery::recover($resolvedRoot)) {
                throw new RuntimeException('Remote reference move recovery required.');
            }
            if (class_exists('PoffGeneratedWorkRecovery')
                && !PoffGeneratedWorkRecovery::recover($resolvedRoot)) {
                throw new RuntimeException('Generated Work recovery required.');
            }
            if (class_exists('PoffLayoutMutationRecovery')
                && !PoffLayoutMutationRecovery::recover($resolvedRoot)) {
                throw new RuntimeException('Layout mutation recovery required.');
            }
            if (class_exists('PoffParentTreeSyncRecovery')
                && !PoffParentTreeSyncRecovery::recover($resolvedRoot)) {
                throw new RuntimeException('Parentfolder metadata recovery required.');
            }
            return $callback();
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    public static function uniqueImportedName(string $preferred, string $sourceId, array &$usedNames): string
    {
        $base = trim($preferred);
        if ($base === '') {
            $base = $sourceId;
        }

        if (!isset($usedNames[$base])) {
            $usedNames[$base] = true;
            return $base;
        }

        $candidate = $base . ' (' . $sourceId . ')';
        if (!isset($usedNames[$candidate])) {
            $usedNames[$candidate] = true;
            return $candidate;
        }

        $index = 2;
        while (isset($usedNames[$candidate . ' ' . $index])) {
            $index++;
        }

        $final = $candidate . ' ' . $index;
        $usedNames[$final] = true;
        return $final;
    }

    private static function generateId(): string
    {
        try {
            return 'poff_' . bin2hex(random_bytes(8));
        } catch (Exception $e) {
            return 'poff_' . uniqid();
        }
    }

    public static function newWorkId(): string
    {
        return self::generateId();
    }

    public static function storedWorkId(
        string $dir,
        ?string $fileName = null,
        ?int $maxBytes = self::MAX_FOLDER_CONFIG_BYTES
    ): string
    {
        $configPath = $fileName === null
            ? self::configPath($dir)
            : self::fileConfigPath($dir, $fileName);
        if ($maxBytes !== null && is_file($configPath)) {
            $configSize = @filesize($configPath);
            if ($configSize !== false && $configSize > max(0, $maxBytes)) {
                throw new LengthException('Work configuration exceeds the safe read limit.');
            }
        }
        $config = self::readDecodedConfigFile($configPath, $maxBytes);
        $id = trim((string) ($config['id'] ?? ''));

        return self::normalizeWorkId($id);
    }

    public static function normalizeWorkId(mixed $value): string
    {
        $id = trim(is_string($value) ? $value : '');
        return self::isNormalizedWorkId($id) ? $id : '';
    }

    /** Validate a stored Work ID without accepting whitespace normalization. */
    public static function isNormalizedWorkId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^poff_[a-z0-9._-]{1,120}$/iD', $value) === 1;
    }

    public static function ensureStoredWorkId(
        string $dir,
        ?int $maxBytes = self::MAX_FOLDER_CONFIG_BYTES
    ): string
    {
        $configPath = self::configPath($dir);
        return self::withMetadataWriteLock($configPath, static function () use ($dir, $configPath, $maxBytes): string {
            if (is_link($configPath)) {
                throw new RuntimeException('Refusing to update a linked folder configuration.');
            }
            if ($maxBytes !== null && is_file($configPath)) {
                $configSize = @filesize($configPath);
                if ($configSize !== false && $configSize > max(0, $maxBytes)) {
                    throw new LengthException('Folder configuration exceeds the safe ID update limit.');
                }
            }

            $existing = self::readDecodedConfigFile($configPath, $maxBytes);
            if (is_array($existing)) {
                $existingId = trim((string) ($existing['id'] ?? ''));
                if (self::isNormalizedWorkId($existingId)) {
                    return $existingId;
                }
                $config = $existing;
            } elseif (file_exists($configPath)) {
                throw new RuntimeException('Cannot initialize an ID in an invalid folder configuration.');
            } else {
                $folderName = basename(rtrim($dir, DIRECTORY_SEPARATOR));
                $config = [
                    '$schema' => 'https://dominikeggermann.com/poff-config.schema.json',
                    'folderName' => $folderName,
                    'slug' => self::slugify($folderName),
                    'title' => $folderName,
                    'description' => '',
                    'type' => 'folder',
                    'tree' => [],
                    'treeHash' => hash('sha256', json_encode([])),
                    'work' => self::defaultWork('folder'),
                ];
            }

            $id = self::generateId();
            $config['id'] = $id;
            $config['updatedAt'] = date('c');
            if (!self::writeJsonConfigAtomically($configPath, $config)) {
                throw new RuntimeException('Failed to atomically initialize folder Work ID.');
            }

            return $id;
        });
    }

    public static function editedCapabilities(array $work, mixed $value): array
    {
        // Generic metadata saves cannot grant, replace or clear a Host.
        $value = is_array($value) ? $value : [];
        unset($value['host']);
        if (isset($work['capabilities']['host'])) {
            $value['host'] = $work['capabilities']['host'];
        }
        return $value;
    }

    /** Caller verifies direct remote identity and excludes physical targets under the folder lock. */
    public static function unmountTreeEntry(array &$config, int $index): void
    {
        unset($config['tree'][$index]);
        $config['tree'] = array_values($config['tree']);
        $config['treeHash'] = hash('sha256', json_encode($config['tree']));
        $config['updatedAt'] = date('c');
    }

    public static function reassignWorkIdForCopy(array $workMetadata): array
    {
        $workMetadata['id'] = self::newWorkId();
        // Copying a Folder gives it no submission queue or moderation authority.
        unset($workMetadata['hostInbox']);
        if (is_array($workMetadata['work']['capabilities'] ?? null)) {
            unset($workMetadata['work']['capabilities']['host']);
        }
        if (is_array($workMetadata['work']['capabilities']['converter'] ?? null)) {
            // Capability description may be copied; publication needs new consent.
            if (!is_array($workMetadata['work']['capabilities']['converter']['network'] ?? null)) {
                $workMetadata['work']['capabilities']['converter']['network'] = [];
            }
            $workMetadata['work']['capabilities']['converter']['network']['publish'] = false;
        }
        return $workMetadata;
    }

    public static function findWorkLocationsById(string $rootDir, string $workId, bool $includeHidden = false, ?array &$scan = null): array
    {
        $workId = trim($workId);
        if ($workId === '') {
            return [];
        }

        return self::scanWorkLocations($rootDir, $includeHidden, $workId, null, $scan);
    }

    public static function findWorkLocations(string $rootDir, bool $includeHidden = false, ?callable $project = null, ?array &$scan = null): array
    {
        return self::scanWorkLocations($rootDir, $includeHidden, null, $project, $scan);
    }

    /** Shared only for one discovery operation; callers must start with []. */
    public static function readWorkDiscoveryDirectory(string $directory, array &$scan): array
    {
        if (isset($scan['directories'][$directory])) return $scan['directories'][$directory];
        $names = [];
        foreach (new DirectoryIterator($directory) as $entry) {
            if ($entry->isDot()) continue;
            $scan['entries'] = ($scan['entries'] ?? 0) + 1;
            if (count($names) >= self::MAX_FOLDER_DIRECTORY_ENTRIES
                || $scan['entries'] > self::MAX_FOLDER_TREE_ITEMS) {
                throw new LengthException('Work discovery exceeds the safe directory entry limit.');
            }
            $names[] = $entry->getFilename();
        }
        sort($names, SORT_STRING);
        $scan['directoryReads'] = ($scan['directoryReads'] ?? 0) + 1;
        return $scan['directories'][$directory] = $names;
    }

    private static function readDiscoveryMetadata(string $path, array &$scan): ?array
    {
        $bytesRead = 0;
        $remaining = self::MAX_FOLDER_TOTAL_CONFIG_BYTES - ($scan['configBytes'] ?? 0);
        $decoded = self::readStoredConfigFile($path, min(self::MAX_FOLDER_CONFIG_BYTES, max(0, $remaining)), $bytesRead);
        $scan['configBytes'] = ($scan['configBytes'] ?? 0) + $bytesRead;
        $scan['configReads'] = ($scan['configReads'] ?? 0) + 1;
        return $decoded;
    }

    public static function readWorkDiscoveryConfig(string $path, array &$scan): ?array
    {
        if (!array_key_exists($path, $scan['configs'] ?? [])) {
            $scan['configs'][$path] = self::readDiscoveryMetadata($path, $scan);
        }
        return $scan['configs'][$path];
    }

    private static function scanWorkLocations(string $rootDir, bool $includeHidden, ?string $workIdFilter, ?callable $project = null, ?array &$scan = null): array
    {
        $resolvedRoot = realpath($rootDir);
        if (!is_string($resolvedRoot) || $resolvedRoot === '' || !is_dir($resolvedRoot)) {
            return [];
        }

        $locations = [];
        $visited = [];
        $scan ??= [];
        $scan['workEnumerations'] = ($scan['workEnumerations'] ?? 0) + 1;
        // Explicit reference capture shares accounting with compatibility adapters.
        $readConfig = static function (string $path) use (&$scan): ?array {
            return self::readWorkDiscoveryConfig($path, $scan);
        };
        $readEntries = static function (string $directory) use (&$scan): array {
            return self::readWorkDiscoveryDirectory($directory, $scan);
        };
        $ignoredDirectories = ['build', 'node_modules', 'pages', 'poff', 'scripts', 'src', 'tests', 'vendor'];
        $scanDirectory = null;
        $scanDirectory = static function (string $directory, string $relativePath, int $depth) use (&$scanDirectory, &$locations, &$visited, $includeHidden, $ignoredDirectories, $resolvedRoot, $workIdFilter, $readConfig, $readEntries, &$scan): void {
            if ($depth > self::MAX_FOLDER_TREE_DEPTH) {
                throw new LengthException('Work discovery exceeds the safe depth limit.');
            }
            if (is_link($directory)) {
                return;
            }

            $realDirectory = realpath($directory);
            if (!is_string($realDirectory) || $realDirectory === '' || isset($visited[$realDirectory])) {
                return;
            }
            $visited[$realDirectory] = true;

            $folderConfig = $readConfig(self::configPath($realDirectory));
            $folderWorkId = $folderConfig['id'] ?? null;
            if (is_string($folderWorkId) && trim($folderWorkId) !== '') $scan['workIds'][$folderWorkId]['folder:' . $relativePath] = true;
            if (is_string($folderWorkId) && trim($folderWorkId) !== ''
                && ($workIdFilter === null || $folderWorkId === $workIdFilter)
                && ($includeHidden || self::workPathIsVisible($resolvedRoot, $relativePath, false, $readConfig))) {
                $locations[] = [
                    'id' => $folderWorkId,
                    'type' => 'folder',
                    'path' => $relativePath,
                    'title' => (string) ($folderConfig['title'] ?? basename($realDirectory)),
                ];
            }

            $worksDirectory = $realDirectory . DIRECTORY_SEPARATOR . '.works';
            if (is_dir($worksDirectory) && !is_link($worksDirectory)) {
                foreach ($readEntries($worksDirectory) as $metadataName) {
                    if (!str_ends_with($metadataName, '.config.json')) continue;
                    $metadataPath = $worksDirectory . DIRECTORY_SEPARATOR . $metadataName;
                    $fileName = substr($metadataName, 0, -strlen('.config.json'));
                    $filePath = $realDirectory . DIRECTORY_SEPARATOR . $fileName;
                    if ($fileName === '' || !is_file($filePath) || is_link($filePath)) {
                        continue;
                    }

                    $fileConfig = $readConfig($metadataPath);
                    $fileWorkId = $fileConfig['id'] ?? null;
                    $fileRelativePath = trim($relativePath . '/' . $fileName, '/');
                    if (is_string($fileWorkId) && trim($fileWorkId) !== '') $scan['workIds'][$fileWorkId]['file:' . $fileRelativePath] = true;
                    if (!is_string($fileWorkId) || trim($fileWorkId) === ''
                        || ($workIdFilter !== null && $fileWorkId !== $workIdFilter)
                        || (!$includeHidden && !self::workPathIsVisible($resolvedRoot, $fileRelativePath, true, $readConfig))) {
                        continue;
                    }

                    $locations[] = [
                        'id' => $fileWorkId,
                        'type' => 'file',
                        'path' => $fileRelativePath,
                        'title' => (string) ($fileConfig['title'] ?? $fileName),
                    ];
                }
            }

            foreach ($readEntries($realDirectory) as $entry) {
                if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.') || in_array($entry, $ignoredDirectories, true)) {
                    continue;
                }
                $childPath = $realDirectory . DIRECTORY_SEPARATOR . $entry;
                if (!is_dir($childPath) || is_link($childPath)
                    || PoffFilesystemPathPolicy::hasNodeBoundaryMarker($childPath)) {
                    continue;
                }
                $childRelativePath = trim($relativePath . '/' . $entry, '/');
                $scanDirectory($childPath, $childRelativePath, $depth + 1);
            }
        };

        $scanDirectory($resolvedRoot, '', 0);
        usort($locations, static fn(array $left, array $right): int => strcmp((string) $left['path'], (string) $right['path']));
        if ($project !== null) {
            return array_map(static function (array $location) use ($project, $resolvedRoot, $readConfig): mixed {
                $path = $resolvedRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $location['path']);
                $configPath = $location['type'] === 'folder'
                    ? self::configPath($path)
                    : self::fileConfigPath(dirname($path), basename($path));
                return $project($location, $readConfig($configPath));
            }, $locations);
        }
        return $locations;
    }

    private static function workPathIsVisible(string $rootDir, string $relativePath, bool $isFile, callable $readConfig): bool
    {
        $segments = array_values(array_filter(explode('/', trim(str_replace('\\', '/', $relativePath), '/')), static fn(string $segment): bool => $segment !== ''));
        $directory = $rootDir;
        foreach ($segments as $index => $segment) {
            if (function_exists('cmsIsHiddenSystemEntry') && cmsIsHiddenSystemEntry($segment)) {
                return false;
            }

            $parentConfig = $readConfig(self::configPath($directory));
            foreach (is_array($parentConfig['tree'] ?? null) ? $parentConfig['tree'] : [] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $itemName = trim((string) ($item['name'] ?? ''));
                if ($itemName === $segment && (($item['visible'] ?? true) === false)) {
                    return false;
                }
            }

            $targetPath = $directory . DIRECTORY_SEPARATOR . $segment;
            if ($index < count($segments) - 1 || !$isFile) {
                $directory = $targetPath;
            }
        }

        if ($isFile && $segments !== []) {
            $fileName = $segments[count($segments) - 1];
            $fileDirectory = count($segments) > 1
                ? $rootDir . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, array_slice($segments, 0, -1))
                : $rootDir;
            $fileConfig = $readConfig(self::fileConfigPath($fileDirectory, $fileName));
            if (($fileConfig['visible'] ?? true) === false) {
                return false;
            }
        }

        return true;
    }

    private static function normalizeTemplateMap(mixed $value): array
    {
        return class_exists('Worktype') ? Worktype::normalizeTemplateMap($value) : [];
    }

    public static function trimTemplateMapOverrides(array $templateMap, array $inheritedMap): array
    {
        $normalizedTemplateMap = self::normalizeTemplateMap($templateMap);
        $normalizedInheritedMap = self::normalizeTemplateMap($inheritedMap);

        if ($normalizedTemplateMap === []) {
            return [];
        }

        foreach ($normalizedTemplateMap as $mime => $template) {
            if (isset($normalizedInheritedMap[$mime]) && $normalizedInheritedMap[$mime] === $template) {
                unset($normalizedTemplateMap[$mime]);
            }
        }

        return self::normalizeTemplateMap($normalizedTemplateMap);
    }

    private static function resolveConfigTemplateMap(array $config): array
    {
        $work = isset($config['work']) && is_array($config['work']) ? $config['work'] : [];
        return self::normalizeTemplateMap($work['templateMap'] ?? null);
    }

    private static function normalizeExistingDirectoryPath(string $dir): string
    {
        $resolvedDir = realpath($dir);
        return is_string($resolvedDir) && $resolvedDir !== ''
            ? $resolvedDir
            : rtrim($dir, DIRECTORY_SEPARATOR);
    }

    public static function readStoredConfigFile(
        string $configPath,
        ?int $maxBytes = self::MAX_FOLDER_CONFIG_BYTES,
        ?int &$bytesRead = null
    ): ?array
    {
        $bytesRead = 0;
        $fileName = basename($configPath);
        if ($fileName !== 'poff.config.json' && !str_ends_with($fileName, '.config.json')) {
            return null;
        }
        $metadataDirectory = dirname($configPath);
        if (is_link($configPath)
            || (basename($metadataDirectory) === '.works' && is_link($metadataDirectory))) {
            return null;
        }
        try {
            $contents = self::readBoundedRegularFileContents($configPath, $maxBytes, false, $bytesRead);
        } catch (LengthException) {
            throw new LengthException('Metadata configuration exceeds the safe read limit.');
        }
        if (!is_string($contents)) {
            return null;
        }

        $decoded = json_decode($contents, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** Read one regular file through the opened handle with an optional byte cap. */
    public static function readBoundedRegularFileContents(
        string $path,
        ?int $maxBytes,
        bool $requirePrivate = false,
        ?int &$bytesRead = null
    ): ?string {
        $bytesRead = 0;
        $limit = $maxBytes === null ? null : max(0, $maxBytes);
        clearstatcache(true, $path);
        $pathStat = @lstat($path);
        if (!is_array($pathStat) || (($pathStat['mode'] ?? 0) & 0170000) !== 0100000) {
            return null;
        }
        if ($requirePrivate
            && ((($pathStat['mode'] ?? 0) & 0077) !== 0 || (int) ($pathStat['nlink'] ?? 0) !== 1)) {
            return null;
        }
        if ($limit !== null && (int) ($pathStat['size'] ?? PHP_INT_MAX) > $limit) {
            throw new LengthException('File exceeds the safe read limit.');
        }

        $stream = @fopen($path, 'rb');
        if (!is_resource($stream)) {
            return null;
        }
        try {
            $openedStat = @fstat($stream);
            if (!is_array($openedStat) || (($openedStat['mode'] ?? 0) & 0170000) !== 0100000
                || (int) ($openedStat['dev'] ?? -1) !== (int) ($pathStat['dev'] ?? -2)
                || (int) ($openedStat['ino'] ?? -1) !== (int) ($pathStat['ino'] ?? -2)) {
                return null;
            }
            if ($requirePrivate
                && ((($openedStat['mode'] ?? 0) & 0077) !== 0 || (int) ($openedStat['nlink'] ?? 0) !== 1)) {
                return null;
            }
            if ($limit !== null && (int) ($openedStat['size'] ?? PHP_INT_MAX) > $limit) {
                throw new LengthException('File exceeds the safe read limit.');
            }

            $contents = $limit === null
                ? @stream_get_contents($stream)
                : @stream_get_contents($stream, $limit + 1);
            if (!is_string($contents)) {
                return null;
            }
            $bytesRead = strlen($contents);
            if ($limit !== null && $bytesRead > $limit) {
                throw new LengthException('File exceeds the safe read limit.');
            }

            $finalStat = @fstat($stream);
            if (!is_array($finalStat) || (($finalStat['mode'] ?? 0) & 0170000) !== 0100000
                || (int) ($finalStat['dev'] ?? -1) !== (int) ($openedStat['dev'] ?? -2)
                || (int) ($finalStat['ino'] ?? -1) !== (int) ($openedStat['ino'] ?? -2)) {
                return null;
            }
            if ($requirePrivate
                && ((($finalStat['mode'] ?? 0) & 0077) !== 0 || (int) ($finalStat['nlink'] ?? 0) !== 1)) {
                return null;
            }
            $finalSize = (int) ($finalStat['size'] ?? PHP_INT_MAX);
            if ($limit !== null && $finalSize > $limit) {
                throw new LengthException('File exceeds the safe read limit.');
            }
            if ($finalSize !== $bytesRead) {
                return null;
            }
            return $contents;
        } finally {
            fclose($stream);
        }
    }

    private static function readDecodedConfigFile(
        string $configPath,
        ?int $maxBytes = self::MAX_FOLDER_CONFIG_BYTES
    ): ?array
    {
        return self::readStoredConfigFile($configPath, $maxBytes);
    }

    private static function writeJsonConfigAtomically(string $configPath, array $data): bool
    {
        $metadataDirectory = dirname($configPath);
        if (is_link($configPath)
            || (basename($metadataDirectory) === '.works' && is_link($metadataDirectory))
            || !is_dir($metadataDirectory)) {
            return false;
        }

        $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_FOLDER_CONFIG_BYTES) {
            return false;
        }

        $temporaryPath = @tempnam($metadataDirectory, '.poff-config-');
        if (!is_string($temporaryPath) || $temporaryPath === '') {
            return false;
        }

        $existingPermissions = is_file($configPath) ? @fileperms($configPath) : false;
        $permissions = is_int($existingPermissions)
            ? ($existingPermissions & 0666)
            : (0666 & ~umask());
        $writer = $GLOBALS['__poff_config_json_writer'] ?? null;
        $written = is_callable($writer)
            ? $writer($temporaryPath, $encoded)
            : @file_put_contents($temporaryPath, $encoded, LOCK_EX);
        $ok = $written === strlen($encoded)
            && @chmod($temporaryPath, $permissions)
            && @rename($temporaryPath, $configPath);
        if (!$ok) {
            @unlink($temporaryPath);
        }

        return $ok;
    }

    public static function writeMetadataJsonAtomically(string $configPath, array $data): bool
    {
        $fileName = basename($configPath);
        if ($fileName !== 'poff.config.json' && !str_ends_with($fileName, '.config.json')) {
            return false;
        }

        try {
            return self::withMetadataWriteLock(
                $configPath,
                static fn(): bool => self::writeJsonConfigAtomically($configPath, $data)
            );
        } catch (RuntimeException) {
            return false;
        }
    }

    private static function ancestorDirectories(string $dir): array
    {
        $directories = [];
        $cursor = realpath($dir);
        if (!is_string($cursor) || !is_dir($cursor)) {
            return [];
        }
        $boundary = self::presentationNodeRoot($cursor) ?? realpath(getcwd() ?: '.');
        while ($cursor !== DIRECTORY_SEPARATOR) {
            $directories[] = $cursor;
            if ($cursor === $boundary) {
                break;
            }
            $parent = dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            $cursor = $parent;
        }

        return $directories;
    }

    public static function resolveInheritedTemplateMap(string $dir): array
    {
        $map = [];
        foreach (array_reverse(self::ancestorDirectories($dir)) as $directory) {
            $decoded = self::readDecodedConfigFile(self::configPath($directory));
            if ($decoded === null) {
                continue;
            }

            $map = array_replace($map, self::resolveConfigTemplateMap($decoded));
        }

        return self::normalizeTemplateMap($map);
    }

    public static function resolveEffectiveTemplateMap(string $dir, mixed $localTemplateMap = null): array
    {
        $map = self::resolveInheritedTemplateMap($dir);
        $local = self::normalizeTemplateMap($localTemplateMap);
        if ($local !== []) {
            $map = array_replace($map, $local);
        }

        return self::normalizeTemplateMap($map);
    }

    public static function resolveWorkTemplateState(string $dir, array $work, string $kind, ?string $mime = null, ?string $fileName = null): array
    {
        $normalizedKind = strtolower(trim($kind));
        if ($normalizedKind === '') {
            $normalizedKind = 'other';
        }

        $explicitTemplate = '';
        if (array_key_exists('template', $work) && is_string($work['template'])) {
            $explicitTemplate = Worktype::normalizeTemplateKey($work['template']);
        }

        $effectiveTemplateMap = self::resolveEffectiveTemplateMap($dir, $work['templateMap'] ?? null);
        $suggested = Worktype::resolveTemplateSelection($normalizedKind, $mime, $fileName, $effectiveTemplateMap);

        if ($explicitTemplate !== '') {
            $suggested['template'] = $explicitTemplate;
            $suggested['source'] = 'explicit';
        }

        if ($suggested['template'] === 'video' && Worktype::shouldAutoplayByDefault('video', $normalizedKind, $mime, $fileName)) {
            $suggested['autoplay'] = true;
        }

        $resolvedWork = $work;
        $resolvedWork['templateMap'] = $effectiveTemplateMap;
        $resolvedWork['template'] = $suggested['template'];
        if (!array_key_exists('type', $resolvedWork) || trim((string) $resolvedWork['type']) === '') {
            $resolvedWork['type'] = $normalizedKind;
        }
        if ($suggested['autoplay'] === true) {
            $resolvedWork['autoplay'] = true;
        }

        return [
            'work' => $resolvedWork,
            'template' => $suggested['template'],
            'source' => $suggested['source'],
            'templateMap' => $effectiveTemplateMap,
            'autoplay' => $suggested['autoplay'] ?? false,
        ];
    }

    private static function defaultWork(string $kind, ?string $mime = null, ?string $fileName = null): array
    {
        $selection = Worktype::resolveTemplateSelection($kind, $mime, $fileName);
        $templateKey = (string) ($selection['template'] ?? Worktype::suggestedWorktypeKey($kind, $mime, $fileName));
        $work = Worktype::definition($templateKey, $mime);
        $section = $kind === 'folder' ? 'works' : 'work';
        $work['layout'] = Worktype::normalizeLayout($work['layout'] ?? null, $section);
        if (!isset($work['template']) || trim((string) $work['template']) === '') {
            $work['template'] = $templateKey;
        }
        if (($selection['autoplay'] ?? false) === true) {
            $work['autoplay'] = true;
        }
        $work['type'] = $work['type'] ?? $kind;

        return $work;
    }

    private static function isImplicitDefaultLayoutValue(mixed $layout, string $section): bool
    {
        $normalized = Worktype::normalizeLayout($layout, $section);
        $preset = trim((string) ($normalized['preset'] ?? ''));
        $source = trim((string) ($normalized['source'] ?? ''));
        $sharedName = trim((string) ($normalized['sharedName'] ?? ''));
        $name = trim((string) ($normalized['name'] ?? Worktype::defaultLayoutName()));
        $mode = trim((string) ($normalized['mode'] ?? Worktype::defaultLayoutName()));

        if (!in_array($name, [Worktype::defaultLayoutName(), Worktype::filesystemLayoutName()], true)) {
            return false;
        }
        if (!in_array($mode, [Worktype::defaultLayoutName(), Worktype::filesystemLayoutName()], true)) {
            return false;
        }
        if ($preset !== '' && $preset !== 'actual') {
            return false;
        }
        if ($source !== '' || $sharedName !== '') {
            return false;
        }
        foreach (['template', 'css', 'js', 'sectionTemplate', 'workTemplate', 'worksTemplate', 'directory', 'inheritedDirectory', 'sectionDirectory', 'storage'] as $key) {
            if (!array_key_exists($key, $normalized)) {
                continue;
            }
            $value = $normalized[$key];
            if (is_array($value)) {
                if ($value !== []) {
                    return false;
                }
                continue;
            }
            if (is_string($value) && trim($value) !== '') {
                return false;
            }
            if ($value !== null && !is_string($value) && $value !== [] && $value !== 0 && $value !== false) {
                return false;
            }
        }

        return true;
    }

    private static function resolveInheritedConfiguredLayout(array $directories, string $section, bool $includeCurrentDir = false): ?array
    {
        if (!$includeCurrentDir) {
            array_shift($directories);
        }
        foreach ($directories as $cursor) {
            $decoded = self::readDecodedConfigFile(self::configPath($cursor));
            if ($decoded !== null) {
                $candidateLayout = is_array($decoded['work'] ?? null) ? ($decoded['work']['layout'] ?? null) : null;
                if ($candidateLayout !== null && !self::isImplicitDefaultLayoutValue($candidateLayout, 'works')) {
                    return Worktype::normalizeLayout($candidateLayout, $section);
                }
            }

            if (self::hasWrapperFiles(self::folderLayoutDir($cursor))) {
                return null;
            }
        }

        return null;
    }

    public static function buildFirstLevelTree(
        string $dir,
        ?int $maxEntries = self::MAX_FOLDER_DIRECTORY_ENTRIES,
        ?int &$visitedEntries = null
    ): array
    {
        $tree = [];
        $visitedEntries = 0;

        try {
            $entries = new DirectoryIterator($dir);
            foreach ($entries as $directoryEntry) {
                if ($directoryEntry->isDot()) {
                    continue;
                }
                if ($maxEntries !== null && ++$visitedEntries > max(0, $maxEntries)) {
                    throw new LengthException('Folder contains more entries than the export limit.');
                }

                $entry = $directoryEntry->getFilename();
                if (
                    cmsIsHiddenSystemEntry($entry) ||
                    self::isEditOnlyTreeEntry($entry)
                ) {
                    continue;
                }

                $isDir = $directoryEntry->isDir();
                $modifiedAt = @$directoryEntry->getMTime();

                $tree[] = [
                    'name' => $entry,
                    'slug' => self::slugify($entry),
                    'type' => $isDir ? 'folder' : 'file',
                    'path' => $entry,
                    'modifiedAt' => $modifiedAt ? date('c', (int) $modifiedAt) : null,
                    'visible' => $entry === '.htaccess' ? false : true,
                ];
            }
        } catch (UnexpectedValueException $error) {
            if ($maxEntries !== null) {
                throw new LengthException('Folder could not be scanned completely for export.', 0, $error);
            }
            return [];
        }

        return $tree;
    }

    // A later upload named Mother must not inherit the virtual link's metadata.
    private static function separateParentLinks(array &$stored, array $physical): void
    {
        $occupied = $used = null;
        foreach ($stored as &$item) {
            if (($item['type'] ?? '') !== 'parentlink' || !is_string($item['name'] ?? null)) {
                continue;
            }
            $occupied ??= array_fill_keys(array_column($physical, 'name'), true);
            if (!isset($occupied[$item['name']])) {
                continue;
            }
            $used ??= $occupied + array_fill_keys(array_filter(array_column($stored, 'name'), 'is_string'), true);
            $item['name'] = self::uniqueImportedName($item['name'], 'parent', $used);
            $item['path'] = $item['name'];
            $item['slug'] = self::slugify($item['name']);
        }
    }

    public static function defaultConfig(
        string $dir,
        ?int $maxTreeEntries = self::MAX_FOLDER_DIRECTORY_ENTRIES,
        ?int &$visitedEntries = null
    ): array
    {
        $folderName = basename(rtrim($dir, DIRECTORY_SEPARATOR));
        $tree = self::buildFirstLevelTree($dir, $maxTreeEntries, $visitedEntries);
        $now = date('c');
        // Seed the virtual link only when creating the starter's own root.
        // An existing tree (including one where the owner removed it) wins.
        if (defined('POFF_STARTER_PARENT') && defined('POFF_STARTER_ROOT')
            && realpath($dir) === POFF_STARTER_ROOT
            && !file_exists(self::configPath($dir)) && !is_link(self::configPath($dir))
            && !file_exists($dir . '/poff.node.json')) {
            $used = array_fill_keys(array_column($tree, 'name'), true);
            $name = self::uniqueImportedName('Mother', 'parent', $used);
            $tree[] = [
                'name' => $name,
                'slug' => self::slugify($name),
                'title' => 'Mother · Parent Node',
                'type' => 'parentlink',
                'kind' => 'link',
                'path' => $name,
                'linkUrl' => POFF_STARTER_PARENT['baseUrl'],
                'baseUrl' => POFF_STARTER_PARENT['baseUrl'],
                'poffNode' => POFF_STARTER_PARENT,
                'externalNode' => true,
                'remoteNodeId' => POFF_STARTER_PARENT['nodeId'],
                'work' => ['type' => 'link', 'categories' => ['parentlink']],
                'visible' => true,
                'modifiedAt' => $now,
            ];
        }
        $treeHash = hash('sha256', json_encode($tree));

        return [
            '$schema' => 'https://dominikeggermann.com/poff-config.schema.json',
            'folderName' => $folderName,
            'slug' => self::slugify($folderName),
            'title' => $folderName,
            'description' => '',
            'type' => 'folder',
            'id' => self::generateId(),
            'tree' => $tree,
            'treeHash' => $treeHash,
            'updatedAt' => $now,
            'work' => self::defaultWork('folder'),
        ];
    }

    public static function defaultFileConfig(string $dir, string $fileName, ?string $asName = null): array
    {
        $fullPath = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
        // Move prepares its journal before rename. Read actual bytes at the source.
        $fileName = $asName ?? $fileName;
        $modified = @filemtime($fullPath);
        $size = @filesize($fullPath);
        $now = date('c');
        $mime = MediaType::detectMimeType($fullPath, $fileName);
        $kind = MediaType::classifyExtension($fileName);
        $base = [
            '$schema' => 'https://dominikeggermann.com/poff-config.schema.json',
            'name' => $fileName,
            'slug' => self::slugify($fileName),
            'type' => 'file',
            'kind' => $kind,
            'path' => $fileName,
            'size' => $size !== false ? $size : null,
            'modifiedAt' => $modified ? date('c', (int) $modified) : null,
            'visible' => $fileName === '.htaccess' ? false : true,
            'mimeType' => $mime,
        ];
        $hash = hash('sha256', json_encode($base));
        $base['hash'] = $hash;
        $base['updatedAt'] = $now;
        $base['id'] = self::generateId();
        $base['work'] = self::defaultWork($kind, $mime, $fileName);

        return $base;
    }

    public static function detectMimeType(string $fullPath, string $fileName): ?string
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $known = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'bmp' => 'image/bmp',
            'tif' => 'image/tiff',
            'tiff' => 'image/tiff',
            'heic' => 'image/heic',
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            'avi' => 'video/x-msvideo',
            'mkv' => 'video/x-matroska',
            'm4v' => 'video/x-m4v',
            'mts' => 'video/MP2T',
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
            'm4a' => 'audio/mp4',
            'flac' => 'audio/flac',
            'aac' => 'audio/aac',
            'pdf' => 'application/pdf',
            'txt' => 'text/plain',
            'md' => 'text/markdown',
            'csv' => 'text/csv',
            'json' => 'application/json',
            'log' => 'text/plain',
            'ini' => 'text/plain',
            'yml' => 'text/yaml',
            'yaml' => 'text/yaml',
            'xml' => 'application/xml',
            'html' => 'text/html',
            'htm' => 'text/html',
            'css' => 'text/css',
            'js' => 'application/javascript',
            'rtf' => 'application/rtf',
        ];
        if (isset($known[$ext])) {
            return $known[$ext];
        }

        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $mime = finfo_file($finfo, $fullPath);
                finfo_close($finfo);
                if ($mime !== false) {
                    return $mime;
                }
            }
        }

        return null;
    }

    public static function ensure(string $dir, ?int $maxTreeEntries = self::MAX_FOLDER_DIRECTORY_ENTRIES): array
    {
        $configPath = self::configPath($dir);
        $config = self::withMetadataWriteLock(
            $configPath,
            static fn(): array => self::ensureUnlocked($dir, $maxTreeEntries, true)
        );
        unset($config['hostInbox']);
        return $config;
    }

    /**
     * Read, update and atomically replace one folder config under the same lock.
     * As for file updates, supply the resolved config and the prior stored config.
     * The callback returns ['config' => array, 'error' => ?string].
     */
    public static function updateFolderConfig(
        string $dir,
        callable $update,
        ?int $maxTreeEntries = self::MAX_FOLDER_DIRECTORY_ENTRIES,
        ?callable $beforeWrite = null
    ): array
    {
        $configPath = self::configPath($dir);
        $outcome = self::withMetadataWriteLock($configPath, static function () use ($dir, $configPath, $update, $maxTreeEntries, $beforeWrite): array {
            if ($maxTreeEntries !== null && is_file($configPath)) {
                $configSize = @filesize($configPath);
                if ($configSize !== false && $configSize > self::MAX_FOLDER_CONFIG_BYTES) {
                    throw new LengthException('Folder configuration exceeds the safe read limit.');
                }
            }
            $stored = self::readDecodedConfigFile(
                $configPath,
                $maxTreeEntries === null ? null : self::MAX_FOLDER_CONFIG_BYTES
            );
            $current = self::ensureUnlocked($dir, $maxTreeEntries, false);
            if (is_array($stored)) {
                foreach ($stored as $key => $value) {
                    if (!array_key_exists($key, $current)) {
                        $current[$key] = $value;
                    }
                }
            }
            $result = $update($current, $stored);
            if (!is_array($result) || !is_array($result['config'] ?? null)) {
                return [
                    'config' => $current,
                    'error' => 'Config update did not return a valid config.',
                ];
            }
            if (($result['error'] ?? null) !== null) {
                return $result;
            }

            $updatedConfig = $result['config'];
            if ($beforeWrite !== null && $beforeWrite($configPath, $updatedConfig) !== true) {
                return [
                    'config' => $current,
                    'error' => 'Config transaction pre-commit check failed.',
                ];
            }
            if (!self::writeJsonConfigAtomically($configPath, $updatedConfig)) {
                return [
                    'config' => $current,
                    'error' => 'Failed to atomically write configuration.',
                ];
            }

            $result['config'] = self::hydrateConfigLayout($updatedConfig, $dir);
            return $result;
        });
        // Keep the private queue in the transaction, never in generic editor or MCP responses.
        unset($outcome['config']['hostInbox']);
        return $outcome;
    }

    private static function ensureUnlocked(
        string $dir,
        ?int $maxTreeEntries = self::MAX_FOLDER_DIRECTORY_ENTRIES,
        bool $persistChanges = true
    ): array
    {
        $normalizedDir = self::normalizeExistingDirectoryPath($dir);
        $configPath = self::configPath($dir);
        if ($maxTreeEntries !== null && is_file($configPath)) {
            $configSize = @filesize($configPath);
            if ($configSize !== false && $configSize > self::MAX_FOLDER_CONFIG_BYTES) {
                throw new LengthException('Folder configuration exceeds the safe read limit.');
            }
        }
        $defaults = self::defaultConfig($dir, $maxTreeEntries);
        $existing = self::readDecodedConfigFile(
            $configPath,
            $maxTreeEntries === null ? null : self::MAX_FOLDER_CONFIG_BYTES
        );
        $existingWorkId = is_string($existing['id'] ?? null) ? trim($existing['id']) : '';
        $forceWrite = false;

        if (
            is_array($existing)
            && is_dir($normalizedDir)
            && is_file($configPath)
            && $existingWorkId !== ''
            && (($existing['work'] ?? null) === null || is_array($existing['work']))
        ) {
            $configMtime = @filemtime($configPath);
            $dirMtime = @filemtime($normalizedDir);
            if ($configMtime !== false && $dirMtime !== false && $dirMtime < $configMtime) {
                $fastData = $existing;
                $fastData['folderName'] = $fastData['folderName'] ?? basename(rtrim($dir, DIRECTORY_SEPARATOR));
                $fastData['slug'] = trim((string) ($fastData['slug'] ?? self::slugify((string) $fastData['folderName'])), '-') ?: 'untitled';
                $fastData['title'] = $fastData['title'] ?? '';
                $fastData['description'] = $fastData['description'] ?? '';
                if (empty($fastData['id'])) {
                    $fastData['id'] = self::generateId();
                }
                $existingWork = (isset($fastData['work']) && is_array($fastData['work'])) ? $fastData['work'] : [];
                $fastData['work'] = array_merge(self::defaultWork('folder'), $existingWork);
                $fastData['work']['layout'] = Worktype::normalizeLayout($fastData['work']['layout'] ?? null, 'works');

                return self::hydrateConfigLayout($fastData, $dir);
            }
        }

        $mergedTree = $defaults['tree'];
        if (is_array($existing) && isset($existing['tree']) && is_array($existing['tree'])) {
            self::separateParentLinks($existing['tree'], $mergedTree);
            $existingByName = [];
            foreach ($existing['tree'] as $item) {
                if (!isset($item['name'])) {
                    continue;
                }
                $existingByName[$item['name']] = $item;
            }

            foreach ($mergedTree as &$item) {
                $name = $item['name'];
                if (isset($existingByName[$name]) && is_array($existingByName[$name])) {
                    $existingItem = $existingByName[$name];
                    if (array_key_exists('visible', $existingItem)) {
                        $item['visible'] = $existingItem['visible'];
                    }
                    foreach ($existingItem as $k => $v) {
                        if (in_array($k, ['name', 'type', 'path', 'modifiedAt'], true)) {
                            continue;
                        }
                        if (!array_key_exists($k, $item)) {
                            $item[$k] = $v;
                        } elseif ($k === 'slug' && is_string($v) && trim($v) !== '') {
                            $item[$k] = trim($v);
                        }
                    }
                }
            }
            unset($item);

            $mergedNames = [];
            foreach ($mergedTree as $item) {
                if (isset($item['name']) && is_string($item['name']) && $item['name'] !== '') {
                    $mergedNames[$item['name']] = true;
                }
            }

            foreach ($existing['tree'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $name = trim((string) ($item['name'] ?? ''));
                if ($name === '' || isset($mergedNames[$name])) {
                    continue;
                }
                if (self::isEditOnlyTreeEntry($name)) {
                    continue;
                }
                if (cmsConfiguredTreeLinkTarget($item) === '') {
                    continue;
                }

                $virtualItem = [
                    'name' => $name,
                    'slug' => (string) ($item['slug'] ?? self::slugify($name)),
                    'type' => (string) ($item['type'] ?? 'file'),
                    'path' => (string) ($item['path'] ?? $name),
                    'modifiedAt' => $item['modifiedAt'] ?? null,
                    'visible' => array_key_exists('visible', $item) ? (bool) $item['visible'] : true,
                ];

                foreach ($item as $key => $value) {
                    if (array_key_exists($key, $virtualItem)) {
                        continue;
                    }
                    $virtualItem[$key] = $value;
                }

                $mergedTree[] = $virtualItem;
                $mergedNames[$name] = true;
            }
        }

        $data = $defaults;
        $data['tree'] = $mergedTree;
        $data['treeHash'] = hash('sha256', json_encode($mergedTree));
        $workDefault = self::defaultWork('folder');
        $existingWork = [];
        if (is_array($existing)) {
            // Only the persistence path carries the private queue through a refresh.
            if (isset($existing['hostInbox'])) {
                $data['hostInbox'] = $existing['hostInbox'];
            }
            $data['title'] = $existing['title'] ?? $data['title'] ?? '';
            $data['description'] = $existing['description'] ?? $data['description'] ?? '';
            if (isset($existing['link'])) {
                $data['link'] = $existing['link'];
            }
            if (isset($existing['url'])) {
                $data['url'] = $existing['url'];
            }
            if (isset($existing['id'])) {
                $data['id'] = $existing['id'];
            }
            if (isset($existing['externalSubmissions']) && is_array($existing['externalSubmissions'])) {
                $data['externalSubmissions'] = $existing['externalSubmissions'];
            }
            if (isset($existing['remoteSources']) && is_array($existing['remoteSources'])) {
                $data['remoteSources'] = $existing['remoteSources'];
            }
            $existingWork = (isset($existing['work']) && is_array($existing['work'])) ? $existing['work'] : [];
        }
        $data['work'] = array_merge($workDefault, $existingWork);
        $data['work']['layout'] = Worktype::normalizeLayout($data['work']['layout'] ?? null, 'works');
        if ($existingWork !== $data['work']) {
            $forceWrite = true;
        }
        if (empty($data['id'])) {
            $data['id'] = self::generateId();
        }
        if (empty($data['work'])) {
            $data['work'] = $workDefault;
            $forceWrite = true;
        }
        if (!isset($data['title'])) {
            $data['title'] = '';
        }
        if (!isset($data['description'])) {
            $data['description'] = '';
        }

        $shouldWrite = true;
        if (is_array($existing) && ($existing['treeHash'] ?? '') === $data['treeHash']) {
            $serializedExisting = json_encode([
                'folderName' => $existing['folderName'] ?? null,
                'slug' => $existing['slug'] ?? null,
                'title' => $existing['title'] ?? null,
                'description' => $existing['description'] ?? null,
                'link' => $existing['link'] ?? null,
                'url' => $existing['url'] ?? null,
                'id' => $existing['id'] ?? null,
            ]);
            $serializedData = json_encode([
                'folderName' => $data['folderName'],
                'slug' => $data['slug'],
                'title' => $data['title'],
                'description' => $data['description'],
                'link' => $data['link'] ?? null,
                'url' => $data['url'] ?? null,
                'id' => $data['id'] ?? null,
            ]);
            if ($serializedExisting === $serializedData) {
                $shouldWrite = false;
            }
        }

        if ($shouldWrite) {
            $data['updatedAt'] = date('c');
            if ($persistChanges && !self::writeJsonConfigAtomically($configPath, $data) && $existingWorkId === '') {
                throw new RuntimeException('Failed to persist folder Work identity.');
            }
        }

        return self::hydrateConfigLayout($data, $dir);
    }

    private static function isEditOnlyTreeEntry(string $entry): bool
    {
        return in_array(trim($entry), self::EDIT_ONLY_TREE_ENTRIES, true);
    }

    public static function ensureFileConfig(
        string $dir,
        string $fileName,
        ?int $maxBytes = self::MAX_FOLDER_CONFIG_BYTES
    ): array
    {
        $configPath = self::fileConfigPath($dir, $fileName);
        return self::withMetadataWriteLock(
            $configPath,
            static fn(): array => self::ensureFileConfigUnlocked($dir, $fileName, $maxBytes, true)
        );
    }

    /** File Work transaction; callback receives current config and prior stored config. */
    public static function updateFileConfig(
        string $dir,
        string $fileName,
        callable $update,
        ?callable $beforeWrite = null
    ): array
    {
        $configPath = self::fileConfigPath($dir, $fileName);
        return self::withMetadataWriteLock($configPath, static function () use ($dir, $fileName, $configPath, $update, $beforeWrite): array {
            $stored = self::readDecodedConfigFile($configPath, self::MAX_FOLDER_CONFIG_BYTES);
            $current = self::ensureFileConfigUnlocked($dir, $fileName, self::MAX_FOLDER_CONFIG_BYTES, false);
            if (is_array($stored)) {
                foreach ($stored as $key => $value) {
                    if (!array_key_exists($key, $current)) {
                        $current[$key] = $value;
                    }
                }
            }
            $result = $update($current, $stored);
            if (!is_array($result) || !is_array($result['config'] ?? null)) {
                return ['config' => $current, 'error' => 'Config update did not return a valid config.'];
            }
            if (($result['error'] ?? null) !== null) {
                return $result;
            }
            if ($beforeWrite !== null && $beforeWrite($configPath, $result['config']) !== true) {
                return ['config' => $current, 'error' => 'Config transaction pre-commit check failed.'];
            }
            $metadataDirectory = dirname($configPath);
            if (basename($metadataDirectory) === '.works' && is_link($metadataDirectory)) {
                return ['config' => $current, 'error' => 'Refusing to write through a linked file metadata directory.'];
            }
            if (!is_dir($metadataDirectory)
                && !@mkdir($metadataDirectory, 0755, true)
                && !is_dir($metadataDirectory)) {
                return ['config' => $current, 'error' => 'Could not create file metadata directory.'];
            }
            if (is_link($metadataDirectory)
                || !self::writeJsonConfigAtomically($configPath, $result['config'])) {
                return ['config' => $current, 'error' => 'Failed to atomically write file configuration.'];
            }
            $result['config'] = self::hydrateConfigLayout($result['config'], $dir, $fileName);
            return $result;
        });
    }

    public static function readFileConfig(
        string $dir,
        string $fileName,
        ?int $maxBytes = self::MAX_FOLDER_CONFIG_BYTES
    ): array
    {
        $configPath = self::fileConfigPath($dir, $fileName);
        if ($maxBytes !== null && is_file($configPath)) {
            $configSize = @filesize($configPath);
            if ($configSize !== false && $configSize > max(0, $maxBytes)) {
                throw new LengthException('File configuration exceeds the safe read limit.');
            }
        }
        $defaults = self::defaultFileConfig($dir, $fileName);
        $existing = self::readDecodedConfigFile($configPath, $maxBytes);
        $data = $defaults;
        $existingWork = [];

        if (is_array($existing)) {
            $data['visible'] = $existing['visible'] ?? $data['visible'];
            $data['title'] = $existing['title'] ?? '';
            $data['description'] = $existing['description'] ?? '';
            if (isset($existing['link'])) {
                $data['link'] = $existing['link'];
            }
            if (isset($existing['url'])) {
                $data['url'] = $existing['url'];
            }
            if (isset($existing['id'])) {
                $data['id'] = $existing['id'];
            }
            $existingWork = isset($existing['work']) && is_array($existing['work']) ? $existing['work'] : [];
            foreach ($existing as $key => $value) {
                if (!array_key_exists($key, $data)) {
                    $data[$key] = $value;
                }
            }
        }

        $workDefault = self::defaultWork($data['kind'] ?? 'other', $data['mimeType'] ?? null, $fileName);
        $data['work'] = array_merge($workDefault, $existingWork);
        $data['work']['layout'] = Worktype::normalizeLayout($data['work']['layout'] ?? null, 'work');
        if (empty($data['id'])) {
            $data['id'] = self::generateId();
        }
        if (!isset($data['title'])) {
            $data['title'] = '';
        }
        if (!isset($data['description'])) {
            $data['description'] = '';
        }

        return self::hydrateConfigLayout($data, $dir, $fileName);
    }

    private static function ensureFileConfigUnlocked(
        string $dir,
        string $fileName,
        ?int $maxBytes = self::MAX_FOLDER_CONFIG_BYTES,
        bool $persistChanges = true
    ): array
    {
        $configPath = self::fileConfigPath($dir, $fileName);
        $metadataDirectory = dirname($configPath);
        $sourcePath = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName;
        $resolvedSourcePath = realpath($sourcePath);
        $normalizedSourcePath = is_string($resolvedSourcePath) && $resolvedSourcePath !== ''
            ? $resolvedSourcePath
            : $sourcePath;
        $defaults = self::defaultFileConfig($dir, $fileName);
        $existing = self::readDecodedConfigFile($configPath, $maxBytes);
        $existingWorkId = is_string($existing['id'] ?? null) ? trim($existing['id']) : '';

        if (
            is_array($existing)
            && $existingWorkId !== ''
            && is_file($normalizedSourcePath)
            && (($existing['work'] ?? null) === null || is_array($existing['work']))
        ) {
            $configMtime = @filemtime($configPath);
            $sourceMtime = @filemtime($normalizedSourcePath);
            $sourceSize = @filesize($normalizedSourcePath);
            $existingSize = $existing['size'] ?? null;
            if (
                $configMtime !== false
                && $sourceMtime !== false
                && $sourceMtime < $configMtime
                && ($existingSize === null || $sourceSize === false || (int) $existingSize === (int) $sourceSize)
            ) {
                $fastData = $existing;
                $kind = (string) ($fastData['kind'] ?? MediaType::classifyExtension($fileName));
                $mime = isset($fastData['mimeType']) && is_string($fastData['mimeType']) ? $fastData['mimeType'] : null;
                $fastData['name'] = $fastData['name'] ?? $fileName;
                $fastData['slug'] = trim((string) ($fastData['slug'] ?? self::slugify($fileName)), '-') ?: 'untitled';
                $fastData['type'] = $fastData['type'] ?? 'file';
                $fastData['kind'] = $kind;
                $fastData['path'] = $fastData['path'] ?? $fileName;
                $fastData['visible'] = array_key_exists('visible', $fastData) ? (bool) $fastData['visible'] : true;
                $fastData['title'] = $fastData['title'] ?? '';
                $fastData['description'] = $fastData['description'] ?? '';
                if (!isset($fastData['mimeType']) && $mime !== null) {
                    $fastData['mimeType'] = $mime;
                }
                if (empty($fastData['id'])) {
                    $fastData['id'] = self::generateId();
                }
                $existingWork = (isset($fastData['work']) && is_array($fastData['work'])) ? $fastData['work'] : [];
                $fastData['work'] = array_merge(self::defaultWork($kind, $mime, $fileName), $existingWork);
                $fastData['work']['layout'] = Worktype::normalizeLayout($fastData['work']['layout'] ?? null, 'work');

                return self::hydrateConfigLayout($fastData, $dir, $fileName);
            }
        }

        $data = $defaults;
        $workDefault = self::defaultWork($data['kind'] ?? 'other', $data['mimeType'] ?? null, $fileName);
        $existingWork = [];
        $forceWrite = false;
        if (is_array($existing)) {
            $data['visible'] = $existing['visible'] ?? $data['visible'];
            $data['title'] = $existing['title'] ?? '';
            $data['description'] = $existing['description'] ?? '';
            if (isset($existing['link'])) {
                $data['link'] = $existing['link'];
            }
            if (isset($existing['url'])) {
                $data['url'] = $existing['url'];
            }
            if (isset($existing['id'])) {
                $data['id'] = $existing['id'];
            }
            $existingWork = (isset($existing['work']) && is_array($existing['work'])) ? $existing['work'] : [];
            foreach ($existing as $k => $v) {
                if (array_key_exists($k, $data)) {
                    continue;
                }
                $data[$k] = $v;
            }
        }
        $data['work'] = array_merge($workDefault, $existingWork);
        $data['work']['layout'] = Worktype::normalizeLayout($data['work']['layout'] ?? null, 'work');
        if ($existingWork !== $data['work']) {
            $forceWrite = true;
        }
        if (empty($data['id'])) {
            $data['id'] = self::generateId();
        }
        if (!isset($data['title'])) {
            $data['title'] = '';
        }
        if (!isset($data['description'])) {
            $data['description'] = '';
        }
        if (empty($data['work'])) {
            $data['work'] = $workDefault;
            $forceWrite = true;
        }

        $serializedExisting = is_array($existing) ? json_encode($existing) : '';
        $serializedData = json_encode($data);
        if ($forceWrite || $serializedExisting !== $serializedData) {
            $data['updatedAt'] = date('c');
            if ($persistChanges) {
                $dirPath = dirname($configPath);
                if (!is_dir($dirPath) && !mkdir($dirPath, 0755, true) && !is_dir($dirPath)) {
                    if ($existingWorkId === '') {
                        throw new RuntimeException('Could not create file Work metadata directory.');
                    }
                } elseif (!self::writeJsonConfigAtomically($configPath, $data) && $existingWorkId === '') {
                    throw new RuntimeException('Failed to persist file Work identity.');
                }
            }
        }

        return self::hydrateConfigLayout($data, $dir, $fileName);
    }

    public static function read(
        string $dir,
        ?int $maxTreeEntries = self::MAX_FOLDER_DIRECTORY_ENTRIES
    ): array
    {
        return self::hydrateConfigLayout(self::readFolderData($dir, $maxTreeEntries), $dir);
    }

    /** One scan per lookup. Use the normal physical/virtual merge without loading layout assets. */
    public static function readRouteTree(string $dir, array &$scan): array
    {
        $remaining = self::MAX_FOLDER_TREE_ITEMS - ($scan['entries'] ?? 0);
        $data = self::readFolderData($dir, min(self::MAX_FOLDER_DIRECTORY_ENTRIES, $remaining), $scan);
        $tree = is_array($data['tree'] ?? null) ? $data['tree'] : [];
        $scan['treeItems'] = ($scan['treeItems'] ?? 0) + count($tree);
        if ($scan['treeItems'] > self::MAX_FOLDER_TREE_ITEMS) {
            throw new LengthException('Route lookup exceeds the safe tree item limit.');
        }
        return $tree;
    }

    private static function readFolderData(string $dir, ?int $maxTreeEntries, ?array &$scan = null): array
    {
        $normalizedDir = self::normalizeExistingDirectoryPath($dir);
        $configPath = self::configPath($dir);
        if ($maxTreeEntries !== null && is_file($configPath)) {
            $configSize = @filesize($configPath);
            if ($configSize !== false && $configSize > self::MAX_FOLDER_CONFIG_BYTES) {
                throw new LengthException('Folder configuration exceeds the safe read limit.');
            }
        }
        $defaults = self::defaultConfig($dir, $maxTreeEntries, $visitedEntries);
        if ($scan !== null) {
            $scan['entries'] = ($scan['entries'] ?? 0) + $visitedEntries;
            $existing = self::readDiscoveryMetadata($configPath, $scan);
            // Account before merging, including hidden or stale entries that may be dropped.
            $storedCount = is_array($existing['tree'] ?? null) ? count($existing['tree']) : 0;
            $scan['storedItems'] = ($scan['storedItems'] ?? 0) + $storedCount;
            if ($scan['storedItems'] > self::MAX_FOLDER_TREE_ITEMS) {
                throw new LengthException('Route lookup exceeds the safe stored tree item limit.');
            }
        } else {
            $existing = self::readDecodedConfigFile(
                $configPath,
                $maxTreeEntries === null ? null : self::MAX_FOLDER_CONFIG_BYTES
            );
        }

        if (
            is_array($existing)
            && is_dir($normalizedDir)
            && is_file($configPath)
            && (($existing['work'] ?? null) === null || is_array($existing['work']))
        ) {
            $configMtime = @filemtime($configPath);
            $dirMtime = @filemtime($normalizedDir);
            if ($configMtime !== false && $dirMtime !== false && $dirMtime < $configMtime) {
                $fastData = $existing;
                $fastData['folderName'] = $fastData['folderName'] ?? basename(rtrim($dir, DIRECTORY_SEPARATOR));
                $fastData['slug'] = trim((string) ($fastData['slug'] ?? self::slugify((string) $fastData['folderName'])), '-') ?: 'untitled';
                $fastData['title'] = $fastData['title'] ?? '';
                $fastData['description'] = $fastData['description'] ?? '';
                if (empty($fastData['id'])) {
                    $fastData['id'] = self::generateId();
                }
                $existingWork = (isset($fastData['work']) && is_array($fastData['work'])) ? $fastData['work'] : [];
                $fastData['work'] = array_merge(self::defaultWork('folder'), $existingWork);
                $fastData['work']['layout'] = Worktype::normalizeLayout($fastData['work']['layout'] ?? null, 'works');

                return $fastData;
            }
        }

        $mergedTree = $defaults['tree'];
        if (is_array($existing) && isset($existing['tree']) && is_array($existing['tree'])) {
            self::separateParentLinks($existing['tree'], $mergedTree);
            $existingByName = [];
            foreach ($existing['tree'] as $item) {
                if (!isset($item['name'])) {
                    continue;
                }
                $existingByName[$item['name']] = $item;
            }

            foreach ($mergedTree as &$item) {
                $name = $item['name'];
                if (isset($existingByName[$name]) && is_array($existingByName[$name])) {
                    $existingItem = $existingByName[$name];
                    if (array_key_exists('visible', $existingItem)) {
                        $item['visible'] = $existingItem['visible'];
                    }
                    foreach ($existingItem as $k => $v) {
                        if (in_array($k, ['name', 'type', 'path', 'modifiedAt'], true)) {
                            continue;
                        }
                        if (!array_key_exists($k, $item)) {
                            $item[$k] = $v;
                        } elseif ($k === 'slug' && is_string($v) && trim($v) !== '') {
                            $item[$k] = trim($v);
                        }
                    }
                }
            }
            unset($item);

            $mergedNames = [];
            foreach ($mergedTree as $item) {
                if (isset($item['name']) && is_string($item['name']) && $item['name'] !== '') {
                    $mergedNames[$item['name']] = true;
                }
            }

            foreach ($existing['tree'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $name = trim((string) ($item['name'] ?? ''));
                if ($name === '' || isset($mergedNames[$name])) {
                    continue;
                }
                if (self::isEditOnlyTreeEntry($name)) {
                    continue;
                }
                if (cmsConfiguredTreeLinkTarget($item) === '') {
                    continue;
                }

                $virtualItem = [
                    'name' => $name,
                    'slug' => (string) ($item['slug'] ?? self::slugify($name)),
                    'type' => (string) ($item['type'] ?? 'file'),
                    'path' => (string) ($item['path'] ?? $name),
                    'modifiedAt' => $item['modifiedAt'] ?? null,
                    'visible' => array_key_exists('visible', $item) ? (bool) $item['visible'] : true,
                ];

                foreach ($item as $key => $value) {
                    if (array_key_exists($key, $virtualItem)) {
                        continue;
                    }
                    $virtualItem[$key] = $value;
                }

                $mergedTree[] = $virtualItem;
                $mergedNames[$name] = true;
            }
        }

        $data = $defaults;
        $data['tree'] = $mergedTree;
        $data['treeHash'] = hash('sha256', json_encode($mergedTree));
        $workDefault = self::defaultWork('folder');
        $existingWork = [];
        if (is_array($existing)) {
            $data['title'] = $existing['title'] ?? $data['title'] ?? '';
            $data['description'] = $existing['description'] ?? $data['description'] ?? '';
            if (isset($existing['link'])) {
                $data['link'] = $existing['link'];
            }
            if (isset($existing['url'])) {
                $data['url'] = $existing['url'];
            }
            if (isset($existing['id'])) {
                $data['id'] = $existing['id'];
            }
            if (isset($existing['externalSubmissions']) && is_array($existing['externalSubmissions'])) {
                $data['externalSubmissions'] = $existing['externalSubmissions'];
            }
            $existingWork = (isset($existing['work']) && is_array($existing['work'])) ? $existing['work'] : [];
        }
        $data['work'] = array_merge($workDefault, $existingWork);
        $data['work']['layout'] = Worktype::normalizeLayout($data['work']['layout'] ?? null, 'works');
        if (empty($data['id'])) {
            $data['id'] = self::generateId();
        }
        if (empty($data['work'])) {
            $data['work'] = $workDefault;
        }
        if (!isset($data['title'])) {
            $data['title'] = '';
        }
        if (!isset($data['description'])) {
            $data['description'] = '';
        }

        return $data;
    }
}
