<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../../includes/PoffConfig.php';
require_once __DIR__ . '/../../includes/Converter.php';
require_once __DIR__ . '/../../includes/Core/RemoteFeedImport.php';
require_once __DIR__ . '/../../includes/Core/PublicHostPolicy.php';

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
        if ($depth > 0 && PoffFilesystemPathPolicy::hasNodeBoundaryMarker($path)) {
            return;
        }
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

function mcpCreateCopyFileComplete(string $source, string $destination, int $expectedBytes): bool
{
    $writer = $GLOBALS['__poff_mcp_create_copy_writer'] ?? null;
    $copied = is_callable($writer)
        ? $writer($source, $destination)
        : @copy($source, $destination);
    if ($copied !== true) {
        return false;
    }

    clearstatcache(true, $source);
    clearstatcache(true, $destination);
    $sourceBytesAfter = @filesize($source);
    $destinationBytes = @filesize($destination);
    if (!is_int($sourceBytesAfter)
        || !is_int($destinationBytes)
        || $sourceBytesAfter !== $expectedBytes
        || $destinationBytes !== $expectedBytes) {
        @unlink($destination);
        return false;
    }

    return true;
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
        if ($depth > 0 && PoffFilesystemPathPolicy::hasNodeBoundaryMarker($src)) {
            return;
        }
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
        if (!mcpCreateCopyFileComplete($src, $dst, $size)) {
            throw new RuntimeException('Could not copy a local Work file completely.');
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
            if (is_dir($current) && PoffFilesystemPathPolicy::hasNodeBoundaryMarker($current)) {
                return false;
            }
        } else {
            $current = $candidate;
        }
    }

    return true;
}

function mcpCreateEnsureDirectoryPath(string $rootDir, string $relativePath, array &$createdDirectories): bool
{
    $currentDirectory = realpath($rootDir);
    if (!is_string($currentDirectory)) {
        return false;
    }

    $segments = array_values(array_filter(
        explode('/', str_replace('\\', '/', trim($relativePath, "/\\"))),
        static fn(string $segment): bool => $segment !== ''
    ));
    foreach ($segments as $segment) {
        if ($segment === '.' || $segment === '..') {
            return false;
        }
        $candidate = $currentDirectory . DIRECTORY_SEPARATOR . $segment;
        if (is_link($candidate)) {
            return false;
        }
        if (is_dir($candidate)) {
            $resolved = realpath($candidate);
            if (!is_string($resolved)) {
                return false;
            }
            $currentDirectory = $resolved;
            if (PoffFilesystemPathPolicy::hasNodeBoundaryMarker($currentDirectory)) {
                return false;
            }
            continue;
        }
        if (file_exists($candidate) || !mcpCreateMakeDirectory($candidate, 0755)) {
            return false;
        }
        $createdDirectories[] = $candidate;
        $currentDirectory = $candidate;
    }

    return true;
}

function mcpCreateMakeDirectory(string $path, int $mode): bool
{
    $maker = $GLOBALS['__poff_create_directory_maker'] ?? null;
    return is_callable($maker)
        ? $maker($path, $mode) === true
        : @mkdir($path, $mode);
}

function mcpCreateRemoveEmptyDirectories(array $directories): void
{
    foreach (array_reverse($directories) as $directory) {
        if (is_string($directory) && is_dir($directory) && !is_link($directory)) {
            @rmdir($directory);
        }
    }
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

function mcpRemoveLocalCopyTree(string $path): void
{
    if (is_link($path)) {
        return;
    }
    if (is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }

    $entries = [];
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if (count($entries) >= MCP_CREATE_COPY_MAX_ENTRIES
                || $iterator->getDepth() > MCP_CREATE_COPY_MAX_DEPTH
                || $entry->isLink()
                || (!$entry->isFile() && !$entry->isDir())) {
                return;
            }
            $entries[] = ['path' => $entry->getPathname(), 'directory' => $entry->isDir()];
        }
    } catch (Throwable) {
        return;
    }

    foreach ($entries as $entry) {
        if ($entry['directory']) {
            if (!@rmdir($entry['path'])) {
                return;
            }
        } elseif (!@unlink($entry['path'])) {
            return;
        }
    }
    @rmdir($path);
}

