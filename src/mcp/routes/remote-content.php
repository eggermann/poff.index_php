<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../../includes/Core/RemoteFeedImport.php';
require_once __DIR__ . '/../../includes/Core/PublicHostPolicy.php';
require_once __DIR__ . '/../../includes/viewer/link-targets.php';
require_once __DIR__ . '/../../includes/viewer/render/data.php';

const MCP_REMOTE_HTTP_TIMEOUT_SECONDS = 30;
const MCP_REMOTE_COPY_MAX_FILES = 48;
const MCP_REMOTE_COPY_MAX_FILE_BYTES = 134217728;
const MCP_REMOTE_COPY_MAX_TOTAL_BYTES = 536870912;
const MCP_REMOTE_IMPORT_RECOVERY_SCAN_LIMIT = 5000;
const MCP_REMOTE_IMPORT_STAGE_MAX_ENTRIES = MCP_REMOTE_COPY_MAX_FILES + 8;
const MCP_REMOTE_IMPORT_STAGE_MAX_DEPTH = 1;

function mcpRemoteContentError(string $message, bool $allowed = true): array
{
    return [
        'allowed' => $allowed,
        'error' => $message,
    ];
}

function mcpRemoteTargetFolderSnapshot(string $targetDir): ?array
{
    $resolvedDir = realpath($targetDir);
    $directoryState = is_string($resolvedDir) ? @stat($resolvedDir) : false;
    if (!is_string($resolvedDir) || !is_array($directoryState) || !is_dir($resolvedDir)) {
        return null;
    }

    try {
        $storedConfig = PoffConfig::readStoredConfigFile(PoffConfig::configPath($resolvedDir));
    } catch (LengthException) {
        return null;
    }

    return [
        'path' => $resolvedDir,
        'device' => (int) ($directoryState['dev'] ?? -1),
        'inode' => (int) ($directoryState['ino'] ?? -1),
        'workId' => is_array($storedConfig) ? trim((string) ($storedConfig['id'] ?? '')) : '',
    ];
}

function mcpRemoteUpdateTargetFolderUnderLock(
    string $rootDir,
    string $targetDir,
    array $snapshot,
    callable $update
): array {
    try {
        return PoffConfig::withNodeMutationLock($rootDir, static function () use (
            $rootDir,
            $targetDir,
            $snapshot,
            $update
        ): array {
            $nodeRoot = realpath($rootDir);
            $currentDir = realpath($targetDir);
            $directoryState = is_string($currentDir) ? @stat($currentDir) : false;
            if (!is_string($nodeRoot) || !is_string($currentDir) || !is_array($directoryState)
                || ($currentDir !== $nodeRoot
                    && !str_starts_with($currentDir, rtrim($nodeRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))
                || $currentDir !== (string) ($snapshot['path'] ?? '')
                || (int) ($directoryState['dev'] ?? -1) !== (int) ($snapshot['device'] ?? -2)
                || (int) ($directoryState['ino'] ?? -1) !== (int) ($snapshot['inode'] ?? -2)) {
                return ['error' => 'Import destination moved or changed before the remote update could be saved.'];
            }

            $expectedWorkId = trim((string) ($snapshot['workId'] ?? ''));
            if ($expectedWorkId !== '') {
                try {
                    $storedConfig = PoffConfig::readStoredConfigFile(PoffConfig::configPath($currentDir));
                } catch (LengthException) {
                    $storedConfig = null;
                }
                if (!is_array($storedConfig) || trim((string) ($storedConfig['id'] ?? '')) !== $expectedWorkId) {
                    return ['error' => 'Import destination moved or changed before the remote update could be saved.'];
                }
            }

            return $update($currentDir);
        });
    } catch (RuntimeException) {
        return ['error' => 'Could not acquire the Node mutation lock.'];
    } catch (LengthException) {
        return ['error' => 'Import destination metadata exceeds the safe read limit.'];
    }
}

function mcpRemoteLocalNodeMountError(string $rootDir, string $remoteNodeId): ?string
{
    try {
        return PoffNodeIdentity::read($rootDir) === $remoteNodeId
            ? 'This is the local Node; it cannot be mounted as a remote Node.'
            : null;
    } catch (Throwable) {
        return 'The local Node identity is invalid.';
    }
}

function mcpRemoteUrlHostIsPrivate(string $host): bool
{
    return PoffPublicHostPolicy::isPrivate($host);
}

function mcpRemoteAbsoluteUrl(string $baseUrl, string $value): string
{
    $trimmed = trim($value);
    if ($trimmed === '') {
        return '';
    }
    if (cmsIsExternalLinkTarget($trimmed) || cmsIsHashLinkTarget($trimmed)) {
        return $trimmed;
    }

    $parts = parse_url($baseUrl);
    $scheme = (string) ($parts['scheme'] ?? 'https');
    $host = (string) ($parts['host'] ?? '');
    $port = isset($parts['port']) ? ':' . (string) $parts['port'] : '';
    $basePath = (string) ($parts['path'] ?? '/');
    $baseDir = preg_replace('~/[^/]*$~', '/', $basePath);
    if (!is_string($baseDir) || $baseDir === '') {
        $baseDir = '/';
    }

    if (str_starts_with($trimmed, '?')) {
        return $scheme . '://' . $host . $port . $basePath . $trimmed;
    }
    if (str_starts_with($trimmed, '/')) {
        return $scheme . '://' . $host . $port . $trimmed;
    }

    return $scheme . '://' . $host . $port . $baseDir . ltrim($trimmed, '/');
}

function mcpRemoteHttpGet(
    string $url,
    array $headers = [],
    int $maxResponseBytes = 8388608,
    bool $allowPrivate = false
): array
{
    $override = $GLOBALS['__poff_mcp_remote_http_get'] ?? null;
    if (is_callable($override)) {
        return $override($url, $headers, $maxResponseBytes, $allowPrivate);
    }

    require_once __DIR__ . '/../../includes/Converter.php';
    $response = Converter::httpRequestPinned(
        'GET',
        $url,
        null,
        $headers,
        MCP_REMOTE_HTTP_TIMEOUT_SECONDS,
        max(1, $maxResponseBytes),
        $allowPrivate
    );

    return [
        'status' => (int) ($response['status'] ?? 0),
        'headers' => [],
        'body' => (string) ($response['body'] ?? ''),
        'error' => (string) ($response['error'] ?? ''),
    ];
}

function mcpRemoteContentBaseUrl(array $opts): string
{
    $explicit = trim((string) ($opts['baseUrl'] ?? ''));
    if ($explicit !== '') {
        return rtrim($explicit, '/');
    }

    return mcpRequestExportBaseUrl();
}

function mcpRemoteExportPathIsPublic(string $path): bool
{
    if ($path === '') {
        return true;
    }
    foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
        $segment = trim($segment);
        if ($segment === '' || $segment === '.' || $segment === '..' || str_starts_with($segment, '.')) {
            return false;
        }
        if (in_array(strtolower($segment), ['edit.not-allow', 'poff.config.json', 'poff.config.toon'], true)) {
            return false;
        }
    }

    return true;
}

