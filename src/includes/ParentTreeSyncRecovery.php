<?php
declare(strict_types=1);

/** Retry identity-bound Parentfolder metadata synchronization after a saved Work commit. */
final class PoffParentTreeSyncRecovery
{
    private const JOURNAL_NAME = '.poff-parent-tree-sync.json';
    private const MAX_JOURNAL_BYTES = 2097152;
    private const MAX_CONFIG_BYTES = 8388608;
    private const MAX_TREE_ITEMS = 5000;

    /** Return null when no Parentfolder sync is needed, empty string on unsafe setup. */
    public static function begin(
        string $nodeRoot,
        string $subjectRelativePath,
        string $subjectType,
        string $subjectConfigPath,
        string $subjectWorkId,
        mixed $treeVisible,
        bool $applyVisibility
    ): ?string {
        $relativeSubject = self::cleanRelativePath($subjectRelativePath);
        if ($relativeSubject === null || $relativeSubject === '' || !in_array($subjectType, ['file', 'folder'], true)) {
            return null;
        }
        $root = realpath($nodeRoot);
        if (!is_string($root) || $root === '') {
            return '';
        }
        $subjectConfigRelative = self::relativeFilePath($root, $subjectConfigPath);
        $subjectState = $subjectConfigRelative !== null ? self::readConfigState($root, $subjectConfigRelative) : null;
        if (!is_array($subjectState) || !hash_equals($subjectWorkId, $subjectState['workId'])) {
            return '';
        }

        $parentRelative = dirname($relativeSubject);
        if ($parentRelative === '.' || $parentRelative === DIRECTORY_SEPARATOR) {
            $parentRelative = '';
        }
        $parentDir = $root;
        if ($parentRelative !== '') {
            $parentDir .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $parentRelative);
        }
        $parentDir = realpath($parentDir);
        if (!is_string($parentDir) || !self::insideRoot($root, $parentDir)) {
            return '';
        }
        $parentConfigPath = PoffConfig::configPath($parentDir);
        if (!is_file($parentConfigPath)) {
            return null;
        }
        try {
            $parentConfig = PoffConfig::readStoredConfigFile($parentConfigPath, self::MAX_CONFIG_BYTES);
        } catch (Throwable) {
            return '';
        }
        if (!is_array($parentConfig) || !is_string($parentConfig['id'] ?? null) || trim($parentConfig['id']) === '') {
            try {
                PoffConfig::ensure($parentDir, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES);
            } catch (Throwable) {
                return '';
            }
            try {
                $parentConfig = PoffConfig::readStoredConfigFile($parentConfigPath, self::MAX_CONFIG_BYTES);
            } catch (Throwable) {
                return '';
            }
        }
        $parentWorkId = is_array($parentConfig) ? trim((string) ($parentConfig['id'] ?? '')) : '';
        if (!is_array($parentConfig) || !self::validIdentity($parentWorkId)) {
            return '';
        }

        $parentConfigRelative = self::relativeFilePath($root, $parentConfigPath);
        if ($parentConfigRelative === null) {
            return '';
        }
        $treeKeys = [];
        foreach (is_array($parentConfig['tree'] ?? null) ? $parentConfig['tree'] : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = $item['path'] ?? $item['name'] ?? null;
            if (is_scalar($key)) {
                $treeKeys[] = trim((string) $key, "/\\");
            }
            if (count($treeKeys) > self::MAX_TREE_ITEMS) {
                return '';
            }
        }

        $visibleKeys = [];
        if ($applyVisibility) {
            if (!is_array($treeVisible) || count($treeVisible) > self::MAX_TREE_ITEMS) {
                return '';
            }
            foreach ($treeVisible as $key) {
                if (!is_scalar($key)) {
                    continue;
                }
                $visibleKeys[] = trim((string) $key, "/\\");
            }
        }

