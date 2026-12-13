<?php
declare(strict_types=1);

/** Recover interrupted Converter output publication before the next Node mutation. */
final class PoffGeneratedWorkRecovery
{
    private const JOURNAL_NAME = '.poff-generated-work-recovery.json';
    private const MAX_JOURNAL_BYTES = 33554432;

    public static function begin(string $nodeRoot, array $journal): bool
    {
        if (!self::validJournal($journal) || ($journal['phase'] ?? '') !== 'prepared') {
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
        return self::writeJournal($directory, $path, $journal);
    }

    public static function markCommitted(string $nodeRoot, string $transactionId): bool
    {
        $directory = self::privateDirectory($nodeRoot, false);
        if ($directory === null) {
            return false;
        }
        $path = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        $journal = self::readJournal($path);
        if (!is_array($journal) || !hash_equals((string) ($journal['transactionId'] ?? ''), $transactionId)) {
            return false;
        }
        $journal['phase'] = 'committed';
        return self::writeJournal($directory, $path, $journal);
    }

    public static function remove(string $nodeRoot, string $transactionId): bool
    {
        $directory = self::privateDirectory($nodeRoot, false);
        if ($directory === null) {
            return false;
        }
        $path = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        if (!file_exists($path) && !is_link($path)) {
            return true;
        }
        $journal = self::readJournal($path);
        return is_array($journal)
            && hash_equals((string) ($journal['transactionId'] ?? ''), $transactionId)
            && !is_link($path)
            && @unlink($path);
    }

    public static function recover(string $nodeRoot): bool
    {
        $directory = self::privateDirectory($nodeRoot, false);
        if ($directory === null) {
            return !is_link(rtrim($nodeRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.works');
        }
        $path = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        if (!file_exists($path) && !is_link($path)) {
            return true;
        }
        $journal = self::readJournal($path);
        if (!is_array($journal) || !self::validJournal($journal)) {
            return false;
        }
        $root = realpath($nodeRoot);
        $parent = is_string($root) ? self::resolveParent($root, $journal['parentPath']) : null;
        if ($parent === null || !self::parentIdentityMatches($parent, $journal)) {
            return false;
        }

        if (($journal['phase'] ?? '') === 'committed') {
            if (!self::committedStateMatches($parent, $journal)) {
                return false;
            }
        } else {
            if (!self::restoreFileConfig($parent, $journal)
                || !self::restoreFolderTree($parent, $journal)
                || !self::restoreOutput($parent, $journal)) {
                return false;
            }
        }

        if (!self::removeStageAndBackup($parent, $journal)) {
            return false;
        }
        return !is_link($path) && @unlink($path);
    }

    private static function privateDirectory(string $nodeRoot, bool $create): ?string
    {
        $root = realpath($nodeRoot);
        if (!is_string($root) || $root === '') {
            return null;
        }
        $directory = $root . DIRECTORY_SEPARATOR . '.works';
        if (is_link($directory)) {
            return null;
        }
        if (!is_dir($directory)) {
            if (!$create || (!@mkdir($directory, 0755, true) && !is_dir($directory))) {
                return null;
            }
        }
        $resolved = realpath($directory);
        return is_string($resolved) && $resolved !== '' && is_dir($resolved) ? $resolved : null;
    }

    private static function writeJournal(string $directory, string $path, array $journal): bool
    {
        $json = json_encode($journal, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || strlen($json) > self::MAX_JOURNAL_BYTES || is_link($path)) {
            return false;
        }
        $temporary = @tempnam($directory, '.poff-generated-journal-');
        if (!is_string($temporary) || $temporary === '') {
            return false;
        }
        $written = @file_put_contents($temporary, $json, LOCK_EX);
        $ok = $written === strlen($json)
            && @chmod($temporary, 0600)
            && @rename($temporary, $path);
        if (!$ok) {
            @unlink($temporary);
        }
        return $ok;
    }

    private static function readJournal(string $path): ?array
    {
        if (is_link($path)) {
            return null;
        }
        try {
            $json = PoffConfig::readBoundedRegularFileContents($path, self::MAX_JOURNAL_BYTES, true);
        } catch (LengthException) {
            return null;
        }
        $journal = is_string($json) && $json !== ''
            ? json_decode($json, true)
            : null;
        return is_array($journal) ? $journal : null;
    }

    private static function validJournal(mixed $journal): bool
    {
        if (!is_array($journal)
            || ($journal['schemaVersion'] ?? null) !== 1
            || !in_array($journal['phase'] ?? null, ['prepared', 'committed'], true)
            || !is_string($journal['transactionId'] ?? null)
            || preg_match('/^[a-f0-9]{32}$/D', $journal['transactionId']) !== 1
            || !is_string($journal['parentPath'] ?? null)
            || !self::validRelativePath($journal['parentPath'], true)
            || !self::validIdentity($journal['parentWorkId'] ?? null)
            || !self::validOptionalIdentity($journal['sourceWorkId'] ?? null)
            || !self::validStatPair($journal['sourceDevice'] ?? null, $journal['sourceInode'] ?? null)
            || !self::validSegment($journal['sourceName'] ?? null)
            || !self::validSegment($journal['targetName'] ?? null)
            || !in_array($journal['operation'] ?? null, ['create', 'replace'], true)
            || !self::validSegment($journal['stageName'] ?? null)
            || !str_starts_with($journal['stageName'], '.poff-generated-stage-')
            || !self::validStatPair($journal['stageDevice'] ?? null, $journal['stageInode'] ?? null)
            || !is_array($journal['newEntry'] ?? null)
            || (string) ($journal['newEntry']['name'] ?? '') !== $journal['targetName']
            || !is_array($journal['targetEntriesBefore'] ?? null)
            || !is_array($journal['sourceVisibilityBefore'] ?? null)
            || !in_array($journal['visibilityMode'] ?? null, ['preserve', 'converted-only', 'originals-only', 'both'], true)
            || !array_key_exists('fileConfigBefore', $journal)
            || (!is_array($journal['fileConfigBefore']) && $journal['fileConfigBefore'] !== null)) {
            return false;
        }
        if (($journal['operation'] ?? '') === 'replace') {
            if (!self::validSegment($journal['backupName'] ?? null)
                || !str_starts_with($journal['backupName'], '.poff-generated-backup-')
                || !self::validStatPair($journal['originalDevice'] ?? null, $journal['originalInode'] ?? null)) {
                return false;
            }
        } elseif (($journal['backupName'] ?? null) !== null) {
            return false;
        }
        foreach ($journal['targetEntriesBefore'] as $entry) {
            if (!is_array($entry) || !is_int($entry['index'] ?? null) || !is_array($entry['item'] ?? null)) {
                return false;
            }
        }
        return true;
    }

    private static function parentIdentityMatches(string $parent, array $journal): bool
    {
        $stored = PoffConfig::readStoredConfigFile(PoffConfig::configPath($parent));
        if (!is_array($stored) || !hash_equals($journal['parentWorkId'], (string) ($stored['id'] ?? ''))) {
            return false;
        }
        $source = $parent . DIRECTORY_SEPARATOR . $journal['sourceName'];
        $sourceStat = @lstat($source);
        if (!is_array($sourceStat) || (($sourceStat['mode'] ?? 0) & 0170000) !== 0100000) {
            return false;
        }
        if ((int) ($sourceStat['dev'] ?? -1) !== (int) $journal['sourceDevice']
            || (int) ($sourceStat['ino'] ?? -1) !== (int) $journal['sourceInode']) {
            return false;
        }
        if ($journal['sourceWorkId'] !== '') {
            $sourceConfig = PoffConfig::readStoredConfigFile(PoffConfig::fileConfigPath($parent, $journal['sourceName']));
            return is_array($sourceConfig) && hash_equals($journal['sourceWorkId'], (string) ($sourceConfig['id'] ?? ''));
        }
        return true;
    }

    private static function committedStateMatches(string $parent, array $journal): bool
    {
        $target = $parent . DIRECTORY_SEPARATOR . $journal['targetName'];
        $targetStat = @lstat($target);
        if (!is_array($targetStat)
            || (($targetStat['mode'] ?? 0) & 0170000) !== 0100000
            || (int) ($targetStat['dev'] ?? -1) !== (int) $journal['stageDevice']
            || (int) ($targetStat['ino'] ?? -1) !== (int) $journal['stageInode']) {
            return false;
        }
        $fileConfig = PoffConfig::readStoredConfigFile(PoffConfig::fileConfigPath($parent, $journal['targetName']));
        if (!self::matchesGeneratedConfig($fileConfig, $journal)) {
            return false;
        }
        $folder = PoffConfig::readStoredConfigFile(PoffConfig::configPath($parent));
        foreach (is_array($folder['tree'] ?? null) ? $folder['tree'] : [] as $item) {
            if (is_array($item) && self::matchesGeneratedEntry($item, $journal)) {
                return true;
            }
        }
        return false;
    }

    private static function restoreFileConfig(string $parent, array $journal): bool
    {
        $metadataDirectory = $parent . DIRECTORY_SEPARATOR . '.works';
        $path = PoffConfig::fileConfigPath($parent, $journal['targetName']);
        if (is_link($metadataDirectory) || is_link($path)) {
            return false;
        }
        $current = null;
        try {
            $current = PoffConfig::readStoredConfigFile($path);
        } catch (LengthException) {
            return false;
        }
        $before = $journal['fileConfigBefore'];
        if (is_array($before)) {
            if (self::sameJsonValue($current, $before)) {
                return true;
            }
            if (!self::matchesGeneratedConfig($current, $journal)) {
                return false;
            }
            return PoffConfig::writeMetadataJsonAtomically($path, $before);
        }
        if (!is_array($current)) {
            return true;
        }
        return self::matchesGeneratedConfig($current, $journal) && @unlink($path);
    }

    private static function restoreFolderTree(string $parent, array $journal): bool
    {
        $newEntry = $journal['newEntry'];
        $targetName = $journal['targetName'];
        $sourceName = $journal['sourceName'];
        $beforeTargetEntries = $journal['targetEntriesBefore'];
        $visibilityBefore = $journal['sourceVisibilityBefore'];
        $expectedSourceVisible = match ($journal['visibilityMode']) {
            'converted-only' => false,
            'originals-only', 'both' => true,
            default => ($visibilityBefore['hasValue'] ?? false) ? ($visibilityBefore['value'] ?? null) : null,
        };
        $stored = PoffConfig::readStoredConfigFile(PoffConfig::configPath($parent));
        $storedTree = is_array($stored['tree'] ?? null) ? $stored['tree'] : [];
        $storedTargetEntries = [];
        $storedSourceVisibility = ['found' => false, 'hasValue' => false, 'value' => null];
        foreach ($storedTree as $index => $item) {
            if (!is_array($item)) {
                continue;
            }
            if ((string) ($item['name'] ?? '') === $targetName) {
                $storedTargetEntries[] = ['index' => $index, 'item' => $item];
            }
            if ((string) ($item['name'] ?? '') === $sourceName && !$storedSourceVisibility['found']) {
                $storedSourceVisibility = [
                    'found' => true,
                    'hasValue' => array_key_exists('visible', $item),
                    'value' => $item['visible'] ?? null,
                ];
            }
        }
        $sourceIsBefore = self::sameJsonValue($storedSourceVisibility, $visibilityBefore);
        if (self::sameJsonValue($storedTargetEntries, $beforeTargetEntries) && $sourceIsBefore) {
            return true;
        }
        $result = PoffConfig::updateFolderConfig($parent, static function (array $config) use (
            $journal,
            $newEntry,
            $targetName,
            $sourceName,
            $beforeTargetEntries,
            $visibilityBefore,
            $expectedSourceVisible
        ): array {
            if (!hash_equals($journal['parentWorkId'], (string) ($config['id'] ?? ''))) {
                return ['config' => $config, 'error' => 'Generated Work recovery Parentfolder identity changed.'];
            }
            $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
            $currentTargetEntries = [];
            foreach ($tree as $index => $item) {
                if (is_array($item) && (string) ($item['name'] ?? '') === $targetName) {
                    $currentTargetEntries[] = ['index' => $index, 'item' => $item];
                }
            }
            $targetIsBefore = self::sameJsonValue($currentTargetEntries, $beforeTargetEntries);
            $targetIsNew = count($currentTargetEntries) === 1
                && self::matchesGeneratedEntry($currentTargetEntries[0]['item'], $journal);
            if (!$targetIsBefore && !$targetIsNew) {
                return ['config' => $config, 'error' => 'Generated Work recovery found an ambiguous Parentfolder entry.'];
            }

            $sourceIndex = null;
            foreach ($tree as $index => $item) {
                if (is_array($item) && (string) ($item['name'] ?? '') === $sourceName) {
                    $sourceIndex = $index;
                    break;
                }
            }
            if (($visibilityBefore['found'] ?? false) === true) {
                if (!is_int($sourceIndex)) {
                    return ['config' => $config, 'error' => 'Generated Work recovery source tree entry disappeared.'];
                }
                $currentHasVisible = array_key_exists('visible', $tree[$sourceIndex]);
                $currentVisible = $tree[$sourceIndex]['visible'] ?? null;
                $isBefore = $currentHasVisible === (bool) ($visibilityBefore['hasValue'] ?? false)
                    && (!$currentHasVisible || $currentVisible === ($visibilityBefore['value'] ?? null));
                $isAfter = $journal['visibilityMode'] === 'preserve'
                    ? $isBefore
                    : ($currentHasVisible && $currentVisible === $expectedSourceVisible);
                if (!$isBefore && !$isAfter) {
                    return ['config' => $config, 'error' => 'Generated Work recovery found changed source visibility.'];
                }
                if ($isAfter && !$isBefore) {
                    if ($visibilityBefore['hasValue']) {
                        $tree[$sourceIndex]['visible'] = $visibilityBefore['value'];
                    } else {
                        unset($tree[$sourceIndex]['visible']);
                    }
                }
            }

            if ($targetIsNew) {
                $tree = array_values(array_filter($tree, static fn(mixed $item): bool =>
                    !is_array($item)
                    || (string) ($item['name'] ?? '') !== $targetName
                    || !self::matchesGeneratedEntry($item, $journal)
                ));
                foreach ($beforeTargetEntries as $previous) {
                    $index = max(0, min((int) $previous['index'], count($tree)));
                    array_splice($tree, $index, 0, [$previous['item']]);
                }
            }
            $config['tree'] = $tree;
            $config['treeHash'] = hash('sha256', json_encode($tree));
            $config['updatedAt'] = date('c');
            return ['config' => $config, 'error' => null];
        });
        return is_array($result) && ($result['error'] ?? null) === null;
    }

    private static function restoreOutput(string $parent, array $journal): bool
    {
        $target = $parent . DIRECTORY_SEPARATOR . $journal['targetName'];
        $metadataDirectory = $parent . DIRECTORY_SEPARATOR . '.works';
        if (is_link($target) || is_link($metadataDirectory)) {
            return false;
        }
        $targetStat = (file_exists($target) ? @lstat($target) : false);
        $stage = $metadataDirectory . DIRECTORY_SEPARATOR . $journal['stageName'];
        $stageStat = (file_exists($stage) ? @lstat($stage) : false);
        $isNewTarget = is_array($targetStat)
            && (int) ($targetStat['dev'] ?? -1) === (int) $journal['stageDevice']
            && (int) ($targetStat['ino'] ?? -1) === (int) $journal['stageInode'];
        $isOldTarget = ($journal['operation'] ?? '') === 'replace'
            && is_array($targetStat)
            && (int) ($targetStat['dev'] ?? -1) === (int) $journal['originalDevice']
            && (int) ($targetStat['ino'] ?? -1) === (int) $journal['originalInode'];
        if (is_array($targetStat) && !$isNewTarget && !$isOldTarget) {
            return false;
        }
        if (($journal['operation'] ?? '') === 'replace' && !$isNewTarget && !$isOldTarget) {
            return false;
        }
        if ($isNewTarget) {
            if (($journal['operation'] ?? '') === 'replace') {
                $backup = $metadataDirectory . DIRECTORY_SEPARATOR . $journal['backupName'];
                $backupStat = file_exists($backup) && !is_link($backup) ? @lstat($backup) : false;
                if (!is_array($backupStat)
                    || (int) ($backupStat['dev'] ?? -1) !== (int) $journal['originalDevice']
                    || (int) ($backupStat['ino'] ?? -1) !== (int) $journal['originalInode']) {
                    return false;
                }
                if (!@rename($backup, $target)) {
                    return false;
                }
            } elseif (!@unlink($target)) {
                return false;
            }
        }
        if (is_array($stageStat)) {
            if ((int) ($stageStat['dev'] ?? -1) !== (int) $journal['stageDevice']
                || (int) ($stageStat['ino'] ?? -1) !== (int) $journal['stageInode']
                || !@unlink($stage)) {
                return false;
            }
        }
        return true;
    }

    private static function removeStageAndBackup(string $parent, array $journal): bool
    {
        $directory = $parent . DIRECTORY_SEPARATOR . '.works';
        if (is_link($directory)) {
            return false;
        }
        $stage = $directory . DIRECTORY_SEPARATOR . $journal['stageName'];
        if (file_exists($stage) || is_link($stage)) {
            $stat = !is_link($stage) ? @lstat($stage) : false;
            if (!is_array($stat)
                || (int) ($stat['dev'] ?? -1) !== (int) $journal['stageDevice']
                || (int) ($stat['ino'] ?? -1) !== (int) $journal['stageInode']
                || !@unlink($stage)) {
                return false;
            }
        }
        if (($journal['operation'] ?? '') === 'replace') {
            $backup = $directory . DIRECTORY_SEPARATOR . $journal['backupName'];
            if (file_exists($backup) || is_link($backup)) {
                $stat = !is_link($backup) ? @lstat($backup) : false;
                if (!is_array($stat)
                    || (int) ($stat['dev'] ?? -1) !== (int) $journal['originalDevice']
                    || (int) ($stat['ino'] ?? -1) !== (int) $journal['originalInode']
                    || !@unlink($backup)) {
                    return false;
                }
            }
        }
        return true;
    }

    private static function matchesGeneratedConfig(?array $config, array $journal): bool
    {
        if (!is_array($config) || !self::validIdentity($config['id'] ?? null)) {
            return false;
        }
        foreach ($journal['newEntry'] as $key => $value) {
            if (!array_key_exists($key, $config) || !self::sameJsonValue($config[$key], $value)) {
                return false;
            }
        }
        return true;
    }

    private static function matchesGeneratedEntry(array $item, array $journal): bool
    {
        $expected = $journal['newEntry'];
        foreach ($expected as $key => $value) {
            if (!array_key_exists($key, $item) || !self::sameJsonValue($item[$key], $value)) {
                return false;
            }
        }
        foreach (array_diff(array_keys($item), array_keys($expected)) as $key) {
            if (!in_array($key, ['slug', 'path', 'modifiedAt'], true)) {
                return false;
            }
        }
        return true;
    }

    private static function sameJsonValue(mixed $left, mixed $right): bool
    {
        return json_encode($left, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            === json_encode($right, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function resolveParent(string $root, string $relative): ?string
    {
        $path = $root;
        foreach ($relative === '' ? [] : explode('/', $relative) as $segment) {
            if (!self::validSegment($segment)) {
                return null;
            }
            $path .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($path) || !is_dir($path)) {
                return null;
            }
        }
        $resolved = realpath($path);
        return is_string($resolved) && ($resolved === $root
            || str_starts_with($resolved, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) ? $resolved : null;
    }

    private static function validRelativePath(string $path, bool $allowEmpty = false): bool
    {
        if ($path === '') {
            return $allowEmpty;
        }
        foreach (explode('/', $path) as $segment) {
            if (!self::validSegment($segment)) {
                return false;
            }
        }
        return true;
    }

    private static function validSegment(mixed $segment): bool
    {
        return is_string($segment) && $segment !== '' && $segment !== '.' && $segment !== '..'
            && !str_contains($segment, '/') && !str_contains($segment, "\\") && !str_contains($segment, "\0");
    }

    private static function validIdentity(mixed $identity): bool
    {
        return PoffConfig::isNormalizedWorkId($identity);
    }

    private static function validOptionalIdentity(mixed $identity): bool
    {
        return is_string($identity) && ($identity === '' || self::validIdentity($identity));
    }

    private static function validStatPair(mixed $device, mixed $inode): bool
    {
        return is_int($device) && $device >= 0 && is_int($inode) && $inode > 0;
    }
}