function mcpRemoteWorkIdentityForExport(array $item, string $nodeRootDir, bool $nodeMutationLockHeld = false): array
{
    if (!empty($item['isVirtual'])) {
        $remoteNodeId = PoffNodeIdentity::normalizeId($item['remoteNodeId'] ?? null);
        $remoteWorkId = PoffConfig::normalizeWorkId($item['remoteWorkId'] ?? null);
        return $remoteNodeId !== '' && $remoteWorkId !== ''
            ? ['reference' => ['nodeId' => $remoteNodeId, 'workId' => $remoteWorkId]]
            : [];
    }

    $relativePath = trim((string) ($item['relativePath'] ?? $item['path'] ?? ''), "/\\");
    $absolutePath = mcpResolvePathInsideRoot($nodeRootDir, $relativePath);
    if ($absolutePath === null) {
        return [];
    }
    $expectedStat = @lstat($absolutePath);
    if (!is_array($expectedStat)) {
        return [];
    }

    if (is_dir($absolutePath)) {
        $workId = PoffConfig::storedWorkId(
            $absolutePath,
            null,
            PoffConfig::MAX_FOLDER_CONFIG_BYTES
        );
        if ($workId === '') {
            try {
                $ensureFolderWorkId = static function () use (
                    $nodeRootDir,
                    $relativePath,
                    $absolutePath,
                    $expectedStat
                ): string {
                    $currentPath = mcpResolvePathInsideRoot($nodeRootDir, $relativePath);
                    $currentStat = is_string($currentPath) ? @lstat($currentPath) : false;
                    if ($currentPath !== $absolutePath || !is_array($currentStat)
                        || (int) ($currentStat['dev'] ?? -1) !== (int) ($expectedStat['dev'] ?? -2)
                        || (int) ($currentStat['ino'] ?? -1) !== (int) ($expectedStat['ino'] ?? -2)) {
                        return '';
                    }
                    return PoffConfig::ensureStoredWorkId($currentPath, PoffConfig::MAX_FOLDER_CONFIG_BYTES);
                };
                $workId = $nodeMutationLockHeld
                    ? $ensureFolderWorkId()
                    : PoffConfig::withNodeMutationLock($nodeRootDir, $ensureFolderWorkId);
            } catch (RuntimeException) {
                return [];
            }
        }
    } elseif (is_file($absolutePath)) {
        $workId = PoffConfig::storedWorkId(
            dirname($absolutePath),
            basename($absolutePath),
            PoffConfig::MAX_FOLDER_CONFIG_BYTES
        );
        if ($workId === '') {
            try {
                $ensureFileWorkId = static function () use (
                    $nodeRootDir,
                    $relativePath,
                    $absolutePath,
                    $expectedStat
                ): string {
                    $currentPath = mcpResolvePathInsideRoot($nodeRootDir, $relativePath);
                    $currentStat = is_string($currentPath) ? @lstat($currentPath) : false;
                    if ($currentPath !== $absolutePath || !is_array($currentStat)
                        || (int) ($currentStat['dev'] ?? -1) !== (int) ($expectedStat['dev'] ?? -2)
                        || (int) ($currentStat['ino'] ?? -1) !== (int) ($expectedStat['ino'] ?? -2)) {
                        return '';
                    }
                    $config = PoffConfig::ensureFileConfig(dirname($currentPath), basename($currentPath));
                    return trim((string) ($config['id'] ?? ''));
                };
                $workId = $nodeMutationLockHeld
                    ? $ensureFileWorkId()
                    : PoffConfig::withNodeMutationLock($nodeRootDir, $ensureFileWorkId);
            } catch (RuntimeException) {
                return [];
            }
        }
    } else {
        return [];
    }

    return $workId !== '' ? ['workId' => $workId] : [];
}

function mcpRemoteNormalizeExportItem(array $item, string $baseUrl, string $nodeRootDir, bool $nodeMutationLockHeld = false): array
{
    $result = [];
    $routePath = trim((string) ($item['routePath'] ?? ($item['relativePath'] ?? ($item['path'] ?? ''))));
    $routeSlug = trim((string) ($item['routeSlug'] ?? ''));
    if ($routeSlug === '') {
        $routeBase = $routePath !== '' ? basename(str_replace('\\', '/', $routePath)) : trim((string) ($item['name'] ?? ''));
        $routeSlug = class_exists('PoffConfig') ? PoffConfig::slugify($routeBase) : (preg_replace('/[^a-z0-9]+/i', '-', strtolower($routeBase)) ?: '');
        $routeSlug = trim($routeSlug, '-');
    }
    foreach ([
        'name',
        'title',
        'type',
        'kind',
        'path',
        'relativePath',
        'basename',
        'depth',
        'description',
        'slug',
        'visible',
        'isFolder',
        'isFile',
        'isVirtual',
        'childCount',
        'mimeType',
        'extension',
        'size',
        'renderedHtml',
    ] as $key) {
        if (array_key_exists($key, $item)) {
            $result[$key] = $item[$key];
        }
    }
    if ($routePath !== '') {
        $result['routePath'] = $routePath;
    }
    if ($routeSlug !== '') {
        $result['routeSlug'] = $routeSlug;
    }
    $result = array_merge($result, mcpRemoteWorkIdentityForExport($item, $nodeRootDir, $nodeMutationLockHeld));

    $pageLink = trim((string) ($item['pageLink'] ?? $item['viewerHref'] ?? ''));
    $srcUrl = trim((string) ($item['srcUrl'] ?? $item['assetUrl'] ?? $item['rawHref'] ?? ''));
    $linkUrl = trim((string) ($item['linkUrl'] ?? ''));

    $result['pageLink'] = $pageLink !== '' ? mcpRemoteAbsoluteUrl($baseUrl, $pageLink) : '';
    $result['srcUrl'] = $srcUrl !== '' ? mcpRemoteAbsoluteUrl($baseUrl, $srcUrl) : '';
    if ($linkUrl !== '') {
        $result['linkUrl'] = mcpRemoteAbsoluteUrl($baseUrl, $linkUrl);
    }

    if (!empty($item['children']) && is_array($item['children'])) {
        $result['children'] = array_map(
            static fn(array $child): array => mcpRemoteNormalizeExportItem($child, $baseUrl, $nodeRootDir, $nodeMutationLockHeld),
            array_values(array_filter($item['children'], 'is_array'))
        );
    }

    return $result;
}

function mcpRemoteStableNodeId(mixed $value): string
{
    return PoffNodeIdentity::normalizeId($value);
}

function mcpRemoteExportSourceId(string $url, array $payload): string
{
    return PoffRemoteFeedImport::sourceId($url, $payload);
}

function mcpRemoteUniqueImportedName(string $preferred, string $sourceId, array &$usedNames): string
{
    return PoffConfig::uniqueImportedName($preferred, $sourceId, $usedNames);
}

function mcpRemoteImportTreeEntries(array $payload, string $sourceUrl, string $sourceId, array $existingTree): array
{
    return PoffRemoteFeedImport::normalizeTreeEntries($payload, $sourceUrl, $sourceId, $existingTree);
}

function mcpRemoteNodeRootUrl(string $exportUrl): string
{
    if (strlen($exportUrl) > 4096) {
        return '';
    }
    $parts = parse_url(trim($exportUrl));
    if (!is_array($parts)
        || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || trim((string) ($parts['host'] ?? '')) === '') {
        return '';
    }

    $root = strtolower((string) $parts['scheme']) . '://' . (string) $parts['host'];
    if (isset($parts['port'])) {
        $root .= ':' . (int) $parts['port'];
    }
    $path = (string) ($parts['path'] ?? '/');
    if ($path === '') {
        $path = '/';
    }
    return $root . $path;
}

function mcpRemoteSingleMountPayload(array $payload, string $mountPath): array
{
    $normalizePath = static function (mixed $value): ?string {
        $path = str_replace('\\', '/', trim(is_string($value) ? $value : '', "/\\"));
        if (!mcpRemoteExportPathIsPublic($path)) {
            return null;
        }
        return $path;
    };

    $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
    $nodeId = PoffNodeIdentity::normalizeId($source['nodeId'] ?? null);
    if ($nodeId === '') {
        return ['error' => 'This export has no stable Node identity; it cannot be mounted as a Work.'];
    }

    $selectedPath = $normalizePath($mountPath);
    $sourcePath = $normalizePath($source['path'] ?? '');
    if ($selectedPath === null || $sourcePath === null) {
        return ['error' => 'Invalid Work path for mount.'];
    }

    $selected = null;
    if ($selectedPath === $sourcePath) {
        foreach (is_array($payload['items'] ?? null) ? $payload['items'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $itemPath = $normalizePath($item['relativePath'] ?? ($item['path'] ?? null));
            if ($itemPath !== null && $itemPath === $selectedPath) {
                return ['error' => 'The selected Work path is ambiguous in this export.'];
            }
        }
        $root = is_array($payload['root'] ?? null) ? $payload['root'] : [];
        $rootWorkId = trim((string) ($root['workId'] ?? ''));
        $selected = [
            'name' => (string) ($root['name'] ?? $root['title'] ?? 'Remote folder'),
            'title' => (string) ($root['title'] ?? $root['name'] ?? 'Remote folder'),
            'type' => 'folder',
            'kind' => 'folder',
            'path' => $sourcePath,
            'relativePath' => $sourcePath,
            'pageLink' => (string) ($root['pageLink'] ?? ''),
            'workId' => $rootWorkId,
            'reference' => ['nodeId' => $nodeId, 'workId' => $rootWorkId],
        ];
    } else {
        foreach (is_array($payload['items'] ?? null) ? $payload['items'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $itemPath = $normalizePath($item['relativePath'] ?? ($item['path'] ?? null));
            if ($itemPath !== null && $itemPath === $selectedPath) {
                if ($selected !== null) {
                    return ['error' => 'The selected Work path is ambiguous in this export.'];
                }
                $selected = $item;
            }
        }
    }

    if (!is_array($selected)) {
        return ['error' => 'The selected Work is not a direct entry in this export.'];
    }

    $reference = is_array($selected['reference'] ?? null) ? $selected['reference'] : [];
    $workId = PoffConfig::normalizeWorkId($reference['workId'] ?? ($selected['workId'] ?? null));
    $targetNodeId = PoffNodeIdentity::normalizeId($reference['nodeId'] ?? $nodeId);
    if ($targetNodeId === '' || $workId === '') {
        return ['error' => 'The selected Work has no stable Node and Work identity.'];
    }

    $pageLink = trim((string) ($selected['pageLink'] ?? ''));
    $linkParts = parse_url($pageLink);
    if (!is_array($linkParts)
        || !in_array(strtolower((string) ($linkParts['scheme'] ?? '')), ['http', 'https'], true)
        || trim((string) ($linkParts['host'] ?? '')) === ''
        || isset($linkParts['user']) || isset($linkParts['pass'])) {
        return ['error' => 'The selected Work has no safe HTTP(S) viewer link.'];
    }

    $selected['reference'] = ['nodeId' => $targetNodeId, 'workId' => $workId];
    $selected['workId'] = $workId;
    unset($selected['children']);
    $payload['items'] = [$selected];
    return [
        'payload' => $payload,
        'nodeId' => $targetNodeId,
        'workId' => $workId,
        'sourcePath' => $sourcePath,
    ];
}

function mcpRemotePublicHttpUrl(string $url, ?string $requiredHost = null): ?array
{
    $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? ''));
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || $host === '' || mcpRemoteUrlHostIsPrivate($host)) {
        return null;
    }
    if ($requiredHost !== null && strtolower($requiredHost) !== $host) {
        return null;
    }

    return [
        'scheme' => $scheme,
        'host' => $host,
    ];
}

