<?php

/** Recover interrupted filesystem operations before the next locked Node mutation. */
final class PoffNodeMutationRecovery
{
    private const JOURNAL_NAME = '.poff-move-recovery.json';
    private const MAX_JOURNAL_BYTES = 16777216;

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
        return self::writeJsonAtomically($path, $journal, 0600);
    }

    public static function remove(string $nodeRoot): bool
    {
        $directory = self::privateDirectory($nodeRoot, false);
        if ($directory === null) {
            return false;
        }
        $path = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        if (!file_exists($path) && !is_link($path)) {
            return true;
        }
        return !is_link($path) && @unlink($path);
    }

    public static function recover(string $nodeRoot): bool
    {
        $directory = self::privateDirectory($nodeRoot, false);
        if ($directory === null) {
            return !is_dir(rtrim($nodeRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.works')
                && !is_link(rtrim($nodeRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.works');
        }
        $journalPath = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        if (!file_exists($journalPath) && !is_link($journalPath)) {
            return true;
        }
        if (is_link($journalPath)) {
            return false;
        }
        try {
            $json = PoffConfig::readBoundedRegularFileContents(
                $journalPath,
                self::MAX_JOURNAL_BYTES,
                true
            );
        } catch (LengthException) {
            return false;
        }
        $journal = is_string($json) && $json !== ''
            ? json_decode($json, true)
            : null;
        if (!self::validJournal($journal)) {
            return false;
        }

        $resolvedRoot = realpath($nodeRoot);
        if (!is_string($resolvedRoot) || $resolvedRoot === '') {
            return false;
        }
        $sourceParent = self::resolveRelativeDirectory($resolvedRoot, $journal['sourceParent']);
        $destinationParent = self::resolveRelativeDirectory($resolvedRoot, $journal['destinationParent']);
        if ($sourceParent === null || $destinationParent === null) {
            return false;
        }
        $storedSourceParentConfig = PoffConfig::read($sourceParent);
        $storedDestinationParentConfig = $journal['sourceParent'] === $journal['destinationParent']
            ? $storedSourceParentConfig
            : PoffConfig::read($destinationParent);
        if (!is_array($storedSourceParentConfig)
            || !is_array($storedDestinationParentConfig)
            || !hash_equals($journal['sourceParentId'], (string) ($storedSourceParentConfig['id'] ?? ''))
            || !hash_equals($journal['destinationParentId'], (string) ($storedDestinationParentConfig['id'] ?? ''))) {
            return false;
        }

        $recoveryMoves = [];
        foreach ($journal['resources'] as $resource) {
            $source = self::resolveRelativePath($resolvedRoot, $resource['from']);
            $destination = self::resolveRelativePath($resolvedRoot, $resource['to']);
            if ($source === null || $destination === null) {
                return false;
            }
            $sourceExists = file_exists($source) || is_link($source);
            $destinationExists = file_exists($destination) || is_link($destination);
            $sourceStat = $sourceExists ? @lstat($source) : false;
            $destinationStat = $destinationExists ? @lstat($destination) : false;
            $sourceMatches = is_array($sourceStat)
                && (int) ($sourceStat['dev'] ?? -1) === $resource['device']
                && (int) ($sourceStat['ino'] ?? -1) === $resource['inode'];
            $destinationMatches = is_array($destinationStat)
                && (int) ($destinationStat['dev'] ?? -1) === $resource['device']
                && (int) ($destinationStat['ino'] ?? -1) === $resource['inode'];
            if (($destinationExists && !$destinationMatches) || $sourceMatches === $destinationMatches) {
                return false;
            }
            $current = $sourceMatches ? $source : $destination;
            if (is_dir($current) && PoffFilesystemPathPolicy::containsNodeBoundaryBelow($current)) {
                return false;
            }
            if ($sourceMatches) {
                $recoveryMoves[] = [$source, $destination];
            }
        }

        $workPath = self::resolveRelativePath($resolvedRoot, $journal['workConfigPath']);
        if ($workPath === null) {
            return false;
        }
        $sourceParentConfig = PoffConfig::ensure($sourceParent);
        $destinationParentConfig = $journal['sourceParent'] === $journal['destinationParent']
            ? $sourceParentConfig
            : PoffConfig::ensure($destinationParent);
        if (!hash_equals($journal['sourceParentId'], (string) ($sourceParentConfig['id'] ?? ''))
            || !hash_equals($journal['destinationParentId'], (string) ($destinationParentConfig['id'] ?? ''))) {
            return false;
        }
        foreach ($recoveryMoves as [$source, $destination]) {
            if (!@rename($source, $destination)) {
                return false;
            }
        }

        if (!self::writeJsonAtomically($workPath, $journal['workConfig'], 0644)) {
            return false;
        }
        if ($journal['sourceParent'] === $journal['destinationParent']) {
            if (!self::reconcileParentTree(
                $sourceParent,
                $journal['sourceName'],
                $journal['destinationName'],
                $journal['sourceName'],
                $journal['sourceTreeEntry']
            )) {
                return false;
            }
        } else {
            if (!self::reconcileParentTree($sourceParent, $journal['sourceName'], '', $journal['sourceName'], null)
                || !self::reconcileParentTree(
                    $destinationParent,
                    '',
                    $journal['destinationName'],
                    $journal['sourceName'],
                    $journal['sourceTreeEntry']
                )) {
                return false;
            }
        }

        return self::remove($resolvedRoot);
    }

    private static function validJournal(mixed $journal): bool
    {
        if (!is_array($journal)
            || ($journal['schemaVersion'] ?? null) !== 1
            || !PoffConfig::isNormalizedWorkId($journal['workId'] ?? null)
            || !in_array($journal['type'] ?? null, ['file', 'folder'], true)
            || !is_string($journal['sourceParent'] ?? null)
            || !is_string($journal['destinationParent'] ?? null)
            || !is_string($journal['sourceParentId'] ?? null)
            || !is_string($journal['destinationParentId'] ?? null)
            || !is_string($journal['sourceName'] ?? null)
            || !is_string($journal['destinationName'] ?? null)
            || !is_array($journal['sourceTreeEntry'] ?? null)
            || !is_array($journal['workConfig'] ?? null)
            || !is_string($journal['workConfigPath'] ?? null)
            || !is_array($journal['resources'] ?? null)
            || $journal['resources'] === []
            || count($journal['resources']) > 3
            || (string) ($journal['workConfig']['id'] ?? '') !== $journal['workId']) {
            return false;
        }
        foreach (['sourceParentId', 'destinationParentId'] as $parentIdKey) {
            if (!PoffConfig::isNormalizedWorkId($journal[$parentIdKey])) {
                return false;
            }
        }
        foreach (['sourceName', 'destinationName'] as $nameKey) {
            if (!self::validPathSegment($journal[$nameKey])) {
                return false;
            }
        }
        if ((string) ($journal['sourceTreeEntry']['name'] ?? '') !== $journal['sourceName']
            || (string) ($journal['sourceTreeEntry']['type'] ?? '') !== $journal['type']) {
            return false;
        }
        foreach (['sourceParent', 'destinationParent', 'workConfigPath'] as $pathKey) {
            if (!self::validRelativePath($journal[$pathKey], true)) {
                return false;
            }
        }
        $sourceWorkPath = self::joinRelative($journal['sourceParent'], $journal['sourceName']);
        $destinationWorkPath = self::joinRelative($journal['destinationParent'], $journal['destinationName']);
        if (!PoffFilesystemPathPolicy::allowsWorkMove(
            $sourceWorkPath, $journal['destinationParent'], $journal['destinationName'], $journal['type']
        )) {
            return false;
        }
        $expectedConfigPath = $journal['type'] === 'folder'
            ? $destinationWorkPath . '/poff.config.json'
            : self::joinRelative($journal['destinationParent'], '.works/' . $journal['destinationName'] . '.config.json');
        if ($journal['workConfigPath'] !== $expectedConfigPath
            || ($journal['type'] === 'folder'
                && (string) ($journal['workConfig']['folderName'] ?? '') !== $journal['destinationName'])
            || ($journal['type'] === 'file'
                && ((string) ($journal['workConfig']['name'] ?? '') !== $journal['destinationName']
                    || (string) ($journal['workConfig']['path'] ?? '') !== $journal['destinationName']))) {
            return false;
        }
        $allowedResources = $journal['type'] === 'folder'
            ? [$sourceWorkPath => $destinationWorkPath]
            : [
                $sourceWorkPath => $destinationWorkPath,
                self::joinRelative($journal['sourceParent'], '.works/' . $journal['sourceName'] . '.config.json')
                    => self::joinRelative($journal['destinationParent'], '.works/' . $journal['destinationName'] . '.config.json'),
                self::joinRelative($journal['sourceParent'], '.works/' . $journal['sourceName'] . '.layout')
                    => self::joinRelative($journal['destinationParent'], '.works/' . $journal['destinationName'] . '.layout'),
            ];
        $seenResources = [];
        foreach ($journal['resources'] as $resource) {
            if (!is_array($resource)
                || !is_string($resource['from'] ?? null)
                || !is_string($resource['to'] ?? null)
                || !self::validRelativePath($resource['from'])
                || !self::validRelativePath($resource['to'])
                || !is_int($resource['device'] ?? null)
                || !is_int($resource['inode'] ?? null)
                || $resource['device'] < 0
                || $resource['inode'] < 1) {
                return false;
            }
            if (($allowedResources[$resource['from']] ?? null) !== $resource['to']
                || isset($seenResources[$resource['from']])) {
                return false;
            }
            $seenResources[$resource['from']] = true;
        }
        return isset($seenResources[$sourceWorkPath]);
    }

    private static function validPathSegment(string $segment): bool
    {
        return $segment !== ''
            && $segment !== '.'
            && $segment !== '..'
            && !str_contains($segment, '/')
            && !str_contains($segment, "\\")
            && !str_contains($segment, "\0");
    }

    private static function joinRelative(string $parent, string $child): string
    {
        return $parent === '' ? $child : $parent . '/' . $child;
    }

    private static function validRelativePath(string $path, bool $allowEmpty = false): bool
    {
        if ($path === '') {
            return $allowEmpty;
        }
        if (str_starts_with($path, '/') || str_contains($path, "\\") || str_contains($path, "\0")) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }
        return true;
    }

    private static function resolveRelativeDirectory(string $root, string $relative): ?string
    {
        $path = $relative === '' ? $root : self::resolveRelativePath($root, $relative);
        if ($path === null || is_link($path) || !is_dir($path)) {
            return null;
        }
        $real = realpath($path);
        return is_string($real) && ($real === $root || str_starts_with($real, $root . DIRECTORY_SEPARATOR))
            ? $real
            : null;
    }

    private static function resolveRelativePath(string $root, string $relative): ?string
    {
        if (!self::validRelativePath($relative)) {
            return null;
        }
        if (PoffFilesystemPathPolicy::hasSymlinkComponent($root, $relative)
            || PoffFilesystemPathPolicy::crossesNodeBoundary($root, $relative)) {
            return null;
        }
        return $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    private static function reconcileParentTree(
        string $parent,
        string $removeName,
        string $addName,
        string $sourceName,
        ?array $sourceEntry
    ): bool {
        $result = PoffConfig::updateFolderConfig($parent, static function (array $config) use (
            $removeName,
            $addName,
            $sourceName,
            $sourceEntry
        ): array {
            $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
            if ($removeName !== '') {
                $tree = array_values(array_filter($tree, static fn(mixed $entry): bool =>
                    !is_array($entry) || (string) ($entry['name'] ?? '') !== $removeName
                ));
            }
            if ($addName !== '' && is_array($sourceEntry)) {
                $match = null;
                foreach ($tree as $index => $entry) {
                    if (is_array($entry) && (string) ($entry['name'] ?? '') === $addName) {
                        $match = $index;
                        break;
                    }
                }
                if ($match === null) {
                    return ['config' => $config, 'error' => 'Moved Work is missing from its parent tree.'];
                }
                foreach ($sourceEntry as $key => $value) {
                    if (!in_array($key, ['name', 'type', 'path', 'modifiedAt'], true)) {
                        $tree[$match][$key] = $value;
                    }
                }
                if ((string) ($sourceEntry['slug'] ?? '') === PoffConfig::slugify($sourceName)) {
                    $tree[$match]['slug'] = PoffConfig::slugify($addName);
                }
            }
            $config['tree'] = $tree;
            $config['treeHash'] = hash('sha256', json_encode($tree));
            $config['updatedAt'] = date('c');
            return ['config' => $config, 'error' => null];
        });
        return ($result['error'] ?? null) === null;
    }

    private static function privateDirectory(string $nodeRoot, bool $create): ?string
    {
        $root = realpath($nodeRoot);
        if (!is_string($root) || $root === '' || !is_dir($root)) {
            return null;
        }
        $directory = $root . DIRECTORY_SEPARATOR . '.works';
        if (!is_dir($directory) && !is_link($directory)) {
            if (!$create) {
                return null;
            }
            if (!@mkdir($directory, 0755) && !is_dir($directory)) {
                return null;
            }
        }
        if (is_link($directory) || !is_dir($directory) || PoffFilesystemPathPolicy::hasNodeBoundaryMarker($directory)) {
            return null;
        }
        if (!is_readable($directory) || !is_executable($directory)
            || ($create && !is_writable($directory))) {
            return null;
        }
        return $directory;
    }

    private static function writeJsonAtomically(string $path, array $value, int $permissions): bool
    {
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || strlen($json) > self::MAX_JOURNAL_BYTES) {
            return false;
        }
        try {
            $temporary = $path . '.tmp-' . bin2hex(random_bytes(8));
        } catch (Throwable) {
            return false;
        }
        $written = @file_put_contents($temporary, $json, LOCK_EX);
        if ($written !== strlen($json) || !@chmod($temporary, $permissions) || !@rename($temporary, $path)) {
            @unlink($temporary);
            return false;
        }
        return true;
    }
}
