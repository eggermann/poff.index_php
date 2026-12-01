<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../../includes/PoffConfig.php';
require_once __DIR__ . '/../../includes/Converter.php';
require_once __DIR__ . '/../../includes/Core/RemoteFeedImport.php';

const MCP_CREATE_REMOTE_MAX_BYTES = 134217728;
const MCP_CREATE_COPY_MAX_ENTRIES = 5000;
const MCP_CREATE_COPY_MAX_DEPTH = 24;
const MCP_CREATE_COPY_MAX_BYTES = 536870912;

function mcpSanitizeRelPath(string $path): string
{
    $parts = preg_split('/[\\/]+/', $path) ?: [];
    $cleanParts = [];

    foreach ($parts as $part) {
        $part = trim($part);
        if ($part === '' || $part === '.' || $part === '..') {
            continue;
        }
        $clean = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $part);
        $clean = trim($clean, '-');
        if ($clean !== '') {
            $cleanParts[] = $clean;
        }
    }

    return $cleanParts === [] ? 'untitled' : implode(DIRECTORY_SEPARATOR, $cleanParts);
}

function mcp_sanitize_relpath(string $path): string
{
    // Internal compatibility wrapper for older MCP helper callers.
    return mcpSanitizeRelPath($path);
}

function mcpCreateCopyDirectoryEntries(string $directory): array
{
    $handle = @opendir($directory);
    if (!is_resource($handle)) {
        throw new RuntimeException('Could not read a local copy source directory.');
    }
    $entries = [];
    try {
        while (($entry = readdir($handle)) !== false) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $entries[] = $entry;
            if (count($entries) > MCP_CREATE_COPY_MAX_ENTRIES) {
                throw new LengthException('Local copy source exceeds the directory entry limit.');
            }
        }
    } finally {
        closedir($handle);
    }
    sort($entries, SORT_STRING);
    return $entries;
}

function mcpInspectLocalCopyTree(string $path, array &$budget = [], int $depth = 0): void
{
    if ($depth > MCP_CREATE_COPY_MAX_DEPTH) {
        throw new LengthException('Local copy source exceeds the safe depth limit.');
    }
    if (is_link($path)) {
        return;
    }
    if (is_dir($path)) {
        foreach (mcpCreateCopyDirectoryEntries($path) as $entry) {
            $budget['entries'] = (int) ($budget['entries'] ?? 0) + 1;
            if ($budget['entries'] > MCP_CREATE_COPY_MAX_ENTRIES) {
                throw new LengthException('Local copy source exceeds the safe entry limit.');
            }
            mcpInspectLocalCopyTree($path . DIRECTORY_SEPARATOR . $entry, $budget, $depth + 1);
        }
        return;
    }
    if (!is_file($path)) {
        return;
    }
    $size = @filesize($path);
    if (!is_int($size) || $size < 0) {
        throw new RuntimeException('Could not inspect a local copy source file.');
    }
    $budget['bytes'] = (int) ($budget['bytes'] ?? 0) + $size;
    if ($budget['bytes'] > MCP_CREATE_COPY_MAX_BYTES) {
        throw new LengthException('Local copy source exceeds the total byte limit.');
    }
}

function mcpCopyIsOperatorState(string $path): bool
{
    $name = strtolower(basename($path));
    return in_array($name, ['.poff-auth.php', 'auth.config.php', 'poff.node.json'], true)
        || str_starts_with($name, '.poff-auth') || str_starts_with($name, 'auth.config.php.')
        || $name === '.env' || str_starts_with($name, '.env.')
        || str_starts_with($name, '.poff-node-');
}

