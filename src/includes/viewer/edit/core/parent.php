<?php
/**
 * Parent config and tree sync helpers for edit actions.
 */

require_once __DIR__ . '/../../utils.php';

function cmsPromptParentConfig(string $rootDir, string $subjectRelativePath, string $subjectType, string $targetDir): array
{
    $normalizedPath = trim(str_replace('\\', '/', $subjectRelativePath), '/');
    if ($normalizedPath === '') {
        return [];
    }

    $parentRelativePath = dirname($normalizedPath);
    if ($parentRelativePath === '.' || $parentRelativePath === DIRECTORY_SEPARATOR) {
        $parentRelativePath = '';
    }

    $parentDir = $subjectType === 'file' ? $targetDir : dirname($targetDir);
    $rootReal = realpath($rootDir);
    $parentReal = realpath($parentDir);
    if ($rootReal === false || $parentReal === false || !str_starts_with($parentReal, $rootReal)) {
        return [];
    }

    $configPath = PoffConfig::configPath($parentReal);
    if (!is_file($configPath)) {
        return [];
    }

    $parentConfig = PoffConfig::readStoredConfigFile($configPath, PoffConfig::MAX_FOLDER_CONFIG_BYTES);
    if (!is_array($parentConfig)) {
        return [];
    }

    return ['relativePath' => $parentRelativePath, 'config' => $parentConfig];
}

function cmsPromptFolderViewData(string $relativePath, string $fullPath, array $config, array $rootMeta): array
{
    if (!is_dir($fullPath)) {
        return [];
    }

    $configPath = class_exists('PoffConfig') ? PoffConfig::configPath($fullPath) : '';
    $configBytes = $configPath !== '' && is_file($configPath)
        ? (int) (@filesize($configPath) ?: 0)
        : 0;
    $options = function_exists('cmsFolderViewerResourceOptions')
        ? cmsFolderViewerResourceOptions($relativePath, $configBytes)
        : [];

    return buildFolderViewerData($relativePath, $fullPath, $config, $rootMeta, $options);
}

function cmsApplyParentTreeVisible(string $rootDir, string $subjectRelativePath, string $subjectType, string $targetDir, mixed $treeVisible): bool
{
    if (!is_array($treeVisible)) {
        return true;
    }

    $parentPrompt = cmsPromptParentConfig($rootDir, $subjectRelativePath, $subjectType, $targetDir);
    $parentConfig = is_array($parentPrompt['config'] ?? null) ? $parentPrompt['config'] : [];
    if ($parentConfig === [] || !is_array($parentConfig['tree'] ?? null)) {
        return true;
    }

    $visibleKeys = [];
    foreach ($treeVisible as $key) {
        if (is_scalar($key)) {
            $visibleKeys[trim((string) $key, "/\\")] = true;
        }
    }

    $parentDir = $subjectType === 'file' ? $targetDir : dirname($targetDir);
    $parentRelativePath = trim(str_replace('\\', '/', (string) ($parentPrompt['relativePath'] ?? '')), '/');
    try {
        $result = PoffConfig::updateFolderConfig(
            $parentDir,
            static function (array $config) use ($visibleKeys, $parentRelativePath): array {
                $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
                $changed = false;
                foreach ($tree as &$item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $key = trim((string) ($item['path'] ?? $item['name'] ?? ''), "/\\");
                    $name = trim((string) ($item['name'] ?? ''), "/\\");
                    if ($key === '' && $name === '') {
                        continue;
                    }
                    $fullKey = trim($parentRelativePath . '/' . $key, '/');
                    $nextVisible = isset($visibleKeys[$key]) || isset($visibleKeys[$fullKey]) || ($name !== '' && isset($visibleKeys[$name]));
                    if (!array_key_exists('visible', $item) || (bool) $item['visible'] !== $nextVisible) {
                        $item['visible'] = $nextVisible;
                        $changed = true;
                    }
                }
                unset($item);

                if ($changed) {
                    $config['tree'] = $tree;
                    $config['treeHash'] = hash('sha256', json_encode($tree));
                    $config['updatedAt'] = date('c');
                }

                return ['config' => $config, 'error' => null];
            }
        );
        return ($result['error'] ?? null) === null;
    } catch (Throwable) {
        return false;
    }
}

function cmsSyncParentTreeItemMeta(string $rootDir, string $subjectRelativePath, string $subjectType, array $config): bool
{
    $normalizedPath = trim(str_replace('\\', '/', $subjectRelativePath), '/');
    if ($normalizedPath === '') {
        return true;
    }

    $itemName = basename($normalizedPath);
    $parentRelativePath = dirname($normalizedPath);
    if ($parentRelativePath === '.' || $parentRelativePath === DIRECTORY_SEPARATOR) {
        $parentRelativePath = '';
    }

    $parentDir = rtrim($rootDir, DIRECTORY_SEPARATOR);
    if ($parentRelativePath !== '') {
        $parentDir .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $parentRelativePath);
    }
    if (!is_dir($parentDir)) {
        return true;
    }

    try {
        $result = PoffConfig::updateFolderConfig(
            $parentDir,
            static function (array $parentConfig) use ($itemName, $subjectType, $config): array {
                $tree = is_array($parentConfig['tree'] ?? null) ? $parentConfig['tree'] : [];
                $changed = false;
                foreach ($tree as &$item) {
                    if (!is_array($item) || (string) ($item['name'] ?? '') !== $itemName) {
                        continue;
                    }
                    if (isset($config['slug']) && is_string($config['slug']) && trim($config['slug']) !== '') {
                        $item['slug'] = trim($config['slug']);
                        $changed = true;
                    }
                    if (isset($config['title']) && is_string($config['title'])) {
                        $item['title'] = $config['title'];
                        $changed = true;
                    }
                    if (array_key_exists('description', $config) && is_string($config['description'])) {
                        $item['description'] = $config['description'];
                        $changed = true;
                    }
                    if ((string) ($item['type'] ?? '') !== $subjectType) {
                        $item['type'] = $subjectType;
                        $changed = true;
                    }
                    break;
                }
                unset($item);

                if ($changed) {
                    $parentConfig['tree'] = $tree;
                    $parentConfig['treeHash'] = hash('sha256', json_encode($tree));
                    $parentConfig['updatedAt'] = date('c');
                }

                return ['config' => $parentConfig, 'error' => null];
            }
        );
        return ($result['error'] ?? null) === null;
    } catch (Throwable) {
        return false;
    }
}