/** Remove abandoned private copy stages while holding the Node mutation lock. */
function mcpCreateRecoverLocalCopyStages(string $directory): bool
{
    try {
        $entries = mcpCreateCopyDirectoryEntries($directory);
    } catch (Throwable) {
        return false;
    }

    foreach ($entries as $entry) {
        if (preg_match('/^\.poff-copy-[A-Za-z0-9]{6,32}$/D', $entry) !== 1) {
            continue;
        }
        $path = $directory . DIRECTORY_SEPARATOR . $entry;
        $stat = @lstat($path);
        $type = is_array($stat) ? ((int) ($stat['mode'] ?? 0) & 0170000) : 0;
        if (!is_array($stat) || !in_array($type, [0100000, 0040000], true)
            || ($type === 0100000 && (int) ($stat['nlink'] ?? 0) !== 1)) {
            return false;
        }

        mcpRemoveLocalCopyTree($path);
        clearstatcache(true, $path);
        if (file_exists($path) || is_link($path)) {
            return false;
        }
    }

    return true;
}

function mcpCreateWriteNoReplace(string $targetFile, string $body): bool
{
    $directory = dirname($targetFile);
    $temporaryPath = tempnam($directory, '.poff-download-');
    if (!is_string($temporaryPath) || $temporaryPath === '') {
        return false;
    }

    try {
        $writer = $GLOBALS['__poff_create_download_writer'] ?? null;
        $written = is_callable($writer)
            ? $writer($temporaryPath, $body)
            : file_put_contents($temporaryPath, $body, LOCK_EX);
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

function mcpCreateDownloadJournalPath(string $stageParent): string
{
    return rtrim($stageParent, '/\\') . DIRECTORY_SEPARATOR . '.poff-create.journal.json';
}

function mcpCreateWriteDownloadJournal(string $stageParent, array $journal): bool
{
    $journalPath = mcpCreateDownloadJournalPath($stageParent);
    if (is_link($journalPath)) {
        return false;
    }
    $encoded = json_encode($journal, JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded) || strlen($encoded) > 8192) {
        return false;
    }
    $temporaryPath = @tempnam($stageParent, '.poff-create-journal-');
    if (!is_string($temporaryPath)
        || realpath(dirname($temporaryPath)) !== realpath($stageParent)) {
        if (is_string($temporaryPath)) {
            @unlink($temporaryPath);
        }
        return false;
    }
    $written = @file_put_contents($temporaryPath, $encoded, LOCK_EX);
    $ok = $written === strlen($encoded)
        && @chmod($temporaryPath, 0600)
        && !is_link($journalPath)
        && @rename($temporaryPath, $journalPath);
    if (!$ok) {
        @unlink($temporaryPath);
    }
    return $ok;
}

function mcpCreateReadDownloadJournal(string $stageParent): ?array
{
    $journalPath = mcpCreateDownloadJournalPath($stageParent);
    if (is_link($journalPath)) {
        return null;
    }
    $stream = @fopen($journalPath, 'rb');
    if (!is_resource($stream)) {
        return null;
    }
    try {
        $stat = fstat($stream);
        if (!is_array($stat)
            || (($stat['mode'] ?? 0) & 0170000) !== 0100000
            || (int) ($stat['size'] ?? 0) > 8192) {
            return null;
        }
        $contents = stream_get_contents($stream, 8193);
    } finally {
        fclose($stream);
    }
    if (!is_string($contents) || strlen($contents) > 8192) {
        return null;
    }
    $journal = json_decode($contents, true);
    return is_array($journal) ? $journal : null;
}

function mcpCreateRemoveDownloadJournal(string $stageParent): bool
{
    $journalPath = mcpCreateDownloadJournalPath($stageParent);
    if (!file_exists($journalPath) && !is_link($journalPath)) {
        return true;
    }
    return !is_link($journalPath) && is_file($journalPath) && @unlink($journalPath);
}

function mcpCreateDirectoryIsEmpty(string $directory): bool
{
    try {
        $entries = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);
        return !$entries->valid();
    } catch (Throwable) {
        return false;
    }
}