function mcpRemoteFlattenCopyItems(array $items): array
{
    return PoffRemoteFeedImport::flattenCopyItems($items);
}

function mcpRemoteSafeCopyName(array $item, int $index): string
{
    return PoffRemoteFeedImport::safeCopyName($item, $index);
}

function mcpRemoteUniqueCopyName(string $name, array &$usedNames): string
{
    return PoffRemoteFeedImport::uniqueCopyName($name, $usedNames);
}

function mcpRemoteWriteCompleteFile(string $path, string $contents): bool
{
    $writer = $GLOBALS['__poff_mcp_remote_copy_writer'] ?? null;
    $written = is_callable($writer)
        ? $writer($path, $contents)
        : @file_put_contents($path, $contents);

    return is_int($written) && $written === strlen($contents);
}

function mcpRemoteRemoveTemporaryDirectory(string $directory): void
{
    if (is_link($directory)
        || !is_dir($directory)
        || preg_match('/^\.poff-import-[a-f0-9]{12}$/D', basename($directory)) !== 1) {
        return;
    }
    $paths = [];
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if (count($paths) >= MCP_REMOTE_IMPORT_STAGE_MAX_ENTRIES
                || $iterator->getDepth() > MCP_REMOTE_IMPORT_STAGE_MAX_DEPTH
                || $entry->isLink()
                || (!$entry->isFile() && !$entry->isDir())) {
                return;
            }
            $paths[] = ['path' => $entry->getPathname(), 'directory' => $entry->isDir()];
        }
    } catch (Throwable) {
        return;
    }

    foreach ($paths as $entry) {
        if ($entry['directory']) {
            if (!@rmdir($entry['path'])) {
                return;
            }
        } elseif (!@unlink($entry['path'])) {
            return;
        }
    }
    @rmdir($directory);
}

function mcpRemoteImportLeasePath(string $stageDirectory): string
{
    return $stageDirectory . '.lease';
}

function mcpRemoteOpenImportLease(string $stageDirectory)
{
    $stageStat = @lstat($stageDirectory);
    if (!is_array($stageStat) || (($stageStat['mode'] ?? 0) & 0170000) !== 0040000) {
        return false;
    }
    $leasePath = mcpRemoteImportLeasePath($stageDirectory);
    $lease = @fopen($leasePath, 'x+b');
    if (!is_resource($lease) || !@flock($lease, LOCK_EX | LOCK_NB) || !@chmod($leasePath, 0600)) {
        if (is_resource($lease)) {
            @flock($lease, LOCK_UN);
            fclose($lease);
            if (!is_link($leasePath)) {
                @unlink($leasePath);
            }
        }
        return false;
    }
    $record = json_encode([
        'schemaVersion' => 1,
        'stageDevice' => (int) ($stageStat['dev'] ?? -1),
        'stageInode' => (int) ($stageStat['ino'] ?? -1),
    ], JSON_UNESCAPED_SLASHES);
    if (!is_string($record)
        || (int) ($stageStat['dev'] ?? -1) < 0
        || (int) ($stageStat['ino'] ?? -1) < 0
        || fwrite($lease, $record) !== strlen($record)
        || !fflush($lease)) {
        @flock($lease, LOCK_UN);
        fclose($lease);
        @unlink($leasePath);
        return false;
    }
    return $lease;
}

function mcpRemoteReleaseImportLease(string $stageDirectory, mixed $lease): void
{
    $leasePath = mcpRemoteImportLeasePath($stageDirectory);
    if (!is_link($leasePath) && is_file($leasePath)) {
        @unlink($leasePath);
    }
    if (is_resource($lease)) {
        @flock($lease, LOCK_UN);
        fclose($lease);
    }
}

/** Caller holds the Node mutation lock; active downloads hold a separate lease while outside it. */
function mcpRemoteRecoverTemporaryImports(string $directory): bool
{
    if (is_link($directory) || !is_dir($directory)) {
        return false;
    }
    $handle = @opendir($directory);
    if (!is_resource($handle)) {
        return false;
    }
    $seen = 0;
    try {
        while (($name = readdir($handle)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $seen++;
            if ($seen > MCP_REMOTE_IMPORT_RECOVERY_SCAN_LIMIT) {
                return false;
            }
            if (preg_match('/^(\.poff-import-[a-f0-9]{12})(?:\.lease)?$/D', $name, $match) !== 1) {
                continue;
            }

            $stageDirectory = $directory . DIRECTORY_SEPARATOR . $match[1];
            $leasePath = mcpRemoteImportLeasePath($stageDirectory);
            $stageExists = file_exists($stageDirectory) || is_link($stageDirectory);
            $leaseExists = file_exists($leasePath) || is_link($leasePath);
            if (is_link($stageDirectory) || is_link($leasePath)) {
                return false;
            }
            if (!$stageExists && !$leaseExists) {
                continue;
            }

            if (!$leaseExists) {
                $stageStat = $stageExists ? @lstat($stageDirectory) : false;
                if (!is_array($stageStat)
                    || (($stageStat['mode'] ?? 0) & 0170000) !== 0040000
                    || !mcpRemoteImportDirectoryIsEmpty($stageDirectory)
                    || !@rmdir($stageDirectory)) {
                    return false;
                }
                continue;
            }

            $leaseStream = @fopen($leasePath, 'rb');
            if (!is_resource($leaseStream)) {
                return false;
            }
            $leaseStat = fstat($leaseStream);
            if (!is_array($leaseStat) || (($leaseStat['mode'] ?? 0) & 0170000) !== 0100000) {
                fclose($leaseStream);
                return false;
            }
            if (!@flock($leaseStream, LOCK_EX | LOCK_NB)) {
                fclose($leaseStream);
                continue;
            }

            rewind($leaseStream);
            $leaseContents = stream_get_contents($leaseStream, 513);
            $leaseRecord = is_string($leaseContents) ? json_decode($leaseContents, true) : null;
            if (!is_array($leaseRecord)
                || ($leaseRecord['schemaVersion'] ?? null) !== 1
                || !is_int($leaseRecord['stageDevice'] ?? null)
                || !is_int($leaseRecord['stageInode'] ?? null)) {
                @flock($leaseStream, LOCK_UN);
                fclose($leaseStream);
                return false;
            }

            if ($stageExists) {
                $stageStat = @lstat($stageDirectory);
                if (!is_array($stageStat)
                    || (($stageStat['mode'] ?? 0) & 0170000) !== 0040000
                    || (int) ($stageStat['dev'] ?? -1) !== $leaseRecord['stageDevice']
                    || (int) ($stageStat['ino'] ?? -1) !== $leaseRecord['stageInode']) {
                    @flock($leaseStream, LOCK_UN);
                    fclose($leaseStream);
                    return false;
                }
                mcpRemoteRemoveTemporaryDirectory($stageDirectory);
                if (file_exists($stageDirectory) || is_link($stageDirectory)) {
                    @flock($leaseStream, LOCK_UN);
                    fclose($leaseStream);
                    return false;
                }
            }
            if (!is_link($leasePath) && is_file($leasePath)) {
                @unlink($leasePath);
            }
            @flock($leaseStream, LOCK_UN);
            fclose($leaseStream);
            if (file_exists($leasePath) || is_link($leasePath)) {
                return false;
            }
        }
    } finally {
        closedir($handle);
    }
    return true;
}

function mcpRemoteImportDirectoryIsEmpty(string $directory): bool
{
    try {
        $entries = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);
        return !$entries->valid();
    } catch (Throwable) {
        return false;
    }
}

