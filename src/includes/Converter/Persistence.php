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

        if ($saveMode === 'replace-source-file') {
            if ($rawOutputName !== basename($sourcePath)) {
                return self::error('Replace source file requires output format "same as source".');
            }
            if (!self::mimeAccepted($outputMime, ['application/json', 'text/plain', 'text/markdown', 'text/html'])) {
                return self::error('Replace source file only supports text-like outputs.');
            }
            if (!self::replaceExistingFileAtomically($sourceFullPath, $body)) {
                return self::error('Failed to write source file.');
            }
            return [
                'ok' => true,
                'type' => 'saved-source-file',
                'path' => $sourcePath,
            ];
        }

        if ($saveMode === 'new-hidden-work' || ($saveMode === 'replace-generated-work' && !file_exists($targetPath))) {
            $targetHandle = @fopen($targetPath, 'xb');
            if (!is_resource($targetHandle)) {
                return self::error('Converted work already exists. Choose replace-generated-work to replace a generated result.');
            }
            $written = fwrite($targetHandle, $body);
            fclose($targetHandle);
            if ($written !== strlen($body)) {
                @unlink($targetPath);
                return self::error('Failed to write converted work.');
            }
        } elseif (!self::replaceExistingFileAtomically($targetPath, $body)) {
            return self::error('Failed to write converted work.');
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

        self::upsertFolderTreeEntry($folderDir, $entry, basename($sourcePath), $visibilityMode);
        self::writeGeneratedFileConfig($folderDir, $outputName, $entry, $targetPath);

        return [
            'ok' => true,
            'type' => 'saved-generated-work',
            'path' => trim(dirname($sourcePath), '.') === '' ? $outputName : trim(dirname($sourcePath), '/\\') . '/' . $outputName,
            'entry' => $entry,
        ];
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
    ): void
    {
        if (!class_exists('PoffConfig')) {
            return;
        }
        PoffConfig::updateFolderConfig(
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
    }

    private static function writeGeneratedFileConfig(string $folderDir, string $fileName, array $entry, string $targetPath): void
    {
        if (!class_exists('PoffConfig')) {
            return;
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
        PoffConfig::updateFileConfig($folderDir, $fileName, static function (array $current, ?array $stored) use ($entry, $defaults): array {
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
