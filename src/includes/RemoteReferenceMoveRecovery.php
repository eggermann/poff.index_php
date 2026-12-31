<?php

/** Recover a logical remote-reference move between local Parentfolders. */
final class PoffRemoteReferenceMoveRecovery
{
    private const JOURNAL_NAME = '.poff-reference-move.json';
    private const MAX_JOURNAL_BYTES = 8388608;

    public static function begin(string $nodeRoot, array $journal): bool
    {
        if (!self::validJournal($journal)) {
            return false;
        }
        $directory = self::privateDirectory($nodeRoot, true);
        if ($directory === null) {
            return false;
        }
        $path = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        if (file_exists($path) || is_link($path)) {
            return false;
        }
        return self::writeJournal($path, $journal);
    }

    public static function recover(string $nodeRoot): bool
    {
        $directory = self::privateDirectory($nodeRoot, false);
        if ($directory === null) {
            return !is_dir(rtrim($nodeRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.works')
                && !is_link(rtrim($nodeRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.works');
        }
        $path = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        if (!file_exists($path) && !is_link($path)) {
            return true;
        }
        if (is_link($path)) {
            return false;
        }

        try {
            $contents = PoffConfig::readBoundedRegularFileContents($path, self::MAX_JOURNAL_BYTES, true);
        } catch (LengthException) {
            return false;
        }
        $journal = is_string($contents) && $contents !== '' ? json_decode($contents, true) : null;
        if (!self::validJournal($journal)) {
            return false;
        }

        $root = realpath($nodeRoot);
        if (!is_string($root) || $root === '') {
            return false;
        }
        $sourceParent = self::resolveParent($root, $journal['sourceParent']);
        $destinationParent = self::resolveParent($root, $journal['destinationParent']);
        if ($sourceParent === null || $destinationParent === null) {
            return false;
        }
        // A local Work may have occupied either side while this move was interrupted.
        foreach (['source' => $sourceParent, 'destination' => $destinationParent] as $side => $parent) {
            $relative = $journal[$side . 'Entry']['path'];
            if (PoffFilesystemPathPolicy::hasSymlinkComponent($parent, $relative)
                || PoffFilesystemPathPolicy::crossesNodeBoundary($parent, $relative)
                || file_exists($parent . DIRECTORY_SEPARATOR . $relative)) {
                return false;
            }
        }
        $sourceConfig = PoffConfig::readStoredConfigFile(PoffConfig::configPath($sourceParent));
        $destinationConfig = $journal['sourceParent'] === $journal['destinationParent']
            ? $sourceConfig
            : PoffConfig::readStoredConfigFile(PoffConfig::configPath($destinationParent));
        if (!is_array($sourceConfig) || !is_array($destinationConfig)
            || !hash_equals($journal['sourceParentId'], (string) ($sourceConfig['id'] ?? ''))
            || !hash_equals($journal['destinationParentId'], (string) ($destinationConfig['id'] ?? ''))) {
            return false;
        }

        $sameParent = $journal['sourceParent'] === $journal['destinationParent'];
        if ($sameParent) {
            if (!self::reconcileSameParent($sourceParent, $journal)) {
                return false;
            }
        } else {
            $destinationMatches = self::exactEntryCount($destinationConfig, $journal['destinationEntry']);
            $sourceMatches = self::exactEntryCount($sourceConfig, $journal['sourceEntry']);
            if ($destinationMatches > 1 || $sourceMatches > 1) {
                return false;
            }
            $destinationContains = $destinationMatches === 1;
            $sourceContains = $sourceMatches === 1;
            if (!$destinationContains && !$sourceContains) {
                return false;
            }
            if (!$destinationContains && !self::addDestinationEntry($destinationParent, $journal)) {
                return false;
            }
            $afterDestination = PoffConfig::readStoredConfigFile(PoffConfig::configPath($destinationParent));
            if (!is_array($afterDestination)
                || !self::containsExactEntry($afterDestination, $journal['destinationEntry'])) {
                return false;
            }
            $afterDestinationCommit = $GLOBALS['__poff_reference_move_after_destination_commit'] ?? null;
            if (is_callable($afterDestinationCommit)) {
                $afterDestinationCommit($destinationParent);
            }
            if ($sourceContains && !self::removeSourceEntry($sourceParent, $journal)) {
                return false;
            }
            $afterSource = PoffConfig::readStoredConfigFile(PoffConfig::configPath($sourceParent));
            if (!is_array($afterSource) || self::containsExactEntry($afterSource, $journal['sourceEntry'])) {
                return false;
            }
        }

        return !is_link($path) && @unlink($path);
    }

    private static function reconcileSameParent(string $parent, array $journal): bool
    {
        $result = PoffConfig::updateFolderConfig($parent, static function (array $config) use ($journal): array {
            if (!hash_equals($journal['sourceParentId'], (string) ($config['id'] ?? ''))) {
                return ['config' => $config, 'error' => 'Reference Parentfolder identity changed.'];
            }
            $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
            $sourceIndex = self::exactEntryIndex($tree, $journal['sourceEntry']);
            $destinationIndex = self::exactEntryIndex($tree, $journal['destinationEntry']);
            if ($sourceIndex === null && $destinationIndex !== null) {
                return ['config' => $config, 'error' => null];
            }
            if ($sourceIndex === null || ($destinationIndex !== null && $destinationIndex !== $sourceIndex)
                || self::hasEntryCollision($tree, $journal['destinationEntry'], $sourceIndex)) {
                return ['config' => $config, 'error' => 'Reference changed or destination is occupied.'];
            }
            $tree[$sourceIndex] = $journal['destinationEntry'];
            $config['tree'] = array_values($tree);
            $config['treeHash'] = hash('sha256', json_encode($config['tree']));
            $config['updatedAt'] = date('c');
            return ['config' => $config, 'error' => null];
        });
        if (($result['error'] ?? null) !== null) {
            return false;
        }
        $config = PoffConfig::readStoredConfigFile(PoffConfig::configPath($parent));
        return is_array($config) && self::containsExactEntry($config, $journal['destinationEntry']);
    }

    private static function addDestinationEntry(string $parent, array $journal): bool
    {
        $result = PoffConfig::updateFolderConfig($parent, static function (array $config) use ($journal): array {
            if (!hash_equals($journal['destinationParentId'], (string) ($config['id'] ?? ''))) {
                return ['config' => $config, 'error' => 'Destination Parentfolder identity changed.'];
            }
            $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
            if (self::exactEntryIndex($tree, $journal['destinationEntry']) !== null) {
                return ['config' => $config, 'error' => null];
            }
            if (self::hasEntryCollision($tree, $journal['destinationEntry'])) {
                return ['config' => $config, 'error' => 'Reference destination is occupied.'];
            }
            $tree[] = $journal['destinationEntry'];
            $config['tree'] = array_values($tree);
            $config['treeHash'] = hash('sha256', json_encode($config['tree']));
            $config['updatedAt'] = date('c');
            return ['config' => $config, 'error' => null];
        });
        return ($result['error'] ?? null) === null;
    }

    private static function removeSourceEntry(string $parent, array $journal): bool
    {
        $result = PoffConfig::updateFolderConfig($parent, static function (array $config) use ($journal): array {
            if (!hash_equals($journal['sourceParentId'], (string) ($config['id'] ?? ''))) {
                return ['config' => $config, 'error' => 'Source Parentfolder identity changed.'];
            }
            $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
            $sourceIndex = self::exactEntryIndex($tree, $journal['sourceEntry']);
            if ($sourceIndex === null) {
                return ['config' => $config, 'error' => null];
            }
            array_splice($tree, $sourceIndex, 1);
            $config['tree'] = array_values($tree);
            $config['treeHash'] = hash('sha256', json_encode($config['tree']));
            $config['updatedAt'] = date('c');
            return ['config' => $config, 'error' => null];
        });
        return ($result['error'] ?? null) === null;
    }

    private static function containsExactEntry(array $config, array $expected): bool
    {
        return self::exactEntryCount($config, $expected) === 1;
    }

    private static function exactEntryCount(array $config, array $expected): int
    {
        $count = 0;
        foreach (is_array($config['tree'] ?? null) ? $config['tree'] : [] as $entry) {
            if ($entry === $expected) {
                $count++;
            }
        }
        return $count;
    }

    private static function exactEntryIndex(array $tree, array $expected): ?int
    {
        $match = null;
        foreach ($tree as $index => $entry) {
            if ($entry !== $expected) {
                continue;
            }
            if ($match !== null) {
                return null;
            }
            $match = (int) $index;
        }
        return $match;
    }

    private static function hasEntryCollision(array $tree, array $expected, ?int $ignoredIndex = null): bool
    {
        $expectedName = (string) ($expected['name'] ?? '');
        $expectedPath = trim(str_replace('\\', '/', (string) ($expected['path'] ?? $expectedName)), '/');
        foreach ($tree as $index => $entry) {
            if (!is_array($entry) || ($ignoredIndex !== null && (int) $index === $ignoredIndex)) {
                continue;
            }
            $name = trim((string) ($entry['name'] ?? ''));
            $path = trim(str_replace('\\', '/', (string) ($entry['path'] ?? $name)), '/');
            if ($name === $expectedName || $path === $expectedPath) {
                return true;
            }
        }
        return false;
    }

    private static function validJournal(mixed $journal): bool
    {
        if (!is_array($journal)
            || ($journal['schemaVersion'] ?? null) !== 1
            || !is_string($journal['sourceParent'] ?? null)
            || !is_string($journal['destinationParent'] ?? null)
            || !self::validRelativePath($journal['sourceParent'], true)
            || !self::validRelativePath($journal['destinationParent'], true)
            || !self::validId($journal['sourceParentId'] ?? null)
            || !self::validId($journal['destinationParentId'] ?? null)
            || !is_array($journal['sourceEntry'] ?? null)
            || !is_array($journal['destinationEntry'] ?? null)) {
            return false;
        }
        $sourceName = $journal['sourceEntry']['name'] ?? null;
        $destinationName = $journal['destinationEntry']['name'] ?? null;
        $sourcePath = $journal['sourceEntry']['path'] ?? null;
        $destinationPath = $journal['destinationEntry']['path'] ?? null;
        return is_string($sourceName) && self::validSegment($sourceName)
            && is_string($destinationName) && self::validSegment($destinationName)
            && is_string($sourcePath) && self::validRelativePath($sourcePath)
            && is_string($destinationPath) && $destinationPath === $destinationName
            && PoffFilesystemPathPolicy::allowsWorkMove(
                $journal['sourceParent'] . '/' . $sourcePath, $journal['destinationParent'], $destinationName, 'remote-reference'
            )
            && self::isRemoteReference($journal['sourceEntry'])
            && self::isRemoteReference($journal['destinationEntry'])
            && self::sameRemoteIdentity($journal['sourceEntry'], $journal['destinationEntry']);
    }

    private static function isRemoteReference(array $entry): bool
    {
        $nodeId = PoffNodeIdentity::normalizeId($entry['remoteNodeId'] ?? null);
        $workId = PoffConfig::normalizeWorkId($entry['remoteWorkId'] ?? null);
        $hasWorkIdentity = $nodeId !== '' && $workId !== '';
        $hasNodeIdentity = $nodeId !== '' && ($entry['externalNode'] ?? false) === true;
        return $hasWorkIdentity || $hasNodeIdentity || ($entry['externalWork'] ?? false) === true;
    }

    private static function sameRemoteIdentity(array $source, array $destination): bool
    {
        foreach (['remoteNodeId', 'remoteWorkId', 'externalWork', 'externalNode'] as $key) {
            if (($source[$key] ?? null) !== ($destination[$key] ?? null)) {
                return false;
            }
        }
        return true;
    }

    private static function validId(mixed $value): bool
    {
        return PoffConfig::isNormalizedWorkId($value);
    }

    private static function validSegment(string $value): bool
    {
        return $value !== '' && $value !== '.' && $value !== '..'
            && !str_contains($value, '/') && !str_contains($value, '\\') && !str_contains($value, "\0");
    }

    private static function validRelativePath(string $value, bool $allowEmpty = false): bool
    {
        if ($value === '') {
            return $allowEmpty;
        }
        if (str_starts_with($value, '/') || str_contains($value, '\\') || str_contains($value, "\0")) {
            return false;
        }
        foreach (explode('/', $value) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }
        return true;
    }

    private static function resolveParent(string $root, string $relative): ?string
    {
        $path = $relative === '' ? $root : $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (PoffFilesystemPathPolicy::hasSymlinkComponent($root, $relative)
            || PoffFilesystemPathPolicy::crossesNodeBoundary($root, $relative)) {
            return null;
        }
        $resolved = realpath($path);
        return is_string($resolved) && is_dir($resolved)
            && ($resolved === $root || str_starts_with($resolved, $root . DIRECTORY_SEPARATOR))
            ? $resolved
            : null;
    }

    private static function privateDirectory(string $nodeRoot, bool $create): ?string
    {
        $root = realpath($nodeRoot);
        if (!is_string($root) || $root === '' || !is_dir($root)) {
            return null;
        }
        $directory = $root . DIRECTORY_SEPARATOR . '.works';
        if (!is_dir($directory) && !is_link($directory)) {
            if (!$create || !@mkdir($directory, 0755)) {
                return null;
            }
        }
        if (is_link($directory) || !is_dir($directory) || PoffFilesystemPathPolicy::hasNodeBoundaryMarker($directory)
            || !is_readable($directory) || !is_executable($directory)
            || ($create && !is_writable($directory))) {
            return null;
        }
        return $directory;
    }

    private static function writeJournal(string $path, array $journal): bool
    {
        $contents = json_encode($journal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($contents) || strlen($contents) > self::MAX_JOURNAL_BYTES || is_link($path)) {
            return false;
        }
        try {
            $temporary = $path . '.tmp-' . bin2hex(random_bytes(8));
        } catch (Throwable) {
            return false;
        }
        $written = @file_put_contents($temporary, $contents, LOCK_EX);
        if ($written !== strlen($contents) || !@chmod($temporary, 0600) || !@rename($temporary, $path)) {
            @unlink($temporary);
            return false;
        }
        return true;
    }
}
