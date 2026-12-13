<?php
declare(strict_types=1);

trait ConverterPersistence
{
    private static function replaceExistingFileAtomically(string $path, string $body): bool
    {
        if (is_link($path) || !is_file($path)) {
            return false;
        }

        $directory = dirname($path);
        $resolvedDirectory = realpath($directory);
        $permissions = @fileperms($path);
        if (!is_int($permissions) || ($permissions & 0222) === 0 || !is_writable($path)) {
            return false;
        }
        $temporaryPath = is_string($resolvedDirectory)
            ? @tempnam($resolvedDirectory, '.poff-converted-')
            : false;
        if (!is_string($resolvedDirectory) || !is_string($temporaryPath) || dirname($temporaryPath) !== $resolvedDirectory) {
            if (is_string($temporaryPath)) {
                @unlink($temporaryPath);
            }
            return false;
        }

        try {
            $written = @file_put_contents($temporaryPath, $body, LOCK_EX);
            return $written === strlen($body)
                && @chmod($temporaryPath, $permissions & 0777)
                && !is_link($path)
                && is_file($path)
                && @rename($temporaryPath, $path);
        } finally {
            if (is_file($temporaryPath) || is_link($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
    }

    public static function saveGeneratedWork(array $conversion, string $rootDir, string $sourcePath = ''): array
    {
        if (($conversion['ok'] ?? false) !== true || !is_array($conversion['output'] ?? null)) {
            return self::error('Conversion response is not successful.');
        }

        $source = is_array($conversion['source'] ?? null) ? $conversion['source'] : [];
        $sourcePath = str_replace('\\', '/', trim($sourcePath !== '' ? $sourcePath : (string) ($source['path'] ?? ''), '/'));
        if ($sourcePath === '') {
            return self::error('Missing source path.');
        }

        $root = realpath($rootDir);
        if (!is_string($root) || $root === '') {
            return self::error('Invalid root directory.');
        }
        if (PoffFilesystemPathPolicy::crossesNodeBoundary($root, $sourcePath)) {
            return self::error('Source file is outside this Node.');
        }
        $sourceFullPath = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourcePath));
        if (!is_string($sourceFullPath) || !is_file($sourceFullPath) || !str_starts_with($sourceFullPath, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return self::error('Source file not found.');
        }

        $output = $conversion['output'];
        $target = is_array($conversion['target'] ?? null) ? $conversion['target'] : [];
        $saveMode = self::normalizeSaveMode((string) ($target['mode'] ?? 'new-hidden-work'));
        if ($saveMode === 'temporary-preview-only') {
            return self::error('Preview-only conversion results cannot be saved.');
        }
        $rawOutputName = basename(str_replace('\\', '/', trim((string) ($output['name'] ?? 'converted.webp'))));
        $outputName = self::sanitizeOutputName($rawOutputName);
        $outputMime = strtolower(trim((string) ($output['mimeType'] ?? '')));
        if (!self::mimeAccepted($outputMime, ['image/webp', 'image/jpeg', 'image/png', 'application/json', 'text/plain', 'text/markdown', 'text/html'])) {
            return self::error('Converted MIME type is not allowed.');
        }
        if (array_key_exists('size', $output) && (!is_int($output['size']) || $output['size'] < 0)) {
            return self::error('Converted output size must be a non-negative integer.');
        }
        if (isset($output['size']) && $output['size'] > self::MAX_REMOTE_OUTPUT_BYTES) {
            return self::error('Converted output exceeds the allowed size.');
        }

        $folderDir = dirname($sourceFullPath);
        $targetPath = $folderDir . DIRECTORY_SEPARATOR . $outputName;
        if ($saveMode !== 'replace-source-file') {
            if (is_link($targetPath)) {
                return self::error('Converted work target cannot be a symbolic link.');
            }
            if (file_exists($targetPath)) {
                if ($saveMode !== 'replace-generated-work') {
                    return self::error('Converted work already exists. Choose replace-generated-work to replace a generated result.');
                }
                if (!self::generatedWorkBelongsToSource($folderDir, $outputName, basename($sourcePath))) {
                    return self::error('Existing target is not a generated work from this source.');
                }
            }
        }

        $body = '';
        if (isset($output['bodyBase64']) && is_string($output['bodyBase64']) && $output['bodyBase64'] !== '') {
            if (strlen($output['bodyBase64']) > (int) ceil(self::MAX_REMOTE_OUTPUT_BYTES * 4 / 3) + 4) {
                return self::error('Converted output exceeds the allowed size.');
            }
            $decoded = base64_decode($output['bodyBase64'], true);
            if ($decoded === false || strlen($decoded) > self::MAX_REMOTE_OUTPUT_BYTES) {
                return self::error('Converted body is invalid base64.');
            }
            $body = $decoded;
        } elseif (isset($output['downloadUrl']) && is_string($output['downloadUrl'])) {
            $download = self::httpGet($output['downloadUrl']);
            if (($download['ok'] ?? false) !== true) {
                return self::error('Converted download failed.');
            }
            $body = (string) ($download['body'] ?? '');
            if (strlen($body) > self::MAX_REMOTE_OUTPUT_BYTES) {
                return self::error('Converted output exceeds the allowed size.');
            }
        } else {
            return self::error('Converted response has no body.');
        }

        if (isset($output['size']) && $output['size'] !== strlen($body)) {
            return self::error('Converted output size does not match its body.');
        }
        if (!self::outputImageMatchesMime($body, $outputMime)) {
            return self::error('Converted image content does not match its MIME type.');
        }

        try {
            return PoffConfig::withNodeMutationLock($root, static function () use (
                $root,
                $sourcePath,
                $source,
                $saveMode,
                $outputName,
                $outputMime,
                $rawOutputName,
                $output,
                $body,
                $target,
                $conversion
            ): array {
                $lockedSourcePath = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourcePath));
                if (!is_string($lockedSourcePath)
                    || !is_file($lockedSourcePath)
                    || !str_starts_with($lockedSourcePath, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                    return self::error('Source Work moved or changed before the converted Work could be saved.');
                }

                $expectedSourceWorkId = trim((string) ($source['workId'] ?? ''));
                if ($expectedSourceWorkId !== '') {
                    $sourceConfigPath = PoffConfig::fileConfigPath(dirname($lockedSourcePath), basename($lockedSourcePath));
                    try {
                        $storedSourceConfig = PoffConfig::readStoredConfigFile($sourceConfigPath);
                    } catch (LengthException) {
                        $storedSourceConfig = null;
                    }
                    if (!is_array($storedSourceConfig) || trim((string) ($storedSourceConfig['id'] ?? '')) !== $expectedSourceWorkId) {
                        return self::error('Source Work moved or changed before the converted Work could be saved.');
                    }
                }

                $folderDir = dirname($lockedSourcePath);
                $targetPath = $folderDir . DIRECTORY_SEPARATOR . $outputName;
                try {
                    $storedFolderConfig = PoffConfig::readStoredConfigFile(PoffConfig::configPath($folderDir));
                } catch (LengthException) {
                    return self::error('Parentfolder configuration exceeds the safe read limit.');
                }
                $originalTree = is_array($storedFolderConfig['tree'] ?? null) ? $storedFolderConfig['tree'] : [];
                $previousTargetEntries = [];
                $sourceVisibilityBefore = ['found' => false, 'hasValue' => false, 'value' => null];
                foreach ($originalTree as $treeIndex => $treeEntry) {
                    if (!is_array($treeEntry)) {
                        continue;
                    }
                    $treeName = (string) ($treeEntry['name'] ?? '');
                    if ($treeName === $outputName) {
                        $previousTargetEntries[] = ['index' => $treeIndex, 'item' => $treeEntry];
                    }
                    if ($treeName === basename($sourcePath)) {
                        $sourceVisibilityBefore = [
                            'found' => true,
                            'hasValue' => array_key_exists('visible', $treeEntry),
                            'value' => $treeEntry['visible'] ?? null,
                        ];
                    }
                }
                if ($saveMode !== 'replace-source-file') {
                    if (is_link($targetPath)) {
                        return self::error('Converted work target cannot be a symbolic link.');
                    }
                    if (file_exists($targetPath)) {
                        if ($saveMode !== 'replace-generated-work') {
                            return self::error('Converted work already exists. Choose replace-generated-work to replace a generated result.');
                        }
                        if (!self::generatedWorkBelongsToSource($folderDir, $outputName, basename($sourcePath))) {
                            return self::error('Existing target is not a generated work from this source.');
                        }
                    }
                }

                if ($saveMode === 'replace-source-file') {
                    if ($rawOutputName !== basename($sourcePath)) {
                        return self::error('Replace source file requires output format "same as source".');
                    }
                    if (!self::mimeAccepted($outputMime, ['application/json', 'text/plain', 'text/markdown', 'text/html'])) {
                        return self::error('Replace source file only supports text-like outputs.');
                    }
                    if (!self::replaceExistingFileAtomically($lockedSourcePath, $body)) {
                        return self::error('Failed to write source file.');
                    }
                    return [
                        'ok' => true,
                        'type' => 'saved-source-file',
                        'path' => $sourcePath,
                    ];
                }

                $generatedBy = is_array($conversion['generatedBy'] ?? null) ? $conversion['generatedBy'] : [];
                $visibilityMode = self::normalizeVisibilityMode((string) ($target['visibilityMode'] ?? 'preserve'));
                $generatedVisible = match ($visibilityMode) {
                    'converted-only', 'both' => true,
                    'originals-only' => false,
                    default => false,
                };
                $entry = [
                    'name' => $outputName,
                    'title' => pathinfo($outputName, PATHINFO_FILENAME),
                    'type' => 'file',
                    'kind' => (string) ($output['kind'] ?? 'image'),
                    'mimeType' => $outputMime,
                    'visible' => $generatedVisible,
                    'generated' => true,
                    'sourceWork' => basename($sourcePath),
                    'generatedBy' => $generatedBy,
                    'external' => [
                        'type' => 'node-work',
                        'relation' => 'converted-from',
                        'visible' => $generatedVisible,
                        'sourceWork' => [
                            'path' => $sourcePath,
                            'mimeType' => (string) ($source['mimeType'] ?? ''),
                        ],
                        'resultWork' => [
                            'name' => $outputName,
                            'mimeType' => $outputMime,
                            'kind' => (string) ($output['kind'] ?? 'image'),
                            'srcUrl' => $outputName,
                        ],
                        'generatedBy' => $generatedBy,
                    ],
                ];

                try {
                    $parentWorkId = PoffConfig::ensureStoredWorkId($folderDir);
                    $transactionId = bin2hex(random_bytes(16));
                    $fileConfigPath = PoffConfig::fileConfigPath($folderDir, $outputName);
                    $fileConfigBefore = PoffConfig::readStoredConfigFile($fileConfigPath);
                } catch (Throwable) {
                    return self::error('Generated Work transaction identity could not be established.');
                }
                if (is_file($fileConfigPath) && !is_array($fileConfigBefore)) {
                    return self::error('Existing Work configuration is unreadable.');
                }
                if ($parentWorkId === '') {
                    return self::error('Parentfolder identity could not be established.');
                }
                $sourceStat = @lstat($lockedSourcePath);
                if (!is_array($sourceStat) || (($sourceStat['mode'] ?? 0) & 0170000) !== 0100000) {
                    return self::error('Source Work is no longer a regular file.');
                }
                $sourceWorkId = PoffConfig::storedWorkId($folderDir, basename($sourcePath));
                $metadataDirectory = $folderDir . DIRECTORY_SEPARATOR . '.works';
                if (is_link($metadataDirectory)) {
                    return self::error('Generated Work metadata directory cannot be a symbolic link.');
                }
                if (!is_dir($metadataDirectory)
                    && !@mkdir($metadataDirectory, 0755, true)
                    && !is_dir($metadataDirectory)) {
                    return self::error('Generated Work metadata directory could not be created.');
                }
                $stage = self::stageGeneratedOutput($metadataDirectory, $transactionId, $body);
                if (!is_array($stage)) {
                    return self::error('Converted output could not be staged safely.');
                }

                $operation = file_exists($targetPath) ? 'replace' : 'create';
                $replacementBackup = null;
                if ($operation === 'replace') {
                    $replacementBackup = self::backupGeneratedOutput($folderDir, $targetPath);
                    if ($replacementBackup === false) {
                        @unlink($stage['path']);
                        return self::error('Existing generated output could not be backed up safely.');
                    }
                }
                $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
                if (!str_starts_with($folderDir . DIRECTORY_SEPARATOR, $rootPrefix)) {
                    @unlink($stage['path']);
                    if (is_array($replacementBackup)) {
                        self::removeGeneratedOutputBackup($replacementBackup);
                    }
                    return self::error('Parentfolder is outside the owning Node.');
                }
                $parentRelativePath = trim(substr($folderDir, strlen($rootPrefix)), DIRECTORY_SEPARATOR);
                $journal = [
                    'schemaVersion' => 1,
                    'phase' => 'prepared',
                    'transactionId' => $transactionId,
                    'parentPath' => str_replace(DIRECTORY_SEPARATOR, '/', $parentRelativePath),
                    'parentWorkId' => $parentWorkId,
                    'sourceWorkId' => $sourceWorkId,
                    'sourceDevice' => (int) ($sourceStat['dev'] ?? 0),
                    'sourceInode' => (int) ($sourceStat['ino'] ?? 0),
                    'sourceName' => basename($sourcePath),
                    'targetName' => $outputName,
                    'operation' => $operation,
                    'stageName' => $stage['name'],
                    'stageDevice' => $stage['device'],
                    'stageInode' => $stage['inode'],
                    'backupName' => is_array($replacementBackup) ? basename($replacementBackup['path']) : null,
                    'originalDevice' => is_array($replacementBackup) ? $replacementBackup['device'] : null,
                    'originalInode' => is_array($replacementBackup) ? $replacementBackup['inode'] : null,
                    'newEntry' => $entry,
                    'targetEntriesBefore' => $previousTargetEntries,
                    'sourceVisibilityBefore' => $sourceVisibilityBefore,
                    'visibilityMode' => $visibilityMode,
                    'fileConfigBefore' => $fileConfigBefore,
                ];
                if (!PoffGeneratedWorkRecovery::begin($root, $journal)) {
                    @unlink($stage['path']);
                    if (is_array($replacementBackup)) {
                        self::removeGeneratedOutputBackup($replacementBackup);
                    }
                    return self::error('Generated Work transaction could not be journaled.');
                }

                $published = $operation === 'replace'
                    ? @rename($stage['path'], $targetPath)
                    : (@link($stage['path'], $targetPath) && @unlink($stage['path']));
                if (!$published
                    || !self::upsertFolderTreeEntry($folderDir, $entry, basename($sourcePath), $visibilityMode)
                    || !self::writeGeneratedFileConfig($folderDir, $outputName, $entry, $targetPath)
                    || !PoffGeneratedWorkRecovery::markCommitted($root, $transactionId)) {
                    $recovered = PoffGeneratedWorkRecovery::recover($root);
                    return self::error($recovered
                        ? 'Generated Work transaction failed and was rolled back.'
                        : 'Generated Work transaction failed; recovery is required before further Node mutations.');
                }

                $recovered = PoffGeneratedWorkRecovery::recover($root);
                $saved = [
                    'ok' => true,
                    'type' => 'saved-generated-work',
                    'path' => trim(dirname($sourcePath), '.') === '' ? $outputName : trim(dirname($sourcePath), '/\\') . '/' . $outputName,
                    'entry' => $entry,
                ];
                if (!$recovered) {
                    $saved['warnings'] = ['Generated Work is committed; private transaction recovery will retry on the next Node mutation.'];
                }
                return $saved;
            });
        } catch (RuntimeException) {
            return self::error('Could not acquire the Node mutation lock.');
        }
    }

    private static function generatedWorkBelongsToSource(string $folderDir, string $fileName, string $sourceName): bool
    {
        if (!class_exists('PoffConfig')) {
            return false;
        }
        $configPath = PoffConfig::fileConfigPath($folderDir, $fileName);
        if (!is_file($configPath)) {
            return false;
        }
        try {
            $config = PoffConfig::readStoredConfigFile($configPath);
        } catch (LengthException $error) {
            return false;
        }
        return is_array($config)
            && ($config['generated'] ?? false) === true
            && (string) ($config['sourceWork'] ?? '') === $sourceName
            && (string) ($config['external']['relation'] ?? '') === 'converted-from'
            && is_array($config['generatedBy'] ?? null);
    }

    private static function upsertFolderTreeEntry(
        string $folderDir,
        array $entry,
        string $sourceName = '',
        string $visibilityMode = 'preserve'
    ): bool
    {
        if (!class_exists('PoffConfig')) {
            return false;
        }
        $result = PoffConfig::updateFolderConfig(
            $folderDir,
            static function (array $config) use ($entry, $sourceName, $visibilityMode): array {
                $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
                $found = false;
                foreach ($tree as &$item) {
                    if (is_array($item) && (string) ($item['name'] ?? '') === (string) $entry['name']) {
                        $item = array_merge($item, $entry);
                        $found = true;
                        break;
                    }
                }
                unset($item);
                if (!$found) {
                    $tree[] = $entry;
                }
                if ($visibilityMode !== 'preserve' && $sourceName !== '') {
                    $sourceVisible = $visibilityMode !== 'converted-only';
                    foreach ($tree as &$item) {
                        if (is_array($item) && (string) ($item['name'] ?? '') === $sourceName) {
                            $item['visible'] = $sourceVisible;
                            break;
                        }
                    }
                    unset($item);
                }
                $config['tree'] = $tree;
                $config['treeHash'] = hash('sha256', json_encode($tree));
                $config['updatedAt'] = date('c');

                return ['config' => $config, 'error' => null];
            }
        );
        return is_array($result) && ($result['error'] ?? null) === null;
    }

    private static function writeGeneratedFileConfig(string $folderDir, string $fileName, array $entry, string $targetPath): bool
    {
        if (!class_exists('PoffConfig')) {
            return false;
        }
        $defaults = array_merge($entry, [
            '$schema' => 'https://dominikeggermann.com/poff-config.schema.json',
            'path' => $fileName,
            'size' => @filesize($targetPath) ?: null,
            'modifiedAt' => date('c', (int) (@filemtime($targetPath) ?: time())),
            'updatedAt' => date('c'),
            'work' => [
                'type' => $entry['kind'] ?? 'image',
                'kind' => $entry['kind'] ?? 'image',
                'mimeType' => $entry['mimeType'] ?? '',
                'template' => 'external',
                'layout' => method_exists('Worktype', 'normalizeLayout') ? Worktype::normalizeLayout(null, 'work') : [],
            ],
        ]);
        $result = PoffConfig::updateFileConfig($folderDir, $fileName, static function (array $current, ?array $stored) use ($entry, $defaults): array {
            // Generated output replacement updates provenance/physical fields,
            // preserving the Work identity, layout and unrelated editor metadata.
            $config = array_replace($defaults, $current, $entry);
            $config['id'] = $current['id'];
            $config['work'] = is_array($stored) ? ($current['work'] ?? $defaults['work']) : $defaults['work'];
            foreach (['size', 'modifiedAt', 'updatedAt'] as $field) {
                $config[$field] = $defaults[$field];
            }
            return ['config' => $config, 'error' => null];
        });
        return is_array($result) && ($result['error'] ?? null) === null;
    }

    private static function removeNewGeneratedOutput(string $targetPath, array|false $targetStat): bool
    {
        if (!is_array($targetStat)
            || (($targetStat['mode'] ?? 0) & 0170000) !== 0100000
            || is_link($targetPath)) {
            return false;
        }
        $currentStat = @lstat($targetPath);
        return is_array($currentStat)
            && (int) ($currentStat['dev'] ?? -1) === (int) ($targetStat['dev'] ?? -2)
            && (int) ($currentStat['ino'] ?? -1) === (int) ($targetStat['ino'] ?? -2)
            && @unlink($targetPath);
    }

    private static function backupGeneratedOutput(string $folderDir, string $targetPath): array|false
    {
        $metadataDirectory = $folderDir . DIRECTORY_SEPARATOR . '.works';
        if (is_link($metadataDirectory) || !is_dir($metadataDirectory)) {
            return false;
        }
        $targetStat = @lstat($targetPath);
        if (!is_array($targetStat) || (($targetStat['mode'] ?? 0) & 0170000) !== 0100000) {
            return false;
        }
        $backupPath = @tempnam($metadataDirectory, '.poff-generated-backup-');
        if (!is_string($backupPath) || $backupPath === '') {
            return false;
        }
        $metadataRealPath = realpath($metadataDirectory);
        $backupRealPath = realpath($backupPath);
        if (!is_string($metadataRealPath) || !is_string($backupRealPath)
            || dirname($backupRealPath) !== $metadataRealPath
            || !@unlink($backupPath)
            || !@link($targetPath, $backupPath)) {
            @unlink($backupPath);
            return false;
        }
        $backupStat = @lstat($backupPath);
        if (!is_array($backupStat)
            || (int) ($backupStat['dev'] ?? -1) !== (int) ($targetStat['dev'] ?? -2)
            || (int) ($backupStat['ino'] ?? -1) !== (int) ($targetStat['ino'] ?? -2)) {
            @unlink($backupPath);
            return false;
        }
        return [
            'path' => $backupPath,
            'device' => (int) $backupStat['dev'],
            'inode' => (int) $backupStat['ino'],
        ];
    }

    private static function stageGeneratedOutput(string $metadataDirectory, string $transactionId, string $body): array|false
    {
        if (is_link($metadataDirectory) || !is_dir($metadataDirectory)
            || preg_match('/^[a-f0-9]{32}$/D', $transactionId) !== 1) {
            return false;
        }
        $stagePath = $metadataDirectory . DIRECTORY_SEPARATOR . '.poff-generated-stage-' . $transactionId;
        if (file_exists($stagePath) || is_link($stagePath)) {
            return false;
        }
        $handle = @fopen($stagePath, 'xb');
        if (!is_resource($handle)) {
            return false;
        }
        $written = 0;
        $length = strlen($body);
        while ($written < $length) {
            $count = @fwrite($handle, substr($body, $written));
            if (!is_int($count) || $count < 1) {
                fclose($handle);
                @unlink($stagePath);
                return false;
            }
            $written += $count;
        }
        $flushed = @fflush($handle);
        fclose($handle);
        $permissions = 0666 & ~umask();
        $stat = @lstat($stagePath);
        if (!$flushed || !@chmod($stagePath, $permissions)
            || !is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
            @unlink($stagePath);
            return false;
        }
        return [
            'path' => $stagePath,
            'name' => basename($stagePath),
            'device' => (int) ($stat['dev'] ?? 0),
            'inode' => (int) ($stat['ino'] ?? 0),
        ];
    }

    private static function restoreGeneratedOutputBackup(string $targetPath, array $backup, array|false $newTargetStat): bool
    {
        $backupPath = (string) ($backup['path'] ?? '');
        if ($backupPath === '' || !str_starts_with(basename($backupPath), '.poff-generated-backup-')
            || is_link($backupPath) || is_link($targetPath)) {
            return false;
        }
        $backupStat = @lstat($backupPath);
        $targetStat = @lstat($targetPath);
        if (!is_array($backupStat) || !is_array($targetStat) || !is_array($newTargetStat)
            || (($backupStat['mode'] ?? 0) & 0170000) !== 0100000
            || (int) ($backupStat['dev'] ?? -1) !== (int) ($backup['device'] ?? -2)
            || (int) ($backupStat['ino'] ?? -1) !== (int) ($backup['inode'] ?? -2)
            || (int) ($targetStat['dev'] ?? -1) !== (int) ($newTargetStat['dev'] ?? -2)
            || (int) ($targetStat['ino'] ?? -1) !== (int) ($newTargetStat['ino'] ?? -2)) {
            return false;
        }
        return @rename($backupPath, $targetPath);
    }

    private static function removeGeneratedOutputBackup(array $backup): bool
    {
        $backupPath = (string) ($backup['path'] ?? '');
        if ($backupPath === '' || !str_starts_with(basename($backupPath), '.poff-generated-backup-') || is_link($backupPath)) {
            return false;
        }
        $backupStat = @lstat($backupPath);
        return is_array($backupStat)
            && (int) ($backupStat['dev'] ?? -1) === (int) ($backup['device'] ?? -2)
            && (int) ($backupStat['ino'] ?? -1) === (int) ($backup['inode'] ?? -2)
            && @unlink($backupPath);
    }

    private static function rollbackNewGeneratedWork(
        string $folderDir,
        string $targetPath,
        array|false $targetStat,
        array $entry,
        string $sourceName,
        array $previousTargetEntries,
        ?array $sourceVisibilityBefore
    ): bool
    {
        if (!is_array($targetStat)
            || (($targetStat['mode'] ?? 0) & 0170000) !== 0100000
            || is_link($targetPath)) {
            return false;
        }
        $currentStat = @lstat($targetPath);
        if (!is_array($currentStat)
            || (int) ($currentStat['dev'] ?? -1) !== (int) ($targetStat['dev'] ?? -2)
            || (int) ($currentStat['ino'] ?? -1) !== (int) ($targetStat['ino'] ?? -2)) {
            return false;
        }

        if (!self::restoreGeneratedFolderTree(
            $folderDir,
            $entry,
            $sourceName,
            $previousTargetEntries,
            $sourceVisibilityBefore
        )) {
            return false;
        }
        return self::removeNewGeneratedOutput($targetPath, $targetStat);
    }

    private static function restoreGeneratedFolderTree(
        string $folderDir,
        array $entry,
        string $sourceName,
        array $previousTargetEntries,
        ?array $sourceVisibilityBefore
    ): bool {
        $result = PoffConfig::updateFolderConfig(
            $folderDir,
            static function (array $config) use (
                $entry,
                $sourceName,
                $previousTargetEntries,
                $sourceVisibilityBefore
            ): array {
                $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
                $targetName = (string) ($entry['name'] ?? '');
                $sourceWork = (string) ($entry['sourceWork'] ?? '');
                $generatedBy = is_array($entry['generatedBy'] ?? null) ? $entry['generatedBy'] : [];
                $tree = array_values(array_filter($tree, static function (mixed $item) use ($targetName, $sourceWork, $generatedBy): bool {
                    if (!is_array($item)
                        || (string) ($item['name'] ?? '') !== $targetName
                        || ($item['generated'] ?? false) !== true
                        || (string) ($item['sourceWork'] ?? '') !== $sourceWork) {
                        return true;
                    }
                    return !is_array($item['generatedBy'] ?? null) || $item['generatedBy'] !== $generatedBy;
                }));

                $hasTargetName = false;
                foreach ($tree as $item) {
                    if (is_array($item) && (string) ($item['name'] ?? '') === $targetName) {
                        $hasTargetName = true;
                        break;
                    }
                }
                if (!$hasTargetName) {
                    foreach ($previousTargetEntries as $previous) {
                        if (!is_array($previous['item'] ?? null)) {
                            continue;
                        }
                        $index = max(0, min((int) ($previous['index'] ?? count($tree)), count($tree)));
                        array_splice($tree, $index, 0, [$previous['item']]);
                    }
                }

                if ($sourceVisibilityBefore !== null) {
                    foreach ($tree as &$item) {
                        if (!is_array($item) || (string) ($item['name'] ?? '') !== $sourceName) {
                            continue;
                        }
                        if ($sourceVisibilityBefore['hasValue']) {
                            $item['visible'] = $sourceVisibilityBefore['value'];
                        } else {
                            unset($item['visible']);
                        }
                        break;
                    }
                    unset($item);
                }

                $config['tree'] = $tree;
                $config['treeHash'] = hash('sha256', json_encode($tree));
                $config['updatedAt'] = date('c');
                return ['config' => $config, 'error' => null];
            }
        );
        return is_array($result) && ($result['error'] ?? null) === null;
    }

    private static function writeJson(string $path, array $data): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }

        if (basename($path) === 'poff.config.json' || str_ends_with(basename($path), '.config.json')) {
            return class_exists('PoffConfig')
                && PoffConfig::writeMetadataJsonAtomically($path, $data);
        }
        if (is_link($path)) {
            return false;
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return false;
        }
        $temporaryPath = @tempnam($dir, '.poff-json-');
        if (!is_string($temporaryPath) || $temporaryPath === '') {
            return false;
        }

        $existingPermissions = is_file($path) ? @fileperms($path) : false;
        $permissions = is_int($existingPermissions)
            ? ($existingPermissions & 0666)
            : (0666 & ~umask());
        $written = @file_put_contents($temporaryPath, $json, LOCK_EX);
        $ok = $written === strlen($json)
            && @chmod($temporaryPath, $permissions)
            && @rename($temporaryPath, $path);
        if (!$ok) {
            @unlink($temporaryPath);
        }

        return $ok;
    }
}
