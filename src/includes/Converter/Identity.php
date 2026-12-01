<?php
declare(strict_types=1);

trait ConverterIdentity
{
    private static function folderWorkIdentity(string $rootDir, ?array $metadata, array &$scan): ?array
    {
        // Identity and capability must come from the same bounded config read.
        $workId = is_array($metadata) ? trim((string) ($metadata['id'] ?? '')) : '';
        if ($workId === '') {
            return null;
        }

        if (!array_key_exists('nodeId', $scan)) {
            try {
                $scan['nodeId'] = class_exists('PoffNodeIdentity') ? PoffNodeIdentity::read($rootDir) : null;
            } catch (Throwable) {
                $scan['nodeId'] = null;
            }
            $scan['nodeIdentityReads'] = ($scan['nodeIdentityReads'] ?? 0) + 1;
        }
        $nodeId = $scan['nodeId'];
        return is_string($nodeId) && $nodeId !== '' ? ['nodeId' => $nodeId, 'workId' => $workId] : null;
    }

    public static function definition(string $id, string $rootDir = ''): ?array
    {
        $selected = self::normalizeSelectedConverter(['id' => $id]);
        $definitions = self::definitions($rootDir);
        $normalizedId = self::normalizeConverterId((string) ($selected['id'] ?? $id));
        if ($normalizedId !== '' && isset($definitions[$normalizedId])) {
            return $definitions[$normalizedId];
        }
        $normalizedName = self::normalizeConverterName($id);
        foreach ($definitions as $definition) {
            if ((string) ($definition['name'] ?? '') === $normalizedName) {
                return $definition;
            }
        }
        return null;
    }

    public static function definitionForSelection(array $converter, string $rootDir = ''): ?array
    {
        if (($converter['engine'] ?? '') === 'remote-node' || is_array($converter['node'] ?? null)) return null;
        return self::definitionForReference($converter, $rootDir);
    }

    private static function definitionForReference(array $converter, string $rootDir): ?array
    {
        if (!array_key_exists('workIdentity', $converter) || $converter['workIdentity'] === null) {
            return self::definition((string) ($converter['id'] ?? $converter['name'] ?? ''), $rootDir);
        }
        if (!is_array($converter['workIdentity'])) {
            return null;
        }

        $nodeId = trim((string) ($converter['workIdentity']['nodeId'] ?? ''));
        $workId = trim((string) ($converter['workIdentity']['workId'] ?? ''));
        if ($nodeId === '' || $workId === '') {
            return null;
        }

        if (!class_exists('PoffConfig') || !class_exists('PoffNodeIdentity')
            || PoffNodeIdentity::read($rootDir) !== $nodeId) {
            return null;
        }
        $scan = [];
        $locations = PoffConfig::findWorkLocationsById($rootDir, $workId, true, $scan);
        $matches = [];
        foreach ($locations as $location) {
            if (($location['type'] ?? '') !== 'folder' || ($location['path'] ?? '') === '') return null;
            $path = (string) $location['path'];
            $matches[$path] = self::readFolderDefinition($rootDir, $path, null, $scan);
        }
        foreach (['poff/converters', 'converters', '.converters'] as $directory) {
            foreach (self::directoryDefinitions($rootDir, $directory, [], $scan) as $definition) {
                if (($definition['workIdentity']['nodeId'] ?? '') === $nodeId
                    && ($definition['workIdentity']['workId'] ?? '') === $workId) {
                    $matches[(string) $definition['folder']] = $definition;
                }
            }
        }
        if (count($matches) !== 1) return null;
        $definition = reset($matches);
        $identity = $definition['workIdentity'] ?? null;
        return is_array($identity) && ($identity['nodeId'] ?? '') === $nodeId && ($identity['workId'] ?? '') === $workId
            ? $definition : null;
    }

    public static function defaultOptions(string $id, string $rootDir = ''): array
    {
        $definition = self::definition($id, $rootDir);
        return is_array($definition) && is_array($definition['defaults'] ?? null) ? $definition['defaults'] : [];
    }

    public static function templatePackage(array|string $converter, string $rootDir = ''): ?array
    {
        // Provider selection never loads a similarly named local template or code.
        if (is_array($converter)
            && (($converter['engine'] ?? '') === 'remote-node' || is_array($converter['node'] ?? null))) {
            return null;
        }
        $definition = is_array($converter)
            ? self::definitionForSelection($converter, $rootDir)
            : self::definition((string) $converter, $rootDir);
        if ($definition === null) {
            return null;
        }

        $root = self::normalizeRootDir($rootDir);
        $templateFolder = trim(str_replace('\\', '/', (string) ($definition['templateFolder'] ?? '')), '/');
        if ($templateFolder === '') {
            return null;
        }

        $cursor = $root;
        foreach (explode('/', $templateFolder) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') return null;
            $cursor .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($cursor)) return null;
        }
        $absoluteFolder = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $templateFolder);
        if (!is_dir($absoluteFolder)) {
            return null;
        }

        $template = self::readTemplatePackageFile($absoluteFolder, 'template.hbs');
        if ($template === null || trim($template) === '') {
            return null;
        }

        return [
            'directory' => $templateFolder,
            'template' => $template,
            'workTemplate' => self::readTemplatePackageFile($absoluteFolder, 'work.hbs') ?? '',
            'externalTemplate' => self::readTemplatePackageFile($absoluteFolder, 'external.hbs') ?? '',
            'css' => self::readTemplatePackageFile($absoluteFolder, 'style.css') ?? '',
            'js' => self::readTemplatePackageFile($absoluteFolder, 'script.js') ?? '',
        ];
    }

    private static function readTemplatePackageFile(string $absoluteFolder, string $fileName): ?string
    {
        $path = rtrim($absoluteFolder, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($fileName, '/');
        return self::readBoundedFileContents($path, self::MAX_TEMPLATE_PACKAGE_FILE_BYTES);
    }
}