function mcpRemoteCopyImportDirectory(string $source, string $destination): bool
{
    try {
        foreach (new FilesystemIterator($source, FilesystemIterator::SKIP_DOTS) as $entry) {
            $sourcePath = $entry->getPathname();
            $destinationPath = $destination . DIRECTORY_SEPARATOR . $entry->getFilename();
            if ($entry->isLink()) {
                return false;
            }
            if ($entry->isDir()) {
                if (!@mkdir($destinationPath, 0755)) {
                    return false;
                }
                if (!mcpRemoteCopyImportDirectory($sourcePath, $destinationPath)) {
                    return false;
                }
                continue;
            }
            if (!$entry->isFile()) {
                return false;
            }
            $sourceBytes = @filesize($sourcePath);
            if (!is_int($sourceBytes) || $sourceBytes < 0 || !@copy($sourcePath, $destinationPath)) {
                return false;
            }
            clearstatcache(true, $sourcePath);
            clearstatcache(true, $destinationPath);
            $sourceBytesAfter = @filesize($sourcePath);
            $destinationBytes = @filesize($destinationPath);
            if (!is_int($sourceBytesAfter)
                || !is_int($destinationBytes)
                || $sourceBytesAfter !== $sourceBytes
                || $destinationBytes !== $sourceBytes) {
                @unlink($destinationPath);
                return false;
            }
        }
    } catch (Throwable) {
        return false;
    }

    return true;
}