function mcpCreateRecoverDownloadJournal(string $stageParent): bool
{
    $journalPath = mcpCreateDownloadJournalPath($stageParent);
    if (!file_exists($journalPath) && !is_link($journalPath)) {
        return true;
    }
    $journal = mcpCreateReadDownloadJournal($stageParent);
    if (!is_array($journal)
        || ($journal['schemaVersion'] ?? null) !== 1
        || !is_string($journal['stageName'] ?? null)
        || preg_match('/^\\.poff-create-[a-f0-9]{16}$/D', $journal['stageName']) !== 1
        || !is_string($journal['publishName'] ?? null)
        || preg_match('/^[a-zA-Z0-9._-]{1,255}$/D', $journal['publishName']) !== 1
        || in_array($journal['publishName'], ['.', '..'], true)
        || !is_bool($journal['committed'] ?? null)) {
        return false;
    }

    $stagePath = rtrim($stageParent, '/\\') . DIRECTORY_SEPARATOR . $journal['stageName'];
    $publishPath = rtrim($stageParent, '/\\') . DIRECTORY_SEPARATOR . $journal['publishName'];
    $stageExists = file_exists($stagePath) || is_link($stagePath);
    $publishExists = file_exists($publishPath) || is_link($publishPath);
    $stageStat = $stageExists ? @lstat($stagePath) : false;
    $publishStat = $publishExists ? @lstat($publishPath) : false;
    $device = $journal['stageDevice'] ?? null;
    $inode = $journal['stageInode'] ?? null;
    if (($device === null) !== ($inode === null)
        || ($device !== null && (!is_int($device) || !is_int($inode)))) {
        return false;
    }

    if ($stageExists) {
        if (!is_array($stageStat)
            || (($stageStat['mode'] ?? 0) & 0170000) !== 0040000
            || $device === null
            || (int) ($stageStat['dev'] ?? -1) !== $device
            || (int) ($stageStat['ino'] ?? -1) !== $inode) {
            if ($device === null && !$journal['committed']
                && is_array($stageStat)
                && (($stageStat['mode'] ?? 0) & 0170000) === 0040000
                && mcpCreateDirectoryIsEmpty($stagePath)
                && @rmdir($stagePath)) {
                return mcpCreateRemoveDownloadJournal($stageParent);
            }
            return false;
        }
        if ($journal['committed']) {
            return false;
        }
        mcpRemoveLocalCopyTree($stagePath);
        if (file_exists($stagePath) || is_link($stagePath)) {
            return false;
        }
        return mcpCreateRemoveDownloadJournal($stageParent);
    }

    if ($device === null && !$journal['committed']) {
        return mcpCreateRemoveDownloadJournal($stageParent);
    }
    if (is_array($publishStat)
        && (($publishStat['mode'] ?? 0) & 0170000) === 0040000
        && (int) ($publishStat['dev'] ?? -1) === $device
        && (int) ($publishStat['ino'] ?? -1) === $inode) {
        return mcpCreateRemoveDownloadJournal($stageParent);
    }
    return false;
}

function mcpCreateRecoverPendingDownloadJournals(string $rootDir, string $relativePath): bool
{
    $currentDirectory = realpath($rootDir);
    if (!is_string($currentDirectory) || !is_dir($currentDirectory)) {
        return false;
    }
    $segments = array_values(array_filter(
        explode('/', str_replace('\\', '/', trim($relativePath, "/\\"))),
        static fn(string $segment): bool => $segment !== ''
    ));
    if (!mcpCreateRecoverDownloadJournal($currentDirectory)) {
        return false;
    }
    foreach ($segments as $segment) {
        if ($segment === '.' || $segment === '..') {
            return false;
        }
        $candidate = $currentDirectory . DIRECTORY_SEPARATOR . $segment;
        if (is_link($candidate)) {
            return false;
        }
        if (!is_dir($candidate)) {
            break;
        }
        $resolved = realpath($candidate);
        if (!is_string($resolved)) {
            return false;
        }
        $currentDirectory = $resolved;
        if (!mcpCreateRecoverDownloadJournal($currentDirectory)) {
            return false;
        }
    }
    return true;
}