function mcpCopyRecursive(string $src, string $dst, ?array &$budget = null, int $depth = 0): void
{
    // A local Work copy must not follow a child symlink out of its source tree.
    if (is_link($src) || is_link($dst) || mcpCopyIsOperatorState($src)) {
        return;
    }
    if ($depth > MCP_CREATE_COPY_MAX_DEPTH) {
        throw new LengthException('Local copy source exceeds the safe depth limit.');
    }
    $budget ??= ['entries' => 0, 'bytes' => 0];

    if (is_dir($src)) {
        if (!is_dir($dst)) {
            if (!mkdir($dst, 0755, true) && !is_dir($dst)) {
                throw new RuntimeException('Could not create a local copy destination directory.');
            }
        }
        foreach (mcpCreateCopyDirectoryEntries($src) as $item) {
            $budget['entries']++;
            if ($budget['entries'] > MCP_CREATE_COPY_MAX_ENTRIES) {
                throw new LengthException('Local copy source exceeds the safe entry limit.');
            }
            $from = $src . DIRECTORY_SEPARATOR . $item;
            $to = $dst . DIRECTORY_SEPARATOR . $item;
            mcpCopyRecursive($from, $to, $budget, $depth + 1);
        }
    } else {
        if (!is_file($src)) {
            return;
        }
        $size = @filesize($src);
        if (!is_int($size) || $size < 0 || $size > MCP_CREATE_COPY_MAX_BYTES - (int) $budget['bytes']) {
            throw new LengthException('Local copy source exceeds the safe byte limit.');
        }
        $budget['bytes'] += $size;
        $dir = dirname($dst);
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('Could not create a local copy destination directory.');
            }
        }
        if (strtolower(basename($src)) === 'poff.config.json') {
            $metadata = PoffConfig::readStoredConfigFile($src);
            if (is_array($metadata) && is_array($metadata['work']['capabilities']['converter'] ?? null)) {
                // Reset before first publication, not only during later ID repair.
                $network = $metadata['work']['capabilities']['converter']['network'] ?? [];
                $metadata['work']['capabilities']['converter']['network'] = array_merge(
                    is_array($network) ? $network : [], ['publish' => false]
                );
                if (mcpWriteJsonFile($dst, $metadata) !== null) {
                    throw new RuntimeException('Could not copy Converter Work metadata safely.');
                }
                return;
            }
        }
        if (strtolower(basename($src)) === 'converter.json') {
            $definition = mcpReadJsonFileBounded($src, 1048576);
            if (is_array($definition) && strtolower((string) ($definition['type'] ?? 'converter')) === 'converter') {
                $network = $definition['network'] ?? [];
                $definition['network'] = array_merge(is_array($network) ? $network : [], ['publish' => false]);
                if (mcpWriteJsonFile($dst, $definition) !== null) {
                    throw new RuntimeException('Could not copy legacy Converter metadata safely.');
                }
                return;
            }
        }
        if (!copy($src, $dst)) {
            throw new RuntimeException('Could not copy a local Work file.');
        }
    }
}

function mcpCreateDestinationIsSafe(string $rootDir, string $relativePath): bool
{
    $base = realpath($rootDir);
    if (!is_string($base) || !is_dir($base) || mcpPathHasSymlinkComponent($base, $relativePath)) {
        return false;
    }

    $current = $base;
    $segments = preg_split('#[\\\\/]#', trim($relativePath, "/\\")) ?: [];
    foreach ($segments as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return false;
        }
        $candidate = $current . DIRECTORY_SEPARATOR . $segment;
        if (is_link($candidate)) {
            return false;
        }
        if (file_exists($candidate)) {
            $resolved = realpath($candidate);
            if (!is_string($resolved)) {
                return false;
            }
            $basePrefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if ($resolved !== $base && strpos($resolved, $basePrefix) !== 0) {
                return false;
            }
            $current = $resolved;
        } else {
            $current = $candidate;
        }
    }

    return true;
}

function mcpCopiedConverterStableId(array $metadata): ?string
{
    $work = is_array($metadata['work'] ?? null) ? $metadata['work'] : [];
    $capabilities = is_array($work['capabilities'] ?? null) ? $work['capabilities'] : [];
    $converter = is_array($capabilities['converter'] ?? null) ? $capabilities['converter'] : null;
    if ($converter === null) {
        return null;
    }

    $name = strtolower(trim((string) ($converter['name'] ?? '')));
    if ($name === '') {
        $stableId = strtolower(trim((string) ($converter['stableId'] ?? '')));
        $name = preg_replace('/^converter\\//', '', $stableId) ?? $stableId;
    }
    $slug = trim(preg_replace('/[^a-z0-9._-]+/i', '-', $name) ?: '', '-.');
    if ($slug === '') {
        $slug = 'work';
    }
    $workId = trim((string) ($metadata['id'] ?? ''));
    if ($workId === '') {
        return null;
    }
    return 'converter/' . trim($slug, '-.') . '-copy-' . substr(hash('sha256', $workId), 0, 10);
}

function mcp_copy_recursive(string $src, string $dst): void
{
    // Internal compatibility wrapper for older MCP helper callers.
    mcpCopyRecursive($src, $dst);
}

function mcpCreateWriteNoReplace(string $targetFile, string $body): bool
{
    $directory = dirname($targetFile);
    $temporaryPath = tempnam($directory, '.poff-download-');
    if (!is_string($temporaryPath) || $temporaryPath === '') {
        return false;
    }

    try {
        $written = file_put_contents($temporaryPath, $body, LOCK_EX);
        if ($written !== strlen($body) || file_exists($targetFile) || is_link($targetFile)) {
            return false;
        }
        if (!@link($temporaryPath, $targetFile)) {
            return false;
        }
        @chmod($targetFile, 0644);
        return true;
    } finally {
        if (is_file($temporaryPath)) {
            @unlink($temporaryPath);
        }
    }
}

