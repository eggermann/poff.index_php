<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../../includes/Converter.php';

const MCP_BULK_CONVERT_MAX_ITEMS = 100;
const MCP_BULK_CONVERT_MAX_SOURCE_BYTES = 536870912;
const MCP_BULK_CONVERT_MAX_OUTPUT_BYTES = 536870912;
const MCP_BULK_CONVERT_MAX_DURATION_SECONDS = 240;

function mcpBulkConvertNowNanoseconds(): int
{
    $clock = $GLOBALS['__poff_mcp_bulk_convert_clock'] ?? null;
    return is_callable($clock) ? (int) $clock() : hrtime(true);
}

function mcpBulkConvertOutputFits(int $outputBytes, int $usedBytes): bool
{
    return $outputBytes >= 0
        && $usedBytes >= 0
        && $usedBytes <= MCP_BULK_CONVERT_MAX_OUTPUT_BYTES
        && $outputBytes <= MCP_BULK_CONVERT_MAX_OUTPUT_BYTES - $usedBytes;
}

function mcpConverterStoredSourceWorkId(string $folderDir, string $fileName): string
{
    $configPath = PoffConfig::fileConfigPath($folderDir, $fileName);
    try {
        $storedConfig = PoffConfig::readStoredConfigFile($configPath);
    } catch (LengthException $exception) {
        throw $exception;
    }

    return is_array($storedConfig) ? trim((string) ($storedConfig['id'] ?? '')) : '';
}

function handleConvert(array $opts): array
{
    $rootDir = (string) ($opts['rootDir'] ?? '');
    $payload = is_array($opts['payload'] ?? null) ? $opts['payload'] : [];
    $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
    $sourcePath = trim((string) ($source['path'] ?? ($opts['path'] ?? '')), "/\\");
    $access = mcpEditorAccessState($rootDir, $sourcePath);
    if (!$access['allowed']) {
        return array_merge(['route' => 'convert'], $access);
    }
    if ($sourcePath === '') {
        return ['route' => 'convert', 'ok' => false, 'error' => 'Missing source path.'];
    }

    $file = mcpResolveFileInsideRoot($rootDir, $sourcePath);
    if (!is_string($file)) {
        return ['route' => 'convert', 'ok' => false, 'error' => 'Source file not found.'];
    }

    $source['name'] = $source['name'] ?? basename($file);
    $source['path'] = $sourcePath;
    $source['mimeType'] = $source['mimeType'] ?? (MediaType::detectMimeType($file, basename($file)) ?? '');
    $source['extension'] = $source['extension'] ?? strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $source['size'] = $source['size'] ?? (@filesize($file) ?: 0);
    try {
        $sourceWorkId = mcpConverterStoredSourceWorkId(dirname($file), basename($file));
    } catch (LengthException) {
        return ['route' => 'convert', 'ok' => false, 'error' => 'Could not resolve source Work identity.'];
    }
    if ($sourceWorkId !== '') {
        $source['workId'] = $sourceWorkId;
    }
    $payload['source'] = $source;

    $result = Converter::convert($payload, $rootDir);
    if ($sourceWorkId !== '' && is_array($result['source'] ?? null)) {
        $result['source']['workId'] = $sourceWorkId;
    }
    $result['route'] = 'convert';
    return $result;
}

function handleSaveConvertedWork(array $opts): array
{
    $rootDir = (string) ($opts['rootDir'] ?? '');
    $payload = is_array($opts['payload'] ?? null) ? $opts['payload'] : [];
    $sourcePath = trim((string) ($payload['sourcePath'] ?? ($payload['source']['path'] ?? '')), "/\\");
    $access = mcpEditorAccessState($rootDir, $sourcePath);
    if (!$access['allowed']) {
        return array_merge(['route' => 'save-converted-work'], $access);
    }

    $conversion = is_array($payload['conversion'] ?? null) ? $payload['conversion'] : $payload;
    $result = Converter::saveGeneratedWork($conversion, $rootDir, $sourcePath);
    $result['route'] = 'save-converted-work';
    return $result;
}

