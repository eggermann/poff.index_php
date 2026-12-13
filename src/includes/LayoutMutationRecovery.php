<?php
declare(strict_types=1);

/** Recover an interrupted multi-file Layout save before the next Node mutation. */
final class PoffLayoutMutationRecovery
{
    private const JOURNAL_NAME = '.poff-layout-recovery.json';
    private const MAX_SNAPSHOT_BYTES = 33554432;
    private const MAX_JOURNAL_BYTES = 50331648;
    private const MAX_CONFIG_BYTES = 8388608;
    private const FILE_NAMES = ['template.hbs', 'style.css', 'script.js', 'work.hbs', 'works.hbs'];

    public static function begin(string $nodeRoot, array $snapshot, string $configPath, string $workId): ?string
    {
        if ($snapshot === []) {
            return null;
        }
        $root = realpath($nodeRoot);
        $configRelative = is_string($root) ? self::relativeFilePath($root, $configPath) : null;
        $config = is_string($root) ? self::readConfigState($root, $configRelative ?? '') : null;
        $directories = is_string($root) ? self::encodeSnapshot($root, $snapshot) : null;
        if (!is_string($root) || $configRelative === null || !is_array($config)
            || !hash_equals($workId, $config['workId']) || !is_array($directories)) {
            return '';
        }
        try {
            $transactionId = bin2hex(random_bytes(16));
        } catch (Throwable) {
            return '';
        }
        $journal = [
            'schemaVersion' => 1,
            'transactionId' => $transactionId,
            'phase' => 'prepared',
            'workConfigPath' => $configRelative,
            'workId' => $workId,
            'beforeConfigHash' => $config['hash'],
            'expectedConfigHash' => null,
            'beforeDirectories' => $directories,
            'expectedLayoutHash' => null,
        ];
        if (!self::validJournal($journal)) {
            return '';
        }
        $directory = self::privateDirectory($root, true);
        if ($directory === null) {
            return '';
        }
        $path = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        if (file_exists($path) || is_link($path) || !self::writeJournal($directory, $path, $journal)) {
            return '';
        }
        return $transactionId;
    }

    /** Persist the expected config and Layout state immediately before config publication. */
    public static function markCommitting(
        string $nodeRoot,
        string $transactionId,
        string $configPath,
        array $updatedConfig
    ): bool {
        $root = realpath($nodeRoot);
        $directory = is_string($root) ? self::privateDirectory($root, false) : null;
        if ($directory === null) {
            return false;
        }
        $journalPath = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        $journal = self::readJournal($journalPath);
        $configRelative = is_string($root) ? self::relativeFilePath($root, $configPath) : null;
        $expectedConfig = json_encode($updatedConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_array($journal) || !self::validJournal($journal)
            || !hash_equals($journal['transactionId'], $transactionId)
            || $configRelative === null || $configRelative !== $journal['workConfigPath']
            || !hash_equals($journal['workId'], (string) ($updatedConfig['id'] ?? ''))
            || !is_string($expectedConfig) || strlen($expectedConfig) > self::MAX_CONFIG_BYTES) {
            return false;
        }
        $directories = self::absoluteDirectories($root, $journal['beforeDirectories']);
        $current = $directories === null ? null : PoffConfig::snapshotManagedLayoutDirectories(
            $directories,
            self::MAX_SNAPSHOT_BYTES
        );
        if (!is_array($current)) {
            return false;
        }
        $expectedLayoutHash = self::snapshotHash($root, $current);
        if (!is_string($expectedLayoutHash)) {
            return false;
        }
        $journal['phase'] = 'committing';
        $journal['expectedConfigHash'] = hash('sha256', $expectedConfig);
        $journal['expectedLayoutHash'] = $expectedLayoutHash;
        return self::writeJournal($directory, $journalPath, $journal);
    }

    /** Validate a successful commit and remove its journal; recovery can retry cleanup. */
    public static function complete(string $nodeRoot, string $transactionId): bool
    {
        $root = realpath($nodeRoot);
        $directory = is_string($root) ? self::privateDirectory($root, false) : null;
        if ($directory === null) {
            return false;
        }
        $path = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        $journal = self::readJournal($path);
        if (!is_array($journal) || !self::validJournal($journal)
            || !hash_equals($journal['transactionId'], $transactionId)
            || !self::committedStateMatches($root, $journal)) {
            return false;
        }
        return !is_link($path) && @unlink($path);
    }