function mcpRegenerateCopiedWorkIds(string $sourceDir, string $destinationDir): array
{
    $sourceRoot = realpath($sourceDir);
    if (!is_string($sourceRoot) || !is_dir($sourceRoot)) {
        return ['count' => 0, 'errors' => ['Copied source folder could not be resolved.']];
    }

    $count = 0;
    $errors = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($sourceRoot, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach ($iterator as $sourceFile) {
        if (!$sourceFile->isFile()) {
            continue;
        }

        $metadataPath = $sourceFile->getPathname();
        $metadataName = $sourceFile->getFilename();
        $isFolderMetadata = $metadataName === 'poff.config.json';
        $isFileMetadata = $metadataName !== ''
            && str_ends_with($metadataName, '.config.json')
            && basename(dirname($metadataPath)) === '.works';
        if (!$isFolderMetadata && !$isFileMetadata) {
            continue;
        }

        $relativePath = substr($metadataPath, strlen(rtrim($sourceRoot, DIRECTORY_SEPARATOR)) + 1);
        $copiedMetadataPath = rtrim($destinationDir, '/\\')
            . DIRECTORY_SEPARATOR
            . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath);
        if (!is_file($copiedMetadataPath)) {
            continue;
        }

        try {
            $metadata = PoffConfig::readStoredConfigFile($copiedMetadataPath);
        } catch (LengthException $error) {
            $errors[] = 'Copied Work metadata exceeds the safe read limit.';
            continue;
        }
        if (!is_array($metadata)) {
            continue;
        }

        $metadata = PoffConfig::reassignWorkIdForCopy($metadata);
        $copiedStableId = mcpCopiedConverterStableId($metadata);
        if ($copiedStableId !== null) {
            $metadata['work']['capabilities']['converter']['stableId'] = $copiedStableId;
            $copiedConverterPath = dirname($copiedMetadataPath) . DIRECTORY_SEPARATOR . 'converter.json';
            if (is_file($copiedConverterPath) && !is_link($copiedConverterPath)) {
                try {
                    $legacyDefinition = mcpReadJsonFileBounded($copiedConverterPath, 1048576);
                } catch (LengthException $error) {
                    $errors[] = 'Copied Converter definition exceeds the safe read limit.';
                    continue;
                }
                if (is_array($legacyDefinition)
                    && strtolower(trim((string) ($legacyDefinition['type'] ?? 'converter'))) === 'converter') {
                    $legacyDefinition['stableId'] = $copiedStableId;
                    if (mcpWriteJsonFile($copiedConverterPath, $legacyDefinition) !== null) {
                        $errors[] = 'Failed to assign a new converter ID to copied Work metadata.';
                        continue;
                    }
                }
            }
        }
        $encoded = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || !PoffConfig::writeMetadataJsonAtomically($copiedMetadataPath, $metadata)) {
            $errors[] = 'Failed to assign a new identity to copied Work metadata.';
            continue;
        }
        $count++;
    }

    return ['count' => $count, 'errors' => $errors];
}

function mcpUrlHostIsPrivate(string $host): bool
{
    if ($host === '') {
        return true;
    }
    if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
        return true;
    }

    $ips = gethostbynamel($host);
    if (!is_array($ips) || $ips === []) {
        $ips = [$host];
    }

    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $isPublic = filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if ($isPublic === false) {
                return true;
            }
            continue;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            if ($ip === '::1' || str_starts_with(strtolower($ip), 'fe80:') || str_starts_with(strtolower($ip), 'fc') || str_starts_with(strtolower($ip), 'fd')) {
                return true;
            }
            $isPublic = filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if ($isPublic === false) {
                return true;
            }
        }
    }

    return false;
}

function mcp_url_host_is_private(string $host): bool
{
    // Internal compatibility wrapper for older MCP helper callers.
    return mcpUrlHostIsPrivate($host);
}