        try {
            $transactionId = bin2hex(random_bytes(16));
        } catch (Throwable) {
            return '';
        }
        $journal = [
            'schemaVersion' => 1,
            'transactionId' => $transactionId,
            'subjectPath' => $relativeSubject,
            'subjectType' => $subjectType,
            'subjectName' => basename($relativeSubject),
            'subjectConfigPath' => $subjectConfigRelative,
            'subjectWorkId' => $subjectWorkId,
            'beforeSubjectHash' => $subjectState['hash'],
            'expectedSubjectHash' => null,
            'parentConfigPath' => $parentConfigRelative,
            'parentWorkId' => $parentWorkId,
            'parentRelativePath' => $parentRelative,
            'treeKeys' => array_values(array_unique($treeKeys)),
            'applyVisibility' => $applyVisibility,
            'visibleKeys' => array_values(array_unique($visibleKeys)),
        ];
        $encoded = json_encode($journal, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_JOURNAL_BYTES) {
            return '';
        }
        $directory = self::privateDirectory($root, true);
        if ($directory === null) {
            return '';
        }
        $path = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        if (file_exists($path) || is_link($path) || !self::writeJournal($directory, $path, $encoded)) {
            return '';
        }
        return $transactionId;
    }

    public static function markCommitting(string $nodeRoot, string $transactionId, string $subjectConfigPath, array $updatedConfig): bool
    {
        $root = realpath($nodeRoot);
        $directory = is_string($root) ? self::privateDirectory($root, false) : null;
        $path = $directory !== null ? $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME : '';
        $journal = $path !== '' ? self::readJournal($path) : null;
        $relativePath = is_string($root) ? self::relativeFilePath($root, $subjectConfigPath) : null;
        $encoded = json_encode($updatedConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_array($journal) || !self::validJournal($journal)
            || !hash_equals($journal['transactionId'], $transactionId)
            || $relativePath === null || $relativePath !== $journal['subjectConfigPath']
            || !hash_equals($journal['subjectWorkId'], (string) ($updatedConfig['id'] ?? ''))
            || !is_string($encoded) || strlen($encoded) > self::MAX_CONFIG_BYTES) {
            return false;
        }
        $journal['expectedSubjectHash'] = hash('sha256', $encoded);
        $next = json_encode($journal, JSON_UNESCAPED_SLASHES);
        return is_string($next) && strlen($next) <= self::MAX_JOURNAL_BYTES
            && self::writeJournal($directory, $path, $next);
    }

    public static function recover(string $nodeRoot): bool
    {
        $root = realpath($nodeRoot);
        if (!is_string($root) || $root === '') {
            return false;
        }
        $directory = self::privateDirectory($root, false);
        if ($directory === null) {
            $worksDirectory = $root . DIRECTORY_SEPARATOR . '.works';
            return !file_exists($worksDirectory) && !is_link($worksDirectory);
        }
        $path = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        if (!file_exists($path) && !is_link($path)) {
            return true;
        }
        $journal = self::readJournal($path);
        if (!is_array($journal) || !self::validJournal($journal)) {
            return false;
        }
        $subject = self::readConfigState($root, $journal['subjectConfigPath']);
        if (!is_array($subject) || !hash_equals($journal['subjectWorkId'], $subject['workId'])) {
            return false;
        }
        if (hash_equals($journal['beforeSubjectHash'], $subject['hash'])) {
            return !is_link($path) && @unlink($path);
        }
        if (!is_string($journal['expectedSubjectHash'])
            || !hash_equals($journal['expectedSubjectHash'], $subject['hash'])) {
            return false;
        }

        $parentConfigPath = self::resolveFile($root, $journal['parentConfigPath']);
        if ($parentConfigPath === null) {
            return false;
        }
        $parentDir = dirname($parentConfigPath);
        try {
            $updated = PoffConfig::updateFolderConfig(
                $parentDir,
                static function (array $config) use ($journal, $subject): array {
                if (!hash_equals($journal['parentWorkId'], trim((string) ($config['id'] ?? '')))) {
                    return ['config' => $config, 'error' => 'Parentfolder identity changed during Work save recovery.'];
                }
                $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
                $changed = false;
                foreach ($tree as &$item) {
                    if (!is_array($item) || (string) ($item['name'] ?? '') !== $journal['subjectName']) {
                        continue;
                    }
                    foreach (['slug', 'title', 'description'] as $field) {
                        if (($field === 'slug' && isset($subject['config'][$field]) && is_string($subject['config'][$field])
                                && trim($subject['config'][$field]) !== '')
                            || ($field !== 'slug' && isset($subject['config'][$field]) && is_string($subject['config'][$field]))) {
                            $item[$field] = $field === 'slug' ? trim($subject['config'][$field]) : $subject['config'][$field];
                            $changed = true;
                        }
                    }
                    if ((string) ($item['type'] ?? '') !== $journal['subjectType']) {
                        $item['type'] = $journal['subjectType'];
                        $changed = true;
                    }
                    break;
                }
                unset($item);

                if ($journal['applyVisibility']) {
                    $visibleKeys = array_fill_keys($journal['visibleKeys'], true);
                    $snapshotKeys = array_fill_keys($journal['treeKeys'], true);
                    foreach ($tree as &$item) {
                        if (!is_array($item)) {
                            continue;
                        }
                        $key = $item['path'] ?? $item['name'] ?? null;
                        if (!is_scalar($key) || !isset($snapshotKeys[trim((string) $key, "/\\")])) {
                            continue;
                        }
                        $normalizedKey = trim((string) $key, "/\\");
                        $name = trim((string) ($item['name'] ?? ''), "/\\");
                        $fullKey = trim($journal['parentRelativePath'] . '/' . $normalizedKey, '/');
                        $nextVisible = isset($visibleKeys[$normalizedKey])
                            || isset($visibleKeys[$fullKey])
                            || ($name !== '' && isset($visibleKeys[$name]));
                        if (!array_key_exists('visible', $item) || (bool) $item['visible'] !== $nextVisible) {
                            $item['visible'] = $nextVisible;
                            $changed = true;
                        }
                    }
                    unset($item);
                }
                if ($changed) {
                    $config['tree'] = $tree;
                    $config['treeHash'] = hash('sha256', json_encode($tree));
                    $config['updatedAt'] = date('c');
                }
                    return ['config' => $config, 'error' => null];
                },
                PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES
            );
        } catch (Throwable) {
            return false;
        }
        if (($updated['error'] ?? null) !== null
            || !is_array($updated['config'] ?? null)
            || !hash_equals($journal['parentWorkId'], trim((string) ($updated['config']['id'] ?? '')))) {
            return false;
        }
        return !is_link($path) && @unlink($path);
    }

    private static function readConfigState(string $root, string $relativePath): ?array
    {
        $path = self::resolveFile($root, $relativePath);
        if ($path === null || is_link($path)) {
            return null;
        }
        try {
            $contents = PoffConfig::readBoundedRegularFileContents($path, self::MAX_CONFIG_BYTES);
        } catch (LengthException) {
            return null;
        }
        $config = is_string($contents) ? json_decode($contents, true) : null;
        if (!is_array($config) || !self::validIdentity(trim((string) ($config['id'] ?? '')))) {
            return null;
        }
        return ['hash' => hash('sha256', $contents), 'workId' => trim((string) $config['id']), 'config' => $config];
    }

    private static function readJournal(string $path): ?array
    {
        if (is_link($path)) {
            return null;
        }
        try {
            $contents = PoffConfig::readBoundedRegularFileContents($path, self::MAX_JOURNAL_BYTES, true);
        } catch (LengthException) {
            return null;
        }
        $decoded = is_string($contents) && $contents !== '' ? json_decode($contents, true) : null;
        return is_array($decoded) ? $decoded : null;
    }

    private static function writeJournal(string $directory, string $path, string $contents): bool
    {
        $temporary = @tempnam($directory, '.poff-parent-sync-');
        if (!is_string($temporary) || $temporary === '') {
            return false;
        }
        $written = @file_put_contents($temporary, $contents, LOCK_EX);
        $success = $written === strlen($contents) && @chmod($temporary, 0600) && @rename($temporary, $path);
        if (!$success) {
            @unlink($temporary);
        }
        return $success;
    }

    private static function privateDirectory(string $root, bool $create): ?string
    {
        $directory = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.works';
        if (is_link($directory)) {
            return null;
        }
        if (!is_dir($directory)) {
            if (!$create || (!@mkdir($directory, 0755) && !is_dir($directory))) {
                return null;
            }
        }
        if (is_link($directory) || !is_dir($directory)
            || !is_readable($directory) || !is_executable($directory)
            || ($create && !is_writable($directory))) {
            return null;
        }
        return $directory;
    }

    private static function resolveFile(string $root, string $relativePath): ?string
    {
        $relativePath = self::cleanRelativePath($relativePath);
        if ($relativePath === null || $relativePath === '') {
            return null;
        }
        $path = $root;
        $segments = explode('/', $relativePath);
        foreach ($segments as $index => $segment) {
            $path .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($path)) {
                return null;
            }
            if ($index < count($segments) - 1 && !is_dir($path)) {
                return null;
            }
        }
        $resolvedParent = realpath(dirname($path));
        return is_string($resolvedParent) && self::insideRoot($root, $resolvedParent) ? $path : null;
    }

    private static function relativeFilePath(string $root, string $path): ?string
    {
        $resolvedRoot = realpath($root);
        $resolvedParent = realpath(dirname($path));
        if (!is_string($resolvedRoot) || !is_string($resolvedParent) || !self::insideRoot($resolvedRoot, $resolvedParent)) {
            return null;
        }
        $relative = ltrim(substr(rtrim($resolvedParent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . basename($path), strlen(rtrim($resolvedRoot, DIRECTORY_SEPARATOR))), DIRECTORY_SEPARATOR);
        return self::cleanRelativePath($relative);
    }

    private static function cleanRelativePath(string $path): ?string
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, "\0")) {
            return $path === '' ? '' : null;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return null;
            }
        }
        return $path;
    }

    private static function insideRoot(string $root, string $path): bool
    {
        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return $path === $root || str_starts_with($path, $prefix);
    }

    private static function validJournal(array $journal): bool
    {
        return ($journal['schemaVersion'] ?? null) === 1
            && is_string($journal['transactionId'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $journal['transactionId']) === 1
            && is_string($journal['subjectPath'] ?? null) && self::cleanRelativePath($journal['subjectPath']) !== null
            && in_array($journal['subjectType'] ?? null, ['file', 'folder'], true)
            && is_string($journal['subjectName'] ?? null) && $journal['subjectName'] !== ''
            && is_string($journal['subjectConfigPath'] ?? null) && self::cleanRelativePath($journal['subjectConfigPath']) !== null
            && self::validIdentity($journal['subjectWorkId'] ?? null)
            && is_string($journal['beforeSubjectHash'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $journal['beforeSubjectHash']) === 1
            && (($journal['expectedSubjectHash'] ?? null) === null || (is_string($journal['expectedSubjectHash']) && preg_match('/^[a-f0-9]{64}$/D', $journal['expectedSubjectHash']) === 1))
            && is_string($journal['parentConfigPath'] ?? null) && self::cleanRelativePath($journal['parentConfigPath']) !== null
            && self::validIdentity($journal['parentWorkId'] ?? null)
            && is_string($journal['parentRelativePath'] ?? null)
            && is_array($journal['treeKeys'] ?? null) && count($journal['treeKeys']) <= self::MAX_TREE_ITEMS
            && is_bool($journal['applyVisibility'] ?? null)
            && is_array($journal['visibleKeys'] ?? null) && count($journal['visibleKeys']) <= self::MAX_TREE_ITEMS
            && self::allStringKeys($journal['treeKeys']) && self::allStringKeys($journal['visibleKeys']);
    }

    private static function allStringKeys(array $values): bool
    {
        foreach ($values as $value) {
            if (!is_string($value) || strlen($value) > 1024) {
                return false;
            }
        }
        return true;
    }

    private static function validIdentity(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,255}$/D', $value) === 1;
    }
}