    public static function recover(string $nodeRoot): bool
    {
        $root = realpath($nodeRoot);
        if (!is_string($root) || $root === '') {
            return false;
        }
        $directory = self::privateDirectory($root, false);
        if ($directory === null) {
            return !is_link(rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.works');
        }
        $path = $directory . DIRECTORY_SEPARATOR . self::JOURNAL_NAME;
        if (!file_exists($path) && !is_link($path)) {
            return true;
        }
        $journal = self::readJournal($path);
        if (!is_array($journal) || !self::validJournal($journal)) {
            return false;
        }
        $config = self::readConfigState($root, $journal['workConfigPath']);
        if (!is_array($config) || !hash_equals($journal['workId'], $config['workId'])) {
            return false;
        }

        if (hash_equals($journal['beforeConfigHash'], $config['hash'])) {
            if (!self::restoreBeforeDirectories($root, $journal)
                || !self::beforeStateMatches($root, $journal)) {
                return false;
            }
            return !is_link($path) && @unlink($path);
        }
        if (self::committedStateMatches($root, $journal)) {
            return !is_link($path) && @unlink($path);
        }
        return false;
    }

    private static function committedStateMatches(string $root, array $journal): bool
    {
        if (($journal['phase'] ?? '') !== 'committing'
            || !is_string($journal['expectedConfigHash'] ?? null)
            || !is_string($journal['expectedLayoutHash'] ?? null)) {
            return false;
        }
        $config = self::readConfigState($root, $journal['workConfigPath']);
        if (!is_array($config) || !hash_equals($journal['workId'], $config['workId'])
            || !hash_equals($journal['expectedConfigHash'], $config['hash'])) {
            return false;
        }
        $directories = self::absoluteDirectories($root, $journal['beforeDirectories']);
        $current = $directories === null ? null : PoffConfig::snapshotManagedLayoutDirectories(
            $directories,
            self::MAX_SNAPSHOT_BYTES
        );
        return is_array($current)
            && hash_equals($journal['expectedLayoutHash'], (string) self::snapshotHash($root, $current));
    }

    private static function restoreBeforeDirectories(string $root, array $journal): bool
    {
        $snapshot = self::decodeSnapshot($root, $journal['beforeDirectories']);
        return is_array($snapshot) && PoffConfig::restoreManagedLayoutDirectories($snapshot);
    }

    private static function beforeStateMatches(string $root, array $journal): bool
    {
        $snapshot = self::decodeSnapshot($root, $journal['beforeDirectories']);
        if (!is_array($snapshot)) {
            return false;
        }
        $directories = array_keys($snapshot);
        $current = PoffConfig::snapshotManagedLayoutDirectories($directories, self::MAX_SNAPSHOT_BYTES);
        return is_array($current) && self::snapshotHash($root, $current) === self::snapshotHash($root, $snapshot);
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
        if (!is_string($contents)) {
            return null;
        }
        $config = is_string($contents) ? json_decode($contents, true) : null;
        $workId = is_array($config) ? trim((string) ($config['id'] ?? '')) : '';
        if (!is_array($config) || !self::validWorkId($workId)) {
            return null;
        }
        return ['workId' => $workId, 'hash' => hash('sha256', $contents)];
    }

    private static function encodeSnapshot(string $root, array $snapshot): ?array
    {
        $encoded = [];
        $bytes = 0;
        foreach ($snapshot as $absoluteDirectory => $state) {
            if (!is_string($absoluteDirectory) || !is_array($state)) {
                return null;
            }
            $relative = self::relativeDirectory($root, $absoluteDirectory);
            if ($relative === null || !is_bool($state['exists'] ?? null)
                || (!is_int($state['mode'] ?? null) && ($state['mode'] ?? null) !== null)
                || !is_array($state['files'] ?? null)) {
                return null;
            }
            $files = [];
            foreach ($state['files'] as $name => $file) {
                if (!in_array($name, self::FILE_NAMES, true) || !is_array($file)) {
                    return null;
                }
                if (($file['exists'] ?? false) !== true) {
                    if (($file['exists'] ?? null) !== false) {
                        return null;
                    }
                    $files[$name] = ['exists' => false];
                    continue;
                }
                $contents = $file['contents'] ?? null;
                $mode = $file['mode'] ?? null;
                if (!is_string($contents) || !is_int($mode)) {
                    return null;
                }
                $bytes += strlen($contents);
                if ($bytes > self::MAX_SNAPSHOT_BYTES) {
                    return null;
                }
                $files[$name] = [
                    'exists' => true,
                    'contentsBase64' => base64_encode($contents),
                    'mode' => $mode,
                ];
            }
            $encoded[$relative] = ['exists' => $state['exists'], 'mode' => $state['mode'], 'files' => $files];
        }
        return $encoded;
    }

    private static function decodeSnapshot(string $root, array $encoded): ?array
    {
        $absolute = [];
        foreach ($encoded as $relative => $state) {
            if (!is_string($relative) || !is_array($state)) {
                return null;
            }
            $directory = self::resolveDirectory($root, $relative);
            if ($directory === null) {
                return null;
            }
            $files = [];
            foreach (($state['files'] ?? []) as $name => $file) {
                if (!in_array($name, self::FILE_NAMES, true) || !is_array($file)) {
                    return null;
                }
                if (($file['exists'] ?? null) === false) {
                    $files[$name] = ['exists' => false];
                    continue;
                }
                $contents = base64_decode((string) ($file['contentsBase64'] ?? ''), true);
                $mode = $file['mode'] ?? null;
                if (!is_string($contents) || !is_int($mode)) {
                    return null;
                }
                $files[$name] = ['exists' => true, 'contents' => $contents, 'mode' => $mode];
            }
            $absolute[$directory] = ['exists' => $state['exists'], 'mode' => $state['mode'], 'files' => $files];
        }
        return $absolute;
    }

    private static function snapshotHash(string $root, array $snapshot): ?string
    {
        $encoded = self::encodeSnapshot($root, $snapshot);
        if (!is_array($encoded)) {
            return null;
        }
        $json = json_encode($encoded, JSON_UNESCAPED_SLASHES);
        return is_string($json) ? hash('sha256', $json) : null;
    }

    private static function absoluteDirectories(string $root, array $encoded): ?array
    {
        $directories = [];
        foreach (array_keys($encoded) as $relative) {
            if (!is_string($relative)) {
                return null;
            }
            $directory = self::resolveDirectory($root, $relative);
            if ($directory === null) {
                return null;
            }
            $directories[] = $directory;
        }
        return $directories;
    }

    private static function relativeFilePath(string $root, string $path): ?string
    {
        $name = basename($path);
        if ($name !== 'poff.config.json' && !str_ends_with($name, '.config.json')) {
            return null;
        }
        $directory = self::relativeDirectory($root, dirname($path));
        return $directory === null ? null : ($directory === '' ? $name : $directory . '/' . $name);
    }

    private static function relativeDirectory(string $root, string $directory): ?string
    {
        $resolvedParent = realpath(dirname($directory));
        $name = basename($directory);
        if (!is_string($resolvedParent) || is_link($directory) || $name === '' || $name === '.' || $name === '..') {
            return null;
        }
        $absolute = is_dir($directory) ? realpath($directory) : $resolvedParent . DIRECTORY_SEPARATOR . $name;
        if (!is_string($absolute) || ($absolute !== $root
            && !str_starts_with($absolute, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
            return null;
        }
        $relative = ltrim(substr($absolute, strlen(rtrim($root, DIRECTORY_SEPARATOR))), DIRECTORY_SEPARATOR);
        return str_replace(DIRECTORY_SEPARATOR, '/', $relative);
    }

    private static function resolveDirectory(string $root, string $relative): ?string
    {
        if ($relative === '') {
            return $root;
        }
        $path = $root;
        foreach (explode('/', $relative) as $segment) {
            if (!self::validSegment($segment)) {
                return null;
            }
            $path .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($path)) {
                return null;
            }
        }
        $parent = realpath(dirname($path));
        if (is_dir($path)) {
            $resolved = realpath($path);
            return is_string($resolved) && ($resolved === $root
                || str_starts_with($resolved, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) ? $resolved : null;
        }
        return is_string($parent) && $parent === dirname($path) ? $path : null;
    }

    private static function resolveFile(string $root, string $relative): ?string
    {
        $parts = explode('/', $relative);
        $name = array_pop($parts);
        if (!is_string($name) || !self::validSegment($name)) {
            return null;
        }
        $directory = self::resolveDirectory($root, implode('/', $parts));
        return is_string($directory) ? $directory . DIRECTORY_SEPARATOR . $name : null;
    }

    private static function validJournal(mixed $journal): bool
    {
        if (!is_array($journal) || ($journal['schemaVersion'] ?? null) !== 1
            || !is_string($journal['transactionId'] ?? null)
            || preg_match('/^[a-f0-9]{32}$/D', $journal['transactionId']) !== 1
            || !in_array($journal['phase'] ?? null, ['prepared', 'committing'], true)
            || !is_string($journal['workConfigPath'] ?? null)
            || !self::validRelativePath($journal['workConfigPath'])
            || !is_string($journal['workId'] ?? null)
            || !self::validWorkId($journal['workId'])
            || !self::validHash($journal['beforeConfigHash'] ?? null)
            || !is_array($journal['beforeDirectories'] ?? null)) {
            return false;
        }
        if (($journal['phase'] ?? '') === 'committing'
            && (!self::validHash($journal['expectedConfigHash'] ?? null)
                || !self::validHash($journal['expectedLayoutHash'] ?? null))) {
            return false;
        }
        if (($journal['phase'] ?? '') === 'prepared'
            && (($journal['expectedConfigHash'] ?? null) !== null || ($journal['expectedLayoutHash'] ?? null) !== null)) {
            return false;
        }
        $totalBytes = 0;
        foreach ($journal['beforeDirectories'] as $relative => $state) {
            if (!is_string($relative) || !self::validRelativeDirectory($relative) || !is_array($state)
                || !is_bool($state['exists'] ?? null)
                || (!is_int($state['mode'] ?? null) && ($state['mode'] ?? null) !== null)
                || !is_array($state['files'] ?? null)) {
                return false;
            }
            foreach ($state['files'] as $name => $file) {
                if (!is_string($name) || !in_array($name, self::FILE_NAMES, true) || !is_array($file)) {
                    return false;
                }
                if (($file['exists'] ?? null) === false) {
                    continue;
                }
                if (($file['exists'] ?? null) !== true || !is_int($file['mode'] ?? null)
                    || !is_string($file['contentsBase64'] ?? null)) {
                    return false;
                }
                $contents = base64_decode($file['contentsBase64'], true);
                if (!is_string($contents)) {
                    return false;
                }
                $totalBytes += strlen($contents);
                if ($totalBytes > self::MAX_SNAPSHOT_BYTES) {
                    return false;
                }
            }
        }
        return $journal['beforeDirectories'] !== [];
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
        if (!is_string($contents) || $contents === '') {
            return null;
        }
        $decoded = json_decode($contents, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function writeJournal(string $directory, string $path, array $journal): bool
    {
        $contents = json_encode($journal, JSON_UNESCAPED_SLASHES);
        if (!is_string($contents) || strlen($contents) > self::MAX_JOURNAL_BYTES || is_link($path)) {
            return false;
        }
        $temporary = @tempnam($directory, '.poff-layout-journal-');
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
            if (!$create || (!@mkdir($directory, 0755, true) && !is_dir($directory))) {
                return null;
            }
        }
        $resolved = realpath($directory);
        return is_string($resolved) && $resolved !== '' ? $resolved : null;
    }

    private static function validRelativePath(string $path): bool
    {
        $parts = explode('/', $path);
        $name = array_pop($parts);
        if (!is_string($name) || ($name !== 'poff.config.json' && !str_ends_with($name, '.config.json'))) {
            return false;
        }
        foreach ($parts as $part) {
            if (!self::validSegment($part)) {
                return false;
            }
        }
        return true;
    }

    private static function validRelativeDirectory(string $path): bool
    {
        if ($path === '') {
            return true;
        }
        foreach (explode('/', $path) as $part) {
            if (!self::validSegment($part)) {
                return false;
            }
        }
        return true;
    }

    private static function validSegment(string $segment): bool
    {
        return $segment !== '' && $segment !== '.' && $segment !== '..'
            && !str_contains($segment, '/') && !str_contains($segment, '\\') && !str_contains($segment, "\0");
    }

    private static function validHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private static function validWorkId(string $value): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,255}$/D', $value) === 1;
    }
}