function mcpRemotePlayerLayoutFiles(): array
{
    return [
        'template.hbs' => '<main class="remote-player-layout">{{#if isFolder}}{{> works}}{{else}}{{> work}}{{/if}}</main>',
        'works.hbs' => <<<'HBS'
<section class="remote-player" data-remote-playlist>
    <header><p>LOCAL COPY · PLAYLIST</p><h1>{{title}}</h1><span>{{videoCount}} films</span><button class="remote-player__loop is-on" type="button" data-remote-loop aria-pressed="true" aria-label="Turn playlist loop off"><span aria-hidden="true">↻</span><span data-remote-loop-label>Loop on</span></button></header>
    <div class="remote-player__grid">
        <div class="remote-player__stage">
            <video data-remote-video controls autoplay muted playsinline preload="metadata">
                {{#each allVideos}}{{#if @first}}<source src="{{srcUrl}}">{{/if}}{{/each}}
            </video>
            <strong data-remote-title>{{#each allVideos}}{{#if @first}}{{title}}{{/if}}{{/each}}</strong>
        </div>
        <ol>{{#each allVideos}}<li><button type="button"{{#if @first}} class="is-active" aria-current="true"{{/if}} data-remote-src="{{srcUrl}}" data-remote-title-value="{{title}}" title="Play {{title}}">{{title}}</button></li>{{/each}}</ol>
    </div>
</section>
HBS,
        'work.hbs' => '<video class="remote-player__single" src="{{srcUrl}}" controls autoplay muted playsinline></video>',
        'style.css' => <<<'CSS'
.remote-player-layout{min-height:100%;padding:clamp(1.5rem,5vw,5rem);color:#f5f2ec;background:radial-gradient(circle at 15% 0,rgba(230,91,62,.22),transparent 32rem),#0b0d0e;font-family:Inter,system-ui,sans-serif}.remote-player{max-width:90rem;margin:auto}.remote-player header{display:flex;align-items:end;gap:1rem;margin-bottom:2rem}.remote-player header p{color:#e7775e;font-size:.72rem;font-weight:800;letter-spacing:.16em}.remote-player h1{margin:0 auto 0 0;font:400 clamp(3rem,8vw,7rem)/.9 Georgia,serif}.remote-player__loop{display:inline-flex;align-items:center;gap:.5rem;padding:.65rem .85rem;border:1px solid #343839;border-radius:999px;color:#c8cccb;background:#15191a;cursor:pointer;transition:all .16s ease}.remote-player__loop:hover,.remote-player__loop:focus-visible{border-color:#71c69a;outline:0;color:#fff;background:rgba(113,198,154,.12);box-shadow:0 0 0 4px rgba(113,198,154,.1);transform:translateY(-1px)}.remote-player__loop:not(.is-on) span:first-child{color:#69706f}.remote-player__grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(16rem,23rem);gap:2rem}.remote-player__stage,.remote-player ol{overflow:hidden;border:1px solid #2a2d2e;border-radius:1.25rem;background:#111415}.remote-player video{display:block;width:100%;aspect-ratio:4/3;background:#000;object-fit:contain}.remote-player__stage strong{display:block;padding:1rem}.remote-player ol{margin:0;padding:.5rem;list-style:none}.remote-player ol button{width:100%;padding:1rem;border:0;border-radius:.75rem;color:#c8cccb;background:transparent;text-align:left;cursor:pointer;transition:all .15s ease}.remote-player ol button:hover,.remote-player ol button:focus-visible{outline:0;color:#fff;background:rgba(255,255,255,.085);box-shadow:inset 3px 0 0 #e7775e;transform:translateX(3px)}.remote-player ol button.is-active{color:#fff;background:#2a1d1a}.remote-player__single{display:block;width:min(100%,70rem);margin:auto}@media(max-width:800px){.remote-player__grid{grid-template-columns:1fr}.remote-player header{align-items:start;flex-direction:column}}
CSS,
        'script.js' => <<<'JS'
(() => {
    const root = document.querySelector('[data-remote-playlist]');
    if (!root || root.dataset.ready === 'true') return;
    const video = root.querySelector('[data-remote-video]');
    const title = root.querySelector('[data-remote-title]');
    const tracks = Array.from(root.querySelectorAll('[data-remote-src]'));
    const loopToggle = root.querySelector('[data-remote-loop]');
    const loopLabel = root.querySelector('[data-remote-loop-label]');
    if (!video || tracks.length === 0) return;
    let index = 0;
    let loopEnabled = true;
    root.dataset.ready = 'true';
    const play = (next) => {
        index = (next + tracks.length) % tracks.length;
        tracks.forEach((track, trackIndex) => {
            const active = trackIndex === index;
            track.classList.toggle('is-active', active);
            track.setAttribute('aria-current', active ? 'true' : 'false');
        });
        video.src = tracks[index].dataset.remoteSrc || '';
        title.textContent = tracks[index].dataset.remoteTitleValue || `Film ${index + 1}`;
        video.load();
        const attempt = video.play();
        if (attempt && typeof attempt.catch === 'function') attempt.catch(() => {});
    };
    const setLoop = (enabled) => {
        loopEnabled = enabled;
        loopToggle?.classList.toggle('is-on', enabled);
        loopToggle?.setAttribute('aria-pressed', enabled ? 'true' : 'false');
        loopToggle?.setAttribute('aria-label', enabled ? 'Turn playlist loop off' : 'Turn playlist loop on');
        if (loopLabel) loopLabel.textContent = enabled ? 'Loop on' : 'Loop off';
    };
    tracks.forEach((track, trackIndex) => track.addEventListener('click', () => play(trackIndex)));
    loopToggle?.addEventListener('click', () => setLoop(!loopEnabled));
    video.addEventListener('ended', () => {
        if (index < tracks.length - 1) play(index + 1);
        else if (loopEnabled) play(0);
    });
    setLoop(true);
    play(0);
})();
JS,
    ];
}

function mcpRemoteCopyExport(
    string $rootDir,
    string $targetDir,
    array $targetFolderSnapshot,
    array $payload,
    string $sourceUrl,
    string $destinationName,
    bool $createPlayer
): array {
    $resolvedRoot = realpath($rootDir);
    if (!is_string($resolvedRoot) || $resolvedRoot === '') {
        return mcpRemoteContentError('Invalid local Node root.');
    }

    $sourceHost = strtolower((string) (parse_url($sourceUrl, PHP_URL_HOST) ?? ''));
    $rawItems = isset($payload['items']) && is_array($payload['items']) ? $payload['items'] : [];
    $items = mcpRemoteFlattenCopyItems($rawItems);
    if ($items === []) {
        return mcpRemoteContentError('The remote work has no downloadable files.');
    }
    if (count($items) > MCP_REMOTE_COPY_MAX_FILES) {
        return mcpRemoteContentError('The remote work contains too many files to copy at once.');
    }

    $fallbackTitle = trim((string) ($payload['root']['title'] ?? $payload['root']['name'] ?? 'remote-work'));
    $folderBase = trim($destinationName) !== '' ? trim($destinationName) : $fallbackTitle;
    $folderBase = preg_replace('/[^a-z0-9._ -]+/i', '-', $folderBase) ?: 'remote-work';
    $folderBase = trim($folderBase, ". \t\n\r\0\x0B-");
    if ($folderBase === '') {
        $folderBase = 'remote-work';
    }
    $folderName = $folderBase;
    $suffix = 2;
    while (file_exists($targetDir . DIRECTORY_SEPARATOR . $folderName)
        || is_link($targetDir . DIRECTORY_SEPARATOR . $folderName)) {
        $folderName = $folderBase . '-' . $suffix;
        $suffix++;
    }

    $temporaryDir = '';
    $temporaryLease = null;
    try {
        $stageState = PoffConfig::withNodeMutationLock($resolvedRoot, static function () use ($resolvedRoot, $targetDir): ?array {
            $resolvedTargetDir = realpath($targetDir);
            $rootPrefix = rtrim($resolvedRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (!is_string($resolvedTargetDir)
                || ($resolvedTargetDir !== $resolvedRoot && !str_starts_with($resolvedTargetDir, $rootPrefix))
                || !mcpRemoteRecoverTemporaryImports($resolvedRoot)
                || ($resolvedTargetDir !== $resolvedRoot && !mcpRemoteRecoverTemporaryImports($resolvedTargetDir))) {
                return null;
            }

            $temporaryDirectory = $resolvedRoot . DIRECTORY_SEPARATOR . '.poff-import-' . bin2hex(random_bytes(6));
            if (!@mkdir($temporaryDirectory, 0700, false)) {
                return null;
            }
            $lease = mcpRemoteOpenImportLease($temporaryDirectory);
            if (!is_resource($lease)) {
                @rmdir($temporaryDirectory);
                return null;
            }
            return ['directory' => $temporaryDirectory, 'lease' => $lease];
        });
    } catch (Throwable) {
        $stageState = null;
    }
    if (!is_array($stageState) || !is_string($stageState['directory'] ?? null) || !is_resource($stageState['lease'] ?? null)) {
        return mcpRemoteContentError('Failed to prepare a recoverable temporary import folder.');
    }
    $temporaryDir = $stageState['directory'];
    $temporaryLease = $stageState['lease'];
    $stageHook = $GLOBALS['__poff_remote_import_stage_hook'] ?? null;
    if (is_callable($stageHook)) {
        $stageHook('stage-ready', $temporaryDir);
    }

    $tree = [];
    $usedNames = [];
    $totalBytes = 0;
    try {
        foreach ($items as $index => $item) {
            $srcUrl = trim((string) ($item['srcUrl'] ?? ''));
            if (mcpRemotePublicHttpUrl($srcUrl, $sourceHost) === null) {
                throw new RuntimeException('A remote asset URL is not allowed.');
            }
            $name = mcpRemoteSafeCopyName($item, $index);
            if (PoffRemoteFeedImport::isUnsafePublicServerFilename($name)) {
                throw new RuntimeException('Remote Work contains a server-executable, active-content, or server-configuration file.');
            }
            $response = mcpRemoteHttpGet(
                $srcUrl,
                ['Accept: application/octet-stream,*/*;q=0.8'],
                MCP_REMOTE_COPY_MAX_FILE_BYTES
            );
            $status = (int) ($response['status'] ?? 0);
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException('A remote asset request failed.');
            }
            $body = (string) ($response['body'] ?? '');
            $size = strlen($body);
            if ($size <= 0 || $size > MCP_REMOTE_COPY_MAX_FILE_BYTES) {
                throw new RuntimeException('A remote asset is empty or exceeds the per-file limit.');
            }
            $totalBytes += $size;
            if ($totalBytes > MCP_REMOTE_COPY_MAX_TOTAL_BYTES) {
                throw new RuntimeException('The remote work exceeds the total copy limit.');
            }

            $name = mcpRemoteUniqueCopyName($name, $usedNames);
            if (!mcpRemoteWriteCompleteFile($temporaryDir . DIRECTORY_SEPARATOR . $name, $body)) {
                throw new RuntimeException('Failed to store a copied remote asset.');
            }
            if (is_callable($stageHook)) {
                $stageHook('asset-written', $temporaryDir);
            }
            $tree[] = [
                'name' => $name,
                'slug' => PoffConfig::slugify($name),
                'type' => 'file',
                'path' => $name,
                'modifiedAt' => date('c'),
                'visible' => true,
            ];
        }

        $hasVideos = count(array_filter($tree, static fn(array $item): bool => preg_match('/\.(?:mp4|webm|mov|m4v)$/i', (string) $item['name']) === 1)) > 0;
        $workLayout = [
            'mode' => 'poff-layout',
            'name' => 'poff-layout',
            'engine' => 'lightncandy',
            'section' => 'works',
        ];
        if ($createPlayer && $hasVideos) {
            $layoutDir = $temporaryDir . DIRECTORY_SEPARATOR . '.layout';
            if (!mkdir($layoutDir, 0755, true)) {
                throw new RuntimeException('Failed to create the player layout.');
            }
            foreach (mcpRemotePlayerLayoutFiles() as $name => $contents) {
                if (!mcpRemoteWriteCompleteFile($layoutDir . DIRECTORY_SEPARATOR . $name, $contents)) {
                    throw new RuntimeException('Failed to write the player layout.');
                }
            }
            $workLayout = [
                'mode' => 'custom-layout',
                'name' => 'custom-layout',
                'engine' => 'lightncandy',
                'section' => 'works',
                'preset' => 'custom',
            ];
        }

        $config = [
            '$schema' => 'https://dominikeggermann.com/poff-config.schema.json',
            'folderName' => $folderName,
            'slug' => PoffConfig::slugify($folderName),
            'title' => $fallbackTitle !== '' ? $fallbackTitle : $folderName,
            'description' => 'Local copy from ' . $sourceHost,
            'type' => 'folder',
            'id' => PoffConfig::newWorkId(),
            'tree' => $tree,
            'treeHash' => hash('sha256', json_encode($tree)),
            'updatedAt' => date('c'),
            'work' => [
                'type' => 'folder',
                'layout' => $workLayout,
                'categories' => $createPlayer && $hasVideos
                    ? ['folder', 'collection', 'video', 'playlist']
                    : ['folder', 'collection'],
                'template' => 'folder',
            ],
            'copiedFrom' => [
                'url' => $sourceUrl,
                'host' => $sourceHost,
                'copiedAt' => date('c'),
            ],
        ];
        $writeError = mcpWriteJsonFile($temporaryDir . DIRECTORY_SEPARATOR . 'poff.config.json', $config);
        if ($writeError !== null) {
            throw new RuntimeException($writeError);
        }

        $finalize = mcpRemoteUpdateTargetFolderUnderLock(
            $resolvedRoot,
            $targetDir,
            $targetFolderSnapshot,
            static function (string $lockedTargetDir) use (&$folderName, $folderBase, $temporaryDir, &$temporaryLease, &$config, $stageHook): array {
                $suffix = 2;
                while (file_exists($lockedTargetDir . DIRECTORY_SEPARATOR . $folderName)
                    || is_link($lockedTargetDir . DIRECTORY_SEPARATOR . $folderName)) {
                    $folderName = $folderBase . '-' . $suffix;
                    $suffix++;
                }

                $config['folderName'] = $folderName;
                $config['slug'] = PoffConfig::slugify($folderName);
                $configError = mcpWriteJsonFile($temporaryDir . DIRECTORY_SEPARATOR . 'poff.config.json', $config);
                if ($configError !== null) {
                    return ['error' => 'Failed to update the copied Work destination metadata.'];
                }

                $finalPath = $lockedTargetDir . DIRECTORY_SEPARATOR . $folderName;
                if (@rename($temporaryDir, $finalPath)) {
                    @chmod($finalPath, 0755);
                    if (is_callable($stageHook)) {
                        $stageHook('published', $temporaryDir);
                    }
                    mcpRemoteReleaseImportLease($temporaryDir, $temporaryLease);
                    $temporaryLease = null;
                    return ['path' => $finalPath, 'temporaryMoved' => true];
                }

                $localStage = $lockedTargetDir . DIRECTORY_SEPARATOR . '.poff-import-' . bin2hex(random_bytes(6));
                if (!@mkdir($localStage, 0700)) {
                    return ['error' => 'Failed to finish the local copy.'];
                }
                $localLease = mcpRemoteOpenImportLease($localStage);
                if (!is_resource($localLease)) {
                    @rmdir($localStage);
                    return ['error' => 'Failed to finish the local copy.'];
                }
                if (!mcpRemoteCopyImportDirectory($temporaryDir, $localStage)
                    || !@rename($localStage, $finalPath)) {
                    mcpRemoteRemoveTemporaryDirectory($localStage);
                    mcpRemoteReleaseImportLease($localStage, $localLease);
                    mcpRemoteReleaseImportLease($temporaryDir, $temporaryLease);
                    $temporaryLease = null;
                    return ['error' => 'Failed to finish the local copy.'];
                }
                @chmod($finalPath, 0755);
                mcpRemoteReleaseImportLease($localStage, $localLease);
                mcpRemoteRemoveTemporaryDirectory($temporaryDir);
                mcpRemoteReleaseImportLease($temporaryDir, $temporaryLease);
                $temporaryLease = null;
                return ['path' => $finalPath, 'temporaryMoved' => false];
            }
        );
        if (is_string($finalize['error'] ?? null)) {
            throw new RuntimeException((string) $finalize['error']);
        }
        $finalDir = (string) ($finalize['path'] ?? '');
        if ($finalDir === '') {
            throw new RuntimeException('Failed to finish the local copy.');
        }
        $temporaryDir = '';
        $resolvedRootDir = realpath($rootDir) ?: $rootDir;
        $resolvedFinalDir = realpath($finalDir) ?: $finalDir;
        $relativePath = PoffConfig::relativePathFromBase($resolvedFinalDir, $resolvedRootDir);
        $playerCreated = $createPlayer && $hasVideos;
        $firstFileName = trim((string) ($tree[0]['name'] ?? ''));
        $openPath = $playerCreated || $firstFileName === ''
            ? $relativePath
            : trim($relativePath . '/' . $firstFileName, '/');

        return [
            'allowed' => true,
            'saved' => true,
            'mode' => 'copy',
            'copiedCount' => count($tree),
            'copiedBytes' => $totalBytes,
            'destinationName' => $folderName,
            'destinationPath' => $relativePath,
            'openPath' => $openPath,
            'playerCreated' => $playerCreated,
        ];
    } catch (Throwable $error) {
        if ($temporaryDir !== '') {
            mcpRemoteRemoveTemporaryDirectory($temporaryDir);
            mcpRemoteReleaseImportLease($temporaryDir, $temporaryLease);
            $temporaryLease = null;
        }
        return mcpRemoteContentError($error->getMessage());
    }
}

function handleExportContent(array $opts): array
{
    $rootDir = $opts['rootDir'];
    $path = trim((string) ($opts['path'] ?? ''), "/\\");
    $requestedNodeId = PoffNodeIdentity::normalizeId($opts['nodeId'] ?? null);
    $requestedWorkId = trim((string) ($opts['workId'] ?? ''));
    $hasValidRequestedWorkId = PoffConfig::normalizeWorkId($requestedWorkId) !== '';
    if ($requestedNodeId !== '' || $requestedWorkId !== '') {
        if ($requestedNodeId === '' || $requestedWorkId === '' || $path !== ''
            || !$hasValidRequestedWorkId) {
            return array_merge(['route' => 'export-content'], mcpRemoteContentError('Invalid Folder Work identity.'));
        }
        try {
            $localNodeId = PoffNodeIdentity::read($rootDir);
        } catch (Throwable) {
            return array_merge(['route' => 'export-content'], mcpRemoteContentError('Node identity is invalid.'));
        }
        if ($localNodeId === null || !hash_equals($localNodeId, $requestedNodeId)) {
            return array_merge(['route' => 'export-content'], mcpRemoteContentError('Node or Folder Work not found.'));
        }
        try {
            $matches = PoffConfig::findWorkLocationsById($rootDir, $requestedWorkId, false);
        } catch (LengthException) {
            return array_merge(['route' => 'export-content'], mcpRemoteContentError('Folder Work resolver exceeds safe limits.'));
        }
        if ($matches === []) {
            return array_merge(['route' => 'export-content'], mcpRemoteContentError('Node or Folder Work not found.'));
        }
        if (count($matches) !== 1) {
            return array_merge(['route' => 'export-content'], mcpRemoteContentError('Folder Work identity is ambiguous.'));
        }
        if (($matches[0]['type'] ?? '') !== 'folder') {
            return array_merge(['route' => 'export-content'], mcpRemoteContentError('Referenced Work is not a Folder.'));
        }
        $path = trim((string) ($matches[0]['path'] ?? ''), "/\\");
    }
    if (!mcpRemoteExportPathIsPublic($path)) {
        return array_merge(['route' => 'export-content'], mcpRemoteContentError('Invalid public folder path.'));
    }
    if (!class_exists('PoffConfig')) {
        return array_merge(['route' => 'export-content'], mcpRemoteContentError('PoffConfig unavailable.'));
    }

    $targetDir = mcpResolveDirectoryInsideRoot($rootDir, $path);
    if ($targetDir === null) {
        return array_merge(['route' => 'export-content'], mcpRemoteContentError('Invalid folder path.'));
    }
    $targetStat = @lstat($targetDir);
    if (!is_array($targetStat)) {
        return array_merge(['route' => 'export-content'], mcpRemoteContentError('Invalid folder path.'));
    }

    try {
        PoffConfig::withNodeMutationLock($rootDir, static fn(): bool => true);
    } catch (RuntimeException) {
        return array_merge(
            ['route' => 'export-content'],
            mcpRemoteContentError('Node has an interrupted operation that needs recovery.', false)
        );
    }

    // Test hook models a managed move/rotation after request resolution, before the locked snapshot.
    $beforeIdentityCommit = $GLOBALS['__poff_remote_export_before_identity_commit'] ?? null;
    if (is_callable($beforeIdentityCommit)) {
        $beforeIdentityCommit($rootDir, $path, $targetDir);
    }

    $baseUrl = mcpRemoteContentBaseUrl($opts);
    try {
        $snapshot = PoffConfig::withNodeMutationLock($rootDir, static function () use (
            $rootDir,
            $path,
            $targetDir,
            $targetStat,
            $requestedWorkId,
            $requestedNodeId,
            $baseUrl,
            $opts
        ): array {
            $currentDir = mcpResolveDirectoryInsideRoot($rootDir, $path);
            $currentStat = is_string($currentDir) ? @lstat($currentDir) : false;
            if ($currentDir !== $targetDir || !is_array($currentStat)
                || (int) ($currentStat['dev'] ?? -1) !== (int) ($targetStat['dev'] ?? -2)
                || (int) ($currentStat['ino'] ?? -1) !== (int) ($targetStat['ino'] ?? -2)) {
                return ['error' => 'Folder Work moved or changed during export.', 'allowed' => false];
            }

            try {
                $currentNodeId = PoffNodeIdentity::read($rootDir);
            } catch (Throwable) {
                return ['error' => 'Node identity is invalid.', 'allowed' => false];
            }
            if (($requestedNodeId !== '' && (!is_string($currentNodeId) || $currentNodeId === ''
                || !hash_equals($requestedNodeId, $currentNodeId)))) {
                return ['error' => 'Folder Work moved or changed during export.', 'allowed' => false];
            }
            if ($requestedWorkId !== '') {
                try {
                    $currentMatches = PoffConfig::findWorkLocationsById($rootDir, $requestedWorkId, false);
                } catch (LengthException) {
                    return ['error' => 'Folder Work resolver exceeds safe limits.', 'allowed' => false];
                }
                if (count($currentMatches) !== 1
                    || trim((string) ($currentMatches[0]['path'] ?? ''), "/\\") !== $path
                    || ($currentMatches[0]['type'] ?? '') !== 'folder') {
                    return ['error' => 'Folder Work moved or changed during export.', 'allowed' => false];
                }
            }

            $rootConfigPath = PoffConfig::configPath($currentDir);
            $rootConfigBytes = is_file($rootConfigPath) ? @filesize($rootConfigPath) : 0;
            $initialConfigBytes = is_int($rootConfigBytes) ? $rootConfigBytes : 0;
            if ($initialConfigBytes > PoffConfig::MAX_FOLDER_TOTAL_CONFIG_BYTES) {
                return [
                    'error' => 'Folder is too large to export completely; no partial export was produced.',
                    'allowed' => false,
                ];
            }

            $config = PoffConfig::read($currentDir, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES);
            $folderName = (string) ($config['folderName'] ?? basename($currentDir));
            $title = (string) ($config['title'] ?? $folderName);
            $slug = trim((string) ($config['slug'] ?? ''));
            if ($slug === '') {
                $slug = PoffConfig::slugify($folderName);
            }

            $viewerData = buildFolderViewerData($path, $currentDir, $config, [
                'name' => $folderName,
                'title' => $title,
                'slug' => $slug,
            ], [
                'maxDepth' => PoffConfig::MAX_FOLDER_TREE_DEPTH,
                'maxItems' => PoffConfig::MAX_FOLDER_TREE_ITEMS,
                'maxEntriesPerFolder' => PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES,
                'maxConfigBytes' => PoffConfig::MAX_FOLDER_CONFIG_BYTES,
                'maxTotalConfigBytes' => PoffConfig::MAX_FOLDER_TOTAL_CONFIG_BYTES,
                'initialConfigBytes' => $initialConfigBytes,
                'failOnDepthLimit' => true,
            ]);
            $afterProjection = $GLOBALS['__poff_remote_export_after_projection'] ?? null;
            if (is_callable($afterProjection)) {
                $afterProjection($rootDir, $path, $currentDir);
            }

            if (!is_string($currentNodeId) || $currentNodeId === '') {
                try {
                    $currentNodeId = PoffNodeIdentity::ensure($rootDir);
                } catch (Throwable) {
                    return ['error' => 'Node identity is invalid.', 'allowed' => false];
                }
            }
            if ($currentNodeId === '') {
                return ['error' => 'Node identity is invalid.', 'allowed' => false];
            }
            $rootWorkId = PoffConfig::storedWorkId($currentDir, null, PoffConfig::MAX_FOLDER_CONFIG_BYTES);
            if ($rootWorkId === '') {
                $rootWorkId = PoffConfig::ensureStoredWorkId($currentDir, PoffConfig::MAX_FOLDER_CONFIG_BYTES);
            }
            if ($rootWorkId === '') {
                return ['error' => 'Could not safely persist Folder Work identity.', 'allowed' => false];
            }
            $config['id'] = $rootWorkId;
            $items = array_map(
                static fn(array $item): array => mcpRemoteNormalizeExportItem($item, $baseUrl, $rootDir, true),
                $viewerData['tree']
            );

            return [
                'route' => 'export-content',
                'allowed' => true,
                'exportedAt' => date('c'),
                'source' => [
                    'id' => trim((string) ($opts['sourceId'] ?? parse_url($baseUrl, PHP_URL_HOST) ?? basename($rootDir))),
                    'nodeId' => $currentNodeId,
                    'baseUrl' => $baseUrl,
                    'path' => $path,
                ],
                'root' => [
                    'workId' => $rootWorkId,
                    'name' => $folderName,
                    'title' => $title,
                    'slug' => $slug,
                    'path' => $path,
                    'pageLink' => mcpRemoteAbsoluteUrl($baseUrl, '?view=1&path=' . rawurlencode($path)),
                ],
                'items' => $items,
                'counts' => [
                    'items' => count($viewerData['tree']),
                    'allItems' => count($viewerData['allItems']),
                    'allFiles' => count($viewerData['allFiles']),
                    'allFolders' => count($viewerData['allFolders']),
                ],
            ];
        });
    } catch (LengthException) {
        return array_merge(
            ['route' => 'export-content'],
            mcpRemoteContentError('Folder is too large to export completely; no partial export was produced.', false)
        );
    } catch (RuntimeException) {
        return array_merge(
            ['route' => 'export-content'],
            mcpRemoteContentError('Node has an interrupted operation that needs recovery.', false)
        );
    }

    if (($snapshot['allowed'] ?? false) !== true) {
        return array_merge(
            ['route' => 'export-content'],
            mcpRemoteContentError((string) ($snapshot['error'] ?? 'Folder export failed.'), (bool) ($snapshot['allowed'] ?? false))
        );
    }

    return $snapshot;
}

function handleImportRemote(array $opts): array
{
    $rootDir = $opts['rootDir'];
    $path = trim((string) ($opts['path'] ?? ''), "/\\");
    $access = mcpEditorAccessState($rootDir, $path);
    if (!$access['allowed']) {
        return array_merge(['route' => 'import-remote'], $access);
    }

    $url = trim((string) ($opts['url'] ?? ''));
    $sourceId = trim((string) ($opts['sourceId'] ?? ''));
    $replace = (bool) ($opts['replace'] ?? false);
    $mode = strtolower(trim((string) ($opts['mode'] ?? 'follow')));
    $destinationName = trim((string) ($opts['destinationName'] ?? ''));
    $createPlayer = (bool) ($opts['createPlayer'] ?? false);

    if (!class_exists('PoffConfig')) {
        return array_merge([
            'route' => 'import-remote',
        ], mcpRemoteContentError('PoffConfig unavailable.'));
    }
    if ($url === '') {
        return array_merge([
            'route' => 'import-remote',
        ], mcpRemoteContentError('Missing remote export URL.'));
    }
    if (!in_array($mode, ['follow', 'copy', 'mount', 'mount-node'], true)) {
        return array_merge([
            'route' => 'import-remote',
        ], mcpRemoteContentError('Unsupported remote import mode.'));
    }

    $targetDir = mcpResolveDirectoryInsideRoot($rootDir, $path);
    if ($targetDir === null) {
        return array_merge([
            'route' => 'import-remote',
        ], mcpRemoteContentError('Invalid folder path.'));
    }
    $targetFolderSnapshot = mcpRemoteTargetFolderSnapshot($targetDir);
    if ($targetFolderSnapshot === null) {
        return array_merge([
            'route' => 'import-remote',
        ], mcpRemoteContentError('Could not verify the import destination folder.'));
    }

    $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? ''));
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return array_merge([
            'route' => 'import-remote',
        ], mcpRemoteContentError('Only http and https remote exports are allowed.'));
    }
    if ($host === '' || mcpRemoteUrlHostIsPrivate($host)) {
        return array_merge([
            'route' => 'import-remote',
        ], mcpRemoteContentError('Remote export host is not allowed.'));
    }

    $response = mcpRemoteHttpGet($url, ['Accept: application/json']);
    if (($response['status'] ?? 0) < 200 || ($response['status'] ?? 0) >= 300) {
        return array_merge([
            'route' => 'import-remote',
            'status' => $response['status'] ?? 0,
        ], mcpRemoteContentError('Remote export request failed.'));
    }

    $payload = json_decode((string) ($response['body'] ?? ''), true);
    if (!is_array($payload)) {
        return array_merge([
            'route' => 'import-remote',
        ], mcpRemoteContentError('Remote export returned invalid JSON.'));
    }

    if ($mode === 'copy') {
        $copyResult = mcpRemoteCopyExport(
            $rootDir,
            $targetDir,
            $targetFolderSnapshot,
            $payload,
            $url,
            $destinationName,
            $createPlayer
        );
        return array_merge([
            'route' => 'import-remote',
        ], $copyResult);
    }

    $resolvedSourceId = $sourceId !== '' ? $sourceId : mcpRemoteExportSourceId($url, $payload);
    if ($mode === 'mount-node') {
        $nodeId = PoffNodeIdentity::normalizeId($payload['source']['nodeId'] ?? null);
        $nodeUrl = mcpRemoteNodeRootUrl($url);
        if ($nodeId === '' || $nodeUrl === '') {
            return array_merge(['route' => 'import-remote'], mcpRemoteContentError('This export has no stable Node identity or valid Node URL.'));
        }
        $selfMountError = mcpRemoteLocalNodeMountError($rootDir, $nodeId);
        if ($selfMountError !== null) {
            return array_merge(['route' => 'import-remote'], mcpRemoteContentError($selfMountError));
        }
        $beforeMountCommit = $GLOBALS['__poff_remote_before_mount_commit'] ?? null;
        if (is_callable($beforeMountCommit)) {
            $beforeMountCommit($rootDir, $nodeId);
        }

        $mounted = false;
        $alreadyMounted = false;
        $update = mcpRemoteUpdateTargetFolderUnderLock(
            $rootDir,
            $targetDir,
            $targetFolderSnapshot,
            static function (string $lockedTargetDir) use ($rootDir, $nodeId, $nodeUrl, $payload, &$mounted, &$alreadyMounted): array {
                $selfMountError = mcpRemoteLocalNodeMountError($rootDir, $nodeId);
                if ($selfMountError !== null) {
                    return ['error' => $selfMountError];
                }
                return PoffConfig::updateFolderConfig(
                    $lockedTargetDir,
                    static function (array $config) use ($nodeId, $nodeUrl, $payload, &$mounted, &$alreadyMounted): array {
                        $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
                        foreach ($tree as $entry) {
                            if (is_array($entry) && ($entry['externalNode'] ?? false) === true
                                && PoffNodeIdentity::normalizeId($entry['remoteNodeId'] ?? null) === $nodeId) {
                                $alreadyMounted = true;
                                return ['config' => $config, 'error' => null];
                            }
                        }

                        $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
                        $host = trim((string) (parse_url($nodeUrl, PHP_URL_HOST) ?: 'Remote Node'));
                        $preferredName = $host;
                        $usedNames = array_fill_keys(array_filter(array_map(
                            static fn($item): string => is_array($item) ? trim((string) ($item['name'] ?? '')) : '',
                            $tree
                        )), true);
                        $name = PoffConfig::uniqueImportedName($preferredName, $nodeId, $usedNames);
                        $tree[] = [
                            'name' => $name,
                            'title' => $name,
                            'type' => 'folder',
                            'path' => $name,
                            'pageLink' => $nodeUrl,
                            'externalNode' => true,
                            'remoteNodeId' => $nodeId,
                        ];
                        $config['tree'] = array_values($tree);
                        $config['treeHash'] = hash('sha256', json_encode($config['tree']));
                        $config['updatedAt'] = date('c');
                        $mounted = true;
                        return ['config' => $config, 'error' => null];
                    }
                );
            }
        );
        if (($update['error'] ?? null) !== null) {
            return array_merge(['route' => 'import-remote'], mcpRemoteContentError((string) $update['error']));
        }
        return [
            'route' => 'import-remote',
            'allowed' => true,
            'saved' => true,
            'mounted' => $mounted,
            'alreadyMounted' => $alreadyMounted,
            'importedCount' => $mounted ? 1 : 0,
            'nodeId' => $nodeId,
            'nodeUrl' => $nodeUrl,
            'config' => PoffConfig::hydrateConfigLayout(is_array($update['config'] ?? null) ? $update['config'] : [], $targetDir),
        ];
    }
    if ($mode === 'mount') {
        $mount = mcpRemoteSingleMountPayload($payload, (string) ($opts['mountPath'] ?? ''));
        if (isset($mount['error'])) {
            return array_merge(['route' => 'import-remote'], mcpRemoteContentError((string) $mount['error']));
        }
        $selfMountError = mcpRemoteLocalNodeMountError($rootDir, $mount['nodeId']);
        if ($selfMountError !== null) {
            $message = $selfMountError === 'The local Node identity is invalid.'
                ? $selfMountError
                : 'This Work belongs to the local Node; use its local reference.';
            return array_merge(['route' => 'import-remote'], mcpRemoteContentError($message));
        }
        $beforeMountCommit = $GLOBALS['__poff_remote_before_mount_commit'] ?? null;
        if (is_callable($beforeMountCommit)) {
            $beforeMountCommit($rootDir, $mount['nodeId']);
        }

        $mounted = false;
        $alreadyMounted = false;
        $update = mcpRemoteUpdateTargetFolderUnderLock(
            $rootDir,
            $targetDir,
            $targetFolderSnapshot,
            static function (string $lockedTargetDir) use ($rootDir, $mount, $url, $resolvedSourceId, &$mounted, &$alreadyMounted): array {
                $selfMountError = mcpRemoteLocalNodeMountError($rootDir, $mount['nodeId']);
                if ($selfMountError !== null) {
                    $message = $selfMountError === 'The local Node identity is invalid.'
                        ? $selfMountError
                        : 'This Work belongs to the local Node; use its local reference.';
                    return ['error' => $message];
                }
                return PoffConfig::updateFolderConfig(
                    $lockedTargetDir,
                    static function (array $config) use ($mount, $url, $resolvedSourceId, &$mounted, &$alreadyMounted): array {
                        $existingTree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
                        foreach ($existingTree as $entry) {
                            if (is_array($entry)
                                && PoffNodeIdentity::normalizeId($entry['remoteNodeId'] ?? null) === $mount['nodeId']
                                && PoffConfig::normalizeWorkId($entry['remoteWorkId'] ?? null) === $mount['workId']) {
                                $alreadyMounted = true;
                                return ['config' => $config, 'error' => null];
                            }
                        }

                        $entries = mcpRemoteImportTreeEntries($mount['payload'], $url, $resolvedSourceId, $existingTree);
                        if (count($entries) !== 1) {
                            return ['config' => $config, 'error' => 'The selected Work could not be normalized as one graph reference.'];
                        }
                        $config['tree'] = array_merge($existingTree, $entries);
                        $config['treeHash'] = hash('sha256', json_encode($config['tree']));
                        $config['updatedAt'] = date('c');
                        $mounted = true;
                        return ['config' => $config, 'error' => null];
                    }
                );
            }
        );
        if (($update['error'] ?? null) !== null) {
            return array_merge(['route' => 'import-remote'], mcpRemoteContentError((string) $update['error']));
        }

        $config = is_array($update['config'] ?? null) ? $update['config'] : [];
        return [
            'route' => 'import-remote',
            'allowed' => true,
            'saved' => true,
            'mounted' => $mounted,
            'alreadyMounted' => $alreadyMounted,
            'importedCount' => $mounted ? 1 : 0,
            'nodeId' => $mount['nodeId'],
            'workId' => $mount['workId'],
            'config' => PoffConfig::hydrateConfigLayout($config, $targetDir),
        ];
    }

    $sourceNodeId = mcpRemoteStableNodeId($payload['source']['nodeId'] ?? '');
    $sourcePath = $payload['source']['path'] ?? null;
    $importedCount = 0;
    $update = mcpRemoteUpdateTargetFolderUnderLock(
        $rootDir,
        $targetDir,
        $targetFolderSnapshot,
        static function (string $lockedTargetDir) use ($replace, $url, $sourceNodeId, $sourcePath, $resolvedSourceId, $payload, &$importedCount): array {
            return PoffConfig::updateFolderConfig(
                $lockedTargetDir,
                static function (array $config) use ($replace, $url, $sourceNodeId, $sourcePath, $resolvedSourceId, $payload, &$importedCount): array {
                    $existingTree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
                    $existingRemoteSources = is_array($config['remoteSources'] ?? null)
                        ? $config['remoteSources']
                        : [];

                    if ($replace) {
                        $replacement = PoffRemoteFeedImport::planFeedReplacement(
                            $existingRemoteSources,
                            $existingTree,
                            $url,
                            $sourceNodeId,
                            $sourcePath
                        );
                        if ($replacement === null) {
                            return [
                                'config' => $config,
                                'error' => 'Feed URL belongs to a different or unverifiable node.',
                            ];
                        }
                        $existingRemoteSources = $replacement['remoteSources'];
                        $existingTree = $replacement['tree'];
                    }

                    $importedEntries = mcpRemoteImportTreeEntries($payload, $url, $resolvedSourceId, $existingTree);
                    $importedCount = count($importedEntries);
                    $config['tree'] = array_merge($existingTree, $importedEntries);
                    $config['treeHash'] = hash('sha256', json_encode($config['tree']));
                    $config['updatedAt'] = date('c');
                    $config['remoteSources'] = array_values(array_filter(array_merge(
                        $existingRemoteSources,
                        [[
                            'id' => $resolvedSourceId,
                            'nodeId' => $sourceNodeId,
                            'url' => $url,
                            'path' => $sourcePath ?? '',
                            'importedAt' => $config['updatedAt'],
                        ]]
                    ), 'is_array'));

                    return ['config' => $config, 'error' => null];
                }
            );
        }
    );
    if (($update['error'] ?? null) !== null) {
        return array_merge([
            'route' => 'import-remote',
        ], mcpRemoteContentError((string) $update['error']));
    }
    $config = is_array($update['config'] ?? null) ? $update['config'] : [];

    return [
        'route' => 'import-remote',
        'allowed' => true,
        'saved' => true,
        'sourceId' => $resolvedSourceId,
        'importedCount' => $importedCount,
        'config' => PoffConfig::hydrateConfigLayout($config, $targetDir),
    ];
}