function mcpHideMatchingThumbnailEntries(string $folderDir, string $rootDir, string $expectedFolderWorkId): array
{
    if (!class_exists('PoffConfig')) {
        return ['count' => 0, 'error' => 'Poff config unavailable.'];
    }

    $count = 0;
    try {
        $update = PoffConfig::withNodeMutationLock($rootDir, static function () use (
            $folderDir,
            $rootDir,
            $expectedFolderWorkId,
            &$count
        ): array {
            $lockedRoot = realpath($rootDir);
            $lockedFolder = realpath($folderDir);
            if (!is_string($lockedRoot) || !is_string($lockedFolder)
                || ($lockedFolder !== $lockedRoot
                    && !str_starts_with($lockedFolder, rtrim($lockedRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
                return ['error' => 'Conversion folder moved before thumbnail metadata could be updated.'];
            }
            $folderConfig = PoffConfig::readStoredConfigFile(PoffConfig::configPath($lockedFolder));
            if (!is_array($folderConfig)
                || trim((string) ($folderConfig['id'] ?? '')) !== $expectedFolderWorkId) {
                return ['error' => 'Conversion folder moved or changed before thumbnail metadata could be updated.'];
            }

            return PoffConfig::updateFolderConfig(
                $lockedFolder,
                static function (array $config) use (&$count): array {
                    $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
                    $mainStems = [];
                    foreach ($tree as $item) {
                        if (!is_array($item) || (string) ($item['type'] ?? 'file') === 'folder') {
                            continue;
                        }
                        $stem = strtolower(pathinfo((string) ($item['name'] ?? ''), PATHINFO_FILENAME));
                        if ($stem !== '' && preg_match('/^thumb(?:[._ -]+)?(.+)$/i', $stem) !== 1) {
                            $mainStems[$stem] = true;
                        }
                    }

                    foreach ($tree as &$item) {
                        if (!is_array($item) || (string) ($item['type'] ?? 'file') === 'folder') {
                            continue;
                        }
                        $stem = strtolower(pathinfo((string) ($item['name'] ?? ''), PATHINFO_FILENAME));
                        if ($stem === '' || preg_match('/^thumb(?:[._ -]+)?(.+)$/i', $stem, $matches) !== 1) {
                            continue;
                        }
                        $mainStem = strtolower(trim((string) ($matches[1] ?? ''), "._- "));
                        if ($mainStem === '' || !isset($mainStems[$mainStem])) {
                            continue;
                        }
                        $count++;
                        $item['visible'] = false;
                    }
                    unset($item);

                    $config['tree'] = $tree;
                    $config['treeHash'] = hash('sha256', json_encode($tree));
                    $config['updatedAt'] = date('c');

                    return ['config' => $config, 'error' => null];
                }
            );
        });
    } catch (RuntimeException) {
        return ['count' => 0, 'error' => 'Could not acquire the Node mutation lock.'];
    } catch (LengthException) {
        return ['count' => 0, 'error' => 'Folder configuration exceeds the safe read limit.'];
    }

    return ['count' => $count, 'error' => $update['error'] ?? null];
}

function handleBulkConvert(array $opts): array
{
    $rootDir = (string) ($opts['rootDir'] ?? '');
    $payload = is_array($opts['payload'] ?? null) ? $opts['payload'] : [];
    $folderPath = trim((string) ($payload['path'] ?? ''), "/\\");
    $access = mcpEditorAccessState($rootDir, $folderPath);
    if (!$access['allowed']) {
        return array_merge(['route' => 'bulk-convert'], $access);
    }

    $folderDir = mcpResolveDirectoryInsideRoot($rootDir, $folderPath);
    if (!is_string($folderDir)) {
        return ['route' => 'bulk-convert', 'ok' => false, 'error' => 'Folder not found.'];
    }

    $converter = is_array($payload['converter'] ?? null) ? $payload['converter'] : [];
    if (trim((string) ($converter['id'] ?? '')) === '') {
        return ['route' => 'bulk-convert', 'ok' => false, 'error' => 'Choose a converter first.'];
    }

    $format = strtolower(trim((string) ($converter['format'] ?? 'png')));
    $outputExtension = $format === 'jpeg' || $format === 'jpg' ? 'jpg' : $format;
    $requestedMimeType = strtolower(trim((string) ($payload['mimeType'] ?? '')));
    $hideThumbnails = ($payload['hideThumbnails'] ?? false) === true;
    $visibilityMode = strtolower(trim((string) ($payload['visibilityMode'] ?? 'converted-only')));
    if (!in_array($visibilityMode, ['converted-only', 'originals-only', 'both'], true)) {
        return ['route' => 'bulk-convert', 'ok' => false, 'error' => 'Invalid visibility mode.'];
    }

    $folderStat = @lstat($folderDir);
    if (!is_array($folderStat)) {
        return ['route' => 'bulk-convert', 'ok' => false, 'error' => 'Folder changed before conversion.'];
    }
    try {
        $folderConfig = PoffConfig::withNodeMutationLock($rootDir, static function () use (
            $rootDir,
            $folderPath,
            $folderDir,
            $folderStat
        ): array {
            $currentDir = mcpResolveDirectoryInsideRoot($rootDir, $folderPath);
            $currentStat = is_string($currentDir) ? @lstat($currentDir) : false;
            if ($currentDir !== $folderDir || !is_array($currentStat)
                || (int) ($currentStat['dev'] ?? -1) !== (int) ($folderStat['dev'] ?? -2)
                || (int) ($currentStat['ino'] ?? -1) !== (int) ($folderStat['ino'] ?? -2)) {
                throw new RuntimeException('Folder changed before conversion.');
            }
            return PoffConfig::ensure($currentDir);
        });
    } catch (LengthException $exception) {
        return ['route' => 'bulk-convert', 'ok' => false, 'error' => $exception->getMessage()];
    } catch (RuntimeException) {
        return ['route' => 'bulk-convert', 'ok' => false, 'error' => 'Could not persist conversion Folder identity.'];
    }
    $tree = is_array($folderConfig['tree'] ?? null) ? $folderConfig['tree'] : [];
    $generatedNames = [];
    foreach ($tree as $item) {
        if (is_array($item) && ($item['generated'] ?? false) === true) {
            $generatedNames[(string) ($item['name'] ?? '')] = true;
        }
    }

    try {
        $directory = new FilesystemIterator($folderDir, FilesystemIterator::SKIP_DOTS);
    } catch (Throwable) {
        return ['route' => 'bulk-convert', 'ok' => false, 'error' => 'Could not read conversion folder.'];
    }
    $entryLimit = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_ITEMS : 5000;
    $entriesSeen = 0;
    $names = [];
    try {
        foreach ($directory as $fileInfo) {
            $entriesSeen++;
            if ($entriesSeen > $entryLimit) {
                return ['route' => 'bulk-convert', 'ok' => false, 'error' => 'Folder exceeds the bulk conversion entry limit.'];
            }
            $name = $fileInfo->getFilename();
            if ($name === ''
                || $name[0] === '.'
                || in_array(strtolower($name), ['poff.config.json', 'poff.config.toon'], true)
                || !$fileInfo->isFile()
                || isset($generatedNames[$name])) {
                continue;
            }
            $names[] = $name;
        }
    } catch (Throwable) {
        return ['route' => 'bulk-convert', 'ok' => false, 'error' => 'Could not read conversion folder.'];
    }
    natcasesort($names);
    $names = array_slice(array_values($names), 0, MCP_BULK_CONVERT_MAX_ITEMS);

    $sources = [];
    $totalSourceBytes = 0;
    foreach ($names as $name) {
        $fullPath = $folderDir . DIRECTORY_SEPARATOR . $name;
        $mimeType = MediaType::detectMimeType($fullPath, $name) ?? '';
        if ($requestedMimeType !== '' && strtolower($mimeType) !== $requestedMimeType) {
            continue;
        }

        $size = @filesize($fullPath);
        if (!is_int($size) || $size < 0) {
            return ['route' => 'bulk-convert', 'ok' => false, 'error' => 'Could not measure a bulk conversion source.'];
        }
        if ($size > Converter::MAX_SOURCE_BYTES) {
            return ['route' => 'bulk-convert', 'ok' => false, 'error' => 'A bulk conversion source exceeds the per-file size limit.'];
        }
        if ($size > MCP_BULK_CONVERT_MAX_SOURCE_BYTES - $totalSourceBytes) {
            return ['route' => 'bulk-convert', 'ok' => false, 'error' => 'Bulk conversion exceeds the total source byte limit.'];
        }

        $totalSourceBytes += $size;
        $sources[] = ['name' => $name, 'mimeType' => $mimeType, 'size' => $size];
    }

    $converted = [];
    $skipped = [];
    $failed = [];
    $totalOutputBytes = 0;
    $batchStartedAt = mcpBulkConvertNowNanoseconds();
    foreach ($sources as $bulkSource) {
        $name = $bulkSource['name'];
        $relativePath = trim($folderPath . '/' . $name, '/');
        if (mcpBulkConvertNowNanoseconds() - $batchStartedAt
            >= MCP_BULK_CONVERT_MAX_DURATION_SECONDS * 1000000000) {
            $failed[] = [
                'path' => $folderPath,
                'error' => 'Bulk conversion time limit reached; remaining sources were not started.',
            ];
            break;
        }
        $fullPath = $folderDir . DIRECTORY_SEPARATOR . $name;
        $mimeType = $bulkSource['mimeType'];
        $source = [
            'name' => $name,
            'path' => $relativePath,
            'mimeType' => $mimeType,
            'extension' => strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            'size' => $bulkSource['size'],
        ];
        try {
            $sourceWorkId = mcpConverterStoredSourceWorkId($folderDir, $name);
        } catch (LengthException) {
            $failed[] = ['path' => $relativePath, 'error' => 'Could not resolve source Work identity.'];
            continue;
        }
        if ($sourceWorkId !== '') {
            $source['workId'] = $sourceWorkId;
        }
        $itemConverter = array_merge($converter, ['format' => $format]);
        $conversion = Converter::convert([
            'source' => $source,
            'converter' => $itemConverter,
            'target' => [
                'folder' => $folderPath,
                'saveAs' => pathinfo($name, PATHINFO_FILENAME) . '.' . $outputExtension,
                'mode' => 'replace-generated-work',
                'visibilityMode' => $visibilityMode,
            ],
        ], $rootDir);
        if (($conversion['ok'] ?? false) !== true) {
            $error = (string) ($conversion['error'] ?? 'Conversion failed.');
            if (str_contains(strtolower($error), 'not accepted')) {
                $skipped[] = ['path' => $relativePath, 'reason' => $error];
            } else {
                $failed[] = ['path' => $relativePath, 'error' => $error];
            }
            continue;
        }
        if ($sourceWorkId !== '' && is_array($conversion['source'] ?? null)) {
            $conversion['source']['workId'] = $sourceWorkId;
        }
        $outputSize = $conversion['output']['size'] ?? null;
        if (!is_int($outputSize)) {
            $failed[] = ['path' => $relativePath, 'error' => 'Converted output size is invalid.'];
            continue;
        }
        if (!mcpBulkConvertOutputFits($outputSize, $totalOutputBytes)) {
            $failed[] = ['path' => $relativePath, 'error' => 'Bulk conversion exceeds the total output byte limit.'];
            break;
        }
        $totalOutputBytes += $outputSize;
        $conversion['target'] = [
            'folder' => $folderPath,
            'saveAs' => pathinfo($name, PATHINFO_FILENAME) . '.' . $outputExtension,
            'mode' => 'replace-generated-work',
            'visibilityMode' => $visibilityMode,
        ];
        $saved = Converter::saveGeneratedWork($conversion, $rootDir, $relativePath);
        if (($saved['ok'] ?? false) !== true) {
            $failed[] = ['path' => $relativePath, 'error' => (string) ($saved['error'] ?? 'Saving failed.')];
            continue;
        }
        $converted[] = [
            'sourcePath' => $relativePath,
            'outputPath' => (string) ($saved['path'] ?? ''),
        ];
    }

    $thumbnailResult = $hideThumbnails
        ? mcpHideMatchingThumbnailEntries($folderDir, $rootDir, trim((string) ($folderConfig['id'] ?? '')))
        : ['count' => 0, 'error' => null];
    if (is_string($thumbnailResult['error'] ?? null) && $thumbnailResult['error'] !== '') {
        $failed[] = ['path' => $folderPath, 'error' => $thumbnailResult['error']];
    }

    return [
        'route' => 'bulk-convert',
        'ok' => $failed === [],
        'convertedCount' => count($converted),
        'skippedCount' => count($skipped),
        'failedCount' => count($failed),
        'visibilityMode' => $visibilityMode,
        'hiddenThumbnailCount' => (int) ($thumbnailResult['count'] ?? 0),
        'converted' => $converted,
        'skipped' => $skipped,
        'failed' => $failed,
    ];
}