/** Build a downloaded Work privately, then publish its first missing path segment with one rename. */
function mcpCreatePublishDownloadedWork(string $rootDir, string $relativePath, string $targetFile, string $body): bool
{
    $segments = array_values(array_filter(explode('/', str_replace('\\', '/', trim($relativePath, "/\\"))), static fn(string $segment): bool => $segment !== ''));
    $currentDirectory = realpath($rootDir);
    if (!is_string($currentDirectory) || $segments === []) {
        return false;
    }

    $firstMissingIndex = null;
    foreach ($segments as $index => $segment) {
        $candidate = $currentDirectory . DIRECTORY_SEPARATOR . $segment;
        if (is_link($candidate)) {
            return false;
        }
        if (!file_exists($candidate)) {
            $firstMissingIndex = $index;
            break;
        }
        if (!is_dir($candidate)) {
            return false;
        }
        $resolvedCandidate = realpath($candidate);
        if (!is_string($resolvedCandidate)) {
            return false;
        }
        $currentDirectory = $resolvedCandidate;
    }
    if (!is_int($firstMissingIndex)) {
        return false;
    }

    try {
        $stagingName = '.poff-create-' . bin2hex(random_bytes(8));
    } catch (Throwable) {
        return false;
    }
    $stagingDirectory = $currentDirectory . DIRECTORY_SEPARATOR . $stagingName;
    $publishPath = $currentDirectory . DIRECTORY_SEPARATOR . $segments[$firstMissingIndex];
    $journal = [
        'schemaVersion' => 1,
        'stageName' => $stagingName,
        'publishName' => $segments[$firstMissingIndex],
        'stageDevice' => null,
        'stageInode' => null,
        'committed' => false,
    ];
    if (!mcpCreateWriteDownloadJournal($currentDirectory, $journal)) {
        return false;
    }
    if (!@mkdir($stagingDirectory, 0700)) {
        mcpCreateRemoveDownloadJournal($currentDirectory);
        return false;
    }
    $crashSeam = $GLOBALS['__poff_create_after_stage'] ?? null;
    if (is_callable($crashSeam)) {
        $crashSeam('after-stage-mkdir-empty');
    }
    $stageStat = @lstat($stagingDirectory);
    if (!is_array($stageStat)
        || (($stageStat['mode'] ?? 0) & 0170000) !== 0040000) {
        @rmdir($stagingDirectory);
        mcpCreateRemoveDownloadJournal($currentDirectory);
        return false;
    }
    $journal['stageDevice'] = (int) ($stageStat['dev'] ?? -1);
    $journal['stageInode'] = (int) ($stageStat['ino'] ?? -1);
    if ($journal['stageDevice'] < 0 || $journal['stageInode'] < 0
        || !mcpCreateWriteDownloadJournal($currentDirectory, $journal)) {
        if (mcpCreateDirectoryIsEmpty($stagingDirectory)) {
            @rmdir($stagingDirectory);
            mcpCreateRemoveDownloadJournal($currentDirectory);
        }
        return false;
    }
    if (is_callable($crashSeam)) {
        $crashSeam('after-stage-mkdir');
    }

    $published = false;
    try {
        $stagedDestination = $stagingDirectory;
        $remainingSegments = array_slice($segments, $firstMissingIndex + 1);
        if ($remainingSegments !== []) {
            $stagedDestination .= DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $remainingSegments);
            if (!@mkdir($stagedDestination, 0755, true)) {
                return false;
            }
        }

        if (!mcpCreateWriteNoReplace($stagedDestination . DIRECTORY_SEPARATOR . basename($targetFile), $body)
            || !@chmod($stagingDirectory, 0755)
            || !mcpCreateDestinationIsSafe($rootDir, $relativePath)
            || file_exists($publishPath)
            || is_link($publishPath)) {
            return false;
        }
        if (is_callable($crashSeam)) {
            $crashSeam('before-publish');
        }
        if (!@rename($stagingDirectory, $publishPath)) {
            return false;
        }
        $published = true;
        if (is_callable($crashSeam)) {
            $crashSeam('after-publish');
        }
        $journal['committed'] = true;
        mcpCreateWriteDownloadJournal($currentDirectory, $journal);
        mcpCreateRemoveDownloadJournal($currentDirectory);
        return true;
    } finally {
        if (!$published) {
            mcpRemoveLocalCopyTree($stagingDirectory);
            if (!file_exists($stagingDirectory) && !is_link($stagingDirectory)) {
                mcpCreateRemoveDownloadJournal($currentDirectory);
            }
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
    $entriesSeen = 0;
    $configBytesRead = 0;
    $sourceDirectory = new RecursiveDirectoryIterator($sourceRoot, RecursiveDirectoryIterator::SKIP_DOTS);
    $sourceFilter = new RecursiveCallbackFilterIterator(
        $sourceDirectory,
        static fn(SplFileInfo $entry): bool => !$entry->isLink()
            && (!$entry->isDir()
                || $entry->getPathname() === $sourceRoot
                || !PoffFilesystemPathPolicy::hasNodeBoundaryMarker($entry->getPathname()))
    );
    $iterator = new RecursiveIteratorIterator(
        $sourceFilter,
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $sourceFile) {
        $entriesSeen++;
        if ($entriesSeen > MCP_CREATE_COPY_MAX_ENTRIES || $iterator->getDepth() > MCP_CREATE_COPY_MAX_DEPTH) {
            return ['count' => $count, 'errors' => ['Copied Work identity scan exceeds the safe traversal limit.']];
        }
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
            $remainingConfigBytes = PoffConfig::MAX_FOLDER_TOTAL_CONFIG_BYTES - $configBytesRead;
            $metadataBytesRead = 0;
            $metadata = PoffConfig::readStoredConfigFile(
                $copiedMetadataPath,
                min(PoffConfig::MAX_FOLDER_CONFIG_BYTES, max(0, $remainingConfigBytes)),
                $metadataBytesRead
            );
            $configBytesRead += $metadataBytesRead;
        } catch (LengthException $error) {
            $configBytesRead += $metadataBytesRead;
            return ['count' => $count, 'errors' => ['Copied Work metadata exceeds the safe aggregate or per-file read limit.']];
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
    return PoffPublicHostPolicy::isPrivate($host);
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

    if ($dest === '') {
        throw new McpRouteFailure('Missing dest parameter', ['route' => 'create']);
    }

    $poffDir = $opts['poffDir'] ?? ($rootDir . DIRECTORY_SEPARATOR . 'poff');
    if (!is_dir($poffDir)) {
        mkdir($poffDir, 0755, true);
    }
    $poffDir = realpath($poffDir) ?: $poffDir;
    $pathBase = $poffDir;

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
            $sourceState = @stat($absSrc);
            try {
                $copyState = PoffConfig::withNodeMutationLock($rootDir, static function () use (
                    $rootDir,
                    $pathBase,
                    $path,
                    $absSrc,
                    $sourceState,
                    $safeDest,
                    $destDir
                ): array {
                    if (!mcpCreateDestinationIsSafe($pathBase, $safeDest)) {
                        return ['copied' => false, 'errors' => ['Destination contains a symlink or resolves outside /poff.']];
                    }
                    if (file_exists($destDir) || is_link($destDir)) {
                        return ['copied' => false, 'errors' => ['Destination already exists.']];
                    }
                    $sourcePath = mcpResolvePathInsideRoot($pathBase, (string) $path);
                    if ($sourcePath === null || mcpCopyIsOperatorState($sourcePath)) {
                        return ['copied' => false, 'errors' => ['Source path not found or outside /poff']];
                    }
                    $currentSourceState = @stat($sourcePath);
                    if ($sourcePath !== $absSrc
                        || !is_array($sourceState)
                        || !is_array($currentSourceState)
                        || (int) ($currentSourceState['dev'] ?? -1) !== (int) ($sourceState['dev'] ?? -2)
                        || (int) ($currentSourceState['ino'] ?? -1) !== (int) ($sourceState['ino'] ?? -2)) {
                        return ['copied' => false, 'errors' => ['Source changed before the copy could start.']];
                    }
                    $inspectionBudget = [];
                    mcpInspectLocalCopyTree($sourcePath, $inspectionBudget);
                    $destinationParent = dirname($destDir);
                    $relativeParent = dirname(str_replace('\\', '/', $safeDest));
                    if ($relativeParent === '.') {
                        $relativeParent = '';
                    }
                    $createdParentDirectories = [];
                    $stagingPath = '';
                    $published = false;
                    try {
                        if (!mcpCreateEnsureDirectoryPath($pathBase, $relativeParent, $createdParentDirectories)) {
                            throw new RuntimeException('Could not create the local copy parent folder.');
                        }
                        if (!mcpCreateRecoverLocalCopyStages($destinationParent)) {
                            throw new RuntimeException('An interrupted local copy stage could not be safely recovered.');
                        }
                        $stagingPath = @tempnam($destinationParent, '.poff-copy-');
                        if (!is_string($stagingPath) || $stagingPath === '') {
                            throw new RuntimeException('Could not create a private local copy staging path.');
                        }
                        if (is_dir($sourcePath)) {
                            if (!@unlink($stagingPath) || !@mkdir($stagingPath, 0700)) {
                                throw new RuntimeException('Could not create a private local copy staging folder.');
                            }
                        }
                        $copyBudget = null;
                        mcpCopyRecursive($sourcePath, $stagingPath, $copyBudget);
                        $crashSeam = $GLOBALS['__poff_create_after_stage'] ?? null;
                        if (is_callable($crashSeam)) {
                            $crashSeam('after-local-copy-stage');
                        }
                        $details = ['copiedFrom' => $sourcePath];
                        if (is_dir($sourcePath)) {
                            $identityResult = mcpRegenerateCopiedWorkIds($sourcePath, $stagingPath);
                            if ($identityResult['errors'] !== []) {
                                throw new RuntimeException('Could not assign stable identities to copied Works.');
                            }
                            $details['reidentifiedWorks'] = $identityResult['count'];
                            if (!@chmod($stagingPath, 0755)) {
                                throw new RuntimeException('Could not publish the copied Work folder safely.');
                            }
                        } else {
                            $sourcePermissions = @fileperms($sourcePath);
                            if (is_int($sourcePermissions) && !@chmod($stagingPath, $sourcePermissions & 0777)) {
                                throw new RuntimeException('Could not preserve copied file permissions.');
                            }
                        }
                        if (!mcpCreateDestinationIsSafe($pathBase, $safeDest)
                            || file_exists($destDir) || is_link($destDir)
                            || !@rename($stagingPath, $destDir)) {
                            throw new RuntimeException('Could not publish the copied Work safely.');
                        }
                        $published = true;
                        return ['copied' => true, 'details' => $details, 'errors' => []];
                    } finally {
                        if (!$published && $stagingPath !== '') {
                            mcpRemoveLocalCopyTree($stagingPath);
                        }
                        if (!$published) {
                            mcpCreateRemoveEmptyDirectories($createdParentDirectories);
                        }
                    }
                });
                $copied = (bool) ($copyState['copied'] ?? false);
                $details = array_merge($details, is_array($copyState['details'] ?? null) ? $copyState['details'] : []);
                $errors = array_merge($errors, is_array($copyState['errors'] ?? null) ? $copyState['errors'] : []);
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
            $fetcher = $GLOBALS['__poff_create_url_fetcher'] ?? null;
            $response = is_callable($fetcher)
                ? $fetcher((string) $url)
                : Converter::httpRequestPinned(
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
            } else {
                $targetFile = $destDir . DIRECTORY_SEPARATOR . $fname;
                try {
                    $downloadState = PoffConfig::withNodeMutationLock($rootDir, static function () use (
                        $pathBase,
                        $safeDest,
                        $destDir,
                        $targetFile,
                        $response
                    ): bool {
                        if (!mcpCreateRecoverPendingDownloadJournals($pathBase, $safeDest)
                            || !mcpCreateDestinationIsSafe($pathBase, $safeDest)
                            || file_exists($destDir)
                            || is_link($destDir)) {
                            return false;
                        }
                        return mcpCreatePublishDownloadedWork(
                            $pathBase,
                            $safeDest,
                            $targetFile,
                            (string) ($response['body'] ?? '')
                        );
                    });
                } catch (RuntimeException $error) {
                    $downloadState = false;
                }
                if (!$downloadState) {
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
            try {
                $created = PoffConfig::withNodeMutationLock($rootDir, static function () use (
                    $pathBase,
                    $safeDest,
                    $destDir
                ): bool {
                    if (!mcpCreateDestinationIsSafe($pathBase, $safeDest)) {
                        return false;
                    }
                    if (file_exists($destDir) || is_link($destDir)) {
                        return false;
                    }
                    $relativeParent = dirname(str_replace('\\', '/', $safeDest));
                    if ($relativeParent === '.') {
                        $relativeParent = '';
                    }
                    $createdParentDirectories = [];
                    $createdTarget = false;
                    try {
                        if (!mcpCreateEnsureDirectoryPath($pathBase, $relativeParent, $createdParentDirectories)) {
                            return false;
                        }
                        if (!mcpCreateDestinationIsSafe($pathBase, $safeDest)) {
                            return false;
                        }
                        $createdTarget = mcpCreateMakeDirectory($destDir, 0755);
                        return $createdTarget;
                    } finally {
                        if (!$createdTarget) {
                            mcpCreateRemoveEmptyDirectories($createdParentDirectories);
                        }
                    }
                });
            } catch (RuntimeException $error) {
                $errors[] = 'Could not lock Node destination for creation.';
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