function handleCreate(array $opts): array
{
    $rootDir = $opts['rootDir'];
    // Destinations are relative to the configured /poff store, not a viewer Work path.
    $access = mcpEditorAccessState($rootDir);
    if (!$access['allowed']) {
        return array_merge(['route' => 'create', 'created' => false, 'copied' => false, 'downloaded' => false], $access);
    }

    $dest = $opts['dest'] ?? '';
    $path = $opts['path'] ?? null;
    $url = $opts['url'] ?? null;
    $poffDir = $opts['poffDir'] ?? ($rootDir . DIRECTORY_SEPARATOR . 'poff');
    if (!is_dir($poffDir)) {
        mkdir($poffDir, 0755, true);
    }
    $poffDir = realpath($poffDir) ?: $poffDir;
    $pathBase = $poffDir;

    if ($dest === '') {
        mcpJsonError('Missing dest parameter', ['route' => 'create']);
    }

    $safeDest = mcpSanitizeRelPath($dest);
    if (!mcpCreateDestinationIsSafe($pathBase, $safeDest)) {
        return [
            'route' => 'create',
            'dest' => $safeDest,
            'destPath' => $pathBase . DIRECTORY_SEPARATOR . $safeDest,
            'created' => false,
            'copied' => false,
            'downloaded' => false,
            'errors' => ['Destination contains a symlink or resolves outside /poff.'],
            'details' => [],
        ];
    }
    $destDir = $poffDir . DIRECTORY_SEPARATOR . $safeDest;

    $created = false;
    $copied = false;
    $downloaded = false;
    $errors = [];
    $details = [];

    if ($path) {
        $absSrc = mcpResolvePathInsideRoot($pathBase, (string) $path);
        if ($absSrc === null) {
            $errors[] = 'Source path not found or outside /poff';
        } elseif (mcpCopyIsOperatorState($absSrc)) {
            $errors[] = 'Operator credentials and Node state are not Work copy sources.';
        } else {
            try {
                $inspectionBudget = [];
                mcpInspectLocalCopyTree($absSrc, $inspectionBudget);
                $copyBudget = null;
                mcpCopyRecursive($absSrc, $destDir, $copyBudget);
                $copied = true;
                $details['copiedFrom'] = $absSrc;
                if (is_dir($absSrc)) {
                    $identityResult = mcpRegenerateCopiedWorkIds($absSrc, $destDir);
                    $details['reidentifiedWorks'] = $identityResult['count'];
                    $errors = array_merge($errors, $identityResult['errors']);
                }
            } catch (LengthException $error) {
                $errors[] = 'Local copy source exceeds safe traversal or size limits.';
            } catch (RuntimeException $error) {
                $errors[] = 'Local copy could not be completed.';
            }
        }
    } elseif ($url) {
        $scheme = strtolower((string) (parse_url((string) $url, PHP_URL_SCHEME) ?? ''));
        $host = strtolower((string) (parse_url((string) $url, PHP_URL_HOST) ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            $errors[] = 'Only http and https URLs are allowed';
        }
        if ($host === '' || mcpUrlHostIsPrivate($host)) {
            $errors[] = 'URL host is not allowed';
        }
        $fname = basename(parse_url((string) $url, PHP_URL_PATH) ?: '');
        if ($fname === '' || $fname === '/' || $fname === '.') {
            $fname = 'download.bin';
        }
        if (PoffRemoteFeedImport::isUnsafePublicServerFilename($fname)) {
            $errors[] = 'Server-executable, active-content, or server-configuration files cannot be downloaded into a public Work.';
        }
        if ($errors === []) {
            $response = Converter::httpRequestPinned(
                'GET',
                (string) $url,
                null,
                ['Accept: */*'],
                30,
                MCP_CREATE_REMOTE_MAX_BYTES
            );
            if (empty($response['ok'])) {
                $errors[] = (string) ($response['error'] ?? '') !== ''
                    ? 'Download failed: ' . (string) $response['error']
                    : 'Download failed or URL was unreachable';
            } elseif (!is_dir($destDir) && !mkdir($destDir, 0755, true) && !is_dir($destDir)) {
                $errors[] = 'Failed to create download destination.';
            } else {
                $targetFile = $destDir . DIRECTORY_SEPARATOR . $fname;
                if (!mcpCreateWriteNoReplace($targetFile, (string) ($response['body'] ?? ''))) {
                    $errors[] = 'Download target exists or could not be stored safely.';
                } else {
                    $downloaded = true;
                    $details['downloadedFile'] = $targetFile;
                }
            }
        }
    } else {
        if (pathinfo($safeDest, PATHINFO_EXTENSION)) {
            $errors[] = 'Destination looks like a file; provide --path to copy an existing file from /poff.';
        } else {
            if (!is_dir($destDir)) {
                mkdir($destDir, 0755, true);
                $created = true;
            }
        }
    }

    return [
        'route' => 'create',
        'dest' => $safeDest,
        'destPath' => $destDir,
        'created' => $created,
        'copied' => $copied,
        'downloaded' => $downloaded,
        'errors' => $errors,
        'details' => $details,
    ];
}
