<?php
declare(strict_types=1);

trait ConverterDiscovery
{
    public static function definitions(string $rootDir = ''): array
    {
        return self::discover($rootDir);
    }

    public static function discover(string $rootDir): array
    {
        // Public compatibility projection: historical legacy-ID precedence.
        return self::discoverySnapshot($rootDir)['legacy'];
    }

    private static function discoverySnapshot(string $rootDir): array
    {
        $root = self::normalizeRootDir($rootDir);
        $scan = [];
        $ordinary = self::discoverWorkCapabilities($root, $scan);
        $knownFolders = [];
        foreach ($ordinary as $definition) {
            $knownFolders[(string) $definition['folder']] = $definition;
        }
        $legacy = [];
        $workDefinitions = [];
        $rememberWork = static function (array $definition) use (&$workDefinitions): void {
            $identity = $definition['workIdentity'] ?? null;
            if (is_array($identity) && trim((string) ($identity['nodeId'] ?? '')) !== ''
                && trim((string) ($identity['workId'] ?? '')) !== '') {
                $workDefinitions[(string) $definition['folder']] = $definition;
            }
        };
        foreach (['poff/converters', 'converters', '.converters'] as $relativeDir) {
            foreach (self::directoryDefinitions($root, $relativeDir, $knownFolders, $scan) as $definition) {
                $legacy[$definition['id']] = $definition;
                $rememberWork($definition);
            }
        }
        foreach ($ordinary as $definition) {
            $legacy[$definition['id']] ??= $definition;
            $rememberWork($definition);
        }
        foreach ([self::discoverBundledConverterGrains($root, $scan), self::legacyDefinitions()] as $adapter) {
            foreach ($adapter as $id => $definition) $legacy[$id] ??= $definition;
        }

        // Distinct Works never compete for a display/name ID. Physical duplicate
        // records are collapsed; duplicate stable pairs remain disabled records.
        $identityCounts = [];
        foreach ($workDefinitions as $definition) {
            $key = json_encode($definition['workIdentity']);
            $identityCounts[$key] = ($identityCounts[$key] ?? 0) + 1;
        }
        foreach ($workDefinitions as $definition) {
            $identity = $definition['workIdentity'];
            $scan['workIds'][$identity['workId']]['folder:' . $definition['folder']] = true;
        }
        foreach ($workDefinitions as $definition) {
            $identity = $definition['workIdentity'];
            $identityCounts[json_encode($identity)] = count($scan['workIds'][$identity['workId']]);
        }
        $catalog = [];
        foreach (array_merge(array_values($legacy), array_values($workDefinitions)) as $definition) {
            $folder = (string) ($definition['folder'] ?? '');
            $identity = $definition['workIdentity'] ?? null;
            $isWork = isset($workDefinitions[$folder]) && is_array($identity)
                && $identity === $workDefinitions[$folder]['workIdentity'];
            if (!$isWork && isset($workDefinitions[$folder]) && ($definition['source'] ?? '') === 'legacy-static') continue;
            if (($definition['grain'] ?? false) && ($definition['engine'] ?? '') === 'remote-node') {
                $definition['enabled'] = false;
                $definition['disabledReason'] = 'Install an owner Converter Work or explicitly configure its provider through the JSON Node API.';
            }
            $key = $isWork ? 'work:' . json_encode($identity) . ':' . $folder : 'legacy:' . $definition['id'];
            if ($isWork && $identityCounts[json_encode($identity)] > 1) {
                $definition['enabled'] = false;
                $definition['disabledReason'] = 'Converter Work identity is ambiguous.';
            }
            $catalog[$key] ??= $definition;
        }
        return ['legacy' => $legacy, 'catalog' => $catalog, 'metrics' => array_intersect_key(
            $scan, array_flip(['workEnumerations', 'directoryReads', 'entries', 'configReads', 'configBytes', 'nodeIdentityReads', 'trustedImplementationChecks'])
        )];
    }

    private static function discoverWorkCapabilities(string $root, array &$scan): array
    {
        return array_values(array_filter(PoffConfig::findWorkLocations(
            $root,
            false,
            static function (array $location, ?array $metadata) use ($root, &$scan): ?array {
                if (($location['type'] ?? '') !== 'folder' || ($location['path'] ?? '') === '') return null;
                return self::readFolderDefinition($root, (string) $location['path'], $metadata, $scan);
            },
            $scan
        ), static fn($definition): bool => is_array($definition)));
    }

    public static function discoverInDirectory(string $rootDir, string $relativeDir): array
    {
        $definitions = [];
        foreach (self::directoryDefinitions($rootDir, $relativeDir) as $definition) {
            $definitions[$definition['id']] = $definition;
        }
        return $definitions;
    }

    private static function directoryDefinitions(string $rootDir, string $relativeDir, array $knownFolders = [], ?array &$scan = null): array
    {
        $root = self::normalizeRootDir($rootDir);
        $relativeDir = trim(str_replace('\\', '/', $relativeDir), '/');
        if (PoffFilesystemPathPolicy::crossesNodeBoundary($root, $relativeDir)) {
            return [];
        }
        $base = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeDir);
        if (!is_dir($base)) {
            return [];
        }

        $cursor = $root;
        foreach (array_filter(explode('/', $relativeDir), static fn(string $part): bool => $part !== '') as $part) {
            if ($part === '.' || $part === '..' || str_contains($part, "\0")) return [];
            $cursor .= DIRECTORY_SEPARATOR . $part;
            if (is_link($cursor)) return [];
        }

        $scan ??= [];
        $definitions = [];
        foreach (self::boundedDirectoryNames($base, $scan) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $folder = $relativeDir . '/' . $entry;
            $definition = $knownFolders[$folder] ?? self::readFolderDefinition($root, $folder, null, $scan);
            if ($definition !== null) {
                $definitions[] = $definition;
            }
        }
        return $definitions;
    }

    public static function definitionFromFolder(string $rootDir, string $folder): ?array
    {
        return self::readFolderDefinition($rootDir, $folder);
    }

    private static function readFolderDefinition(string $rootDir, string $folder, ?array $workConfig = null, ?array &$scan = null): ?array
    {
        $root = self::normalizeRootDir($rootDir);
        $relativeFolder = trim(str_replace('\\', '/', $folder), '/');
        if (str_starts_with(basename($relativeFolder), self::INSTALL_STAGE_PREFIX)) {
            return null;
        }
        if (PoffFilesystemPathPolicy::crossesNodeBoundary($root, $relativeFolder)) {
            return null;
        }
        $fullFolder = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeFolder);
        $resolvedRoot = realpath($root);
        $resolvedFolder = realpath($fullFolder);
        if (
            is_link($fullFolder)
            || !is_dir($fullFolder)
            || !is_string($resolvedRoot)
            || !is_string($resolvedFolder)
            || !str_starts_with($resolvedFolder, rtrim($resolvedRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
        ) {
            return null;
        }

        $configPath = $fullFolder . DIRECTORY_SEPARATOR . 'poff.config.json';
        if (is_link($configPath)) {
            return null;
        }
        $scan ??= [];
        try {
            $workConfig ??= PoffConfig::readWorkDiscoveryConfig($configPath, $scan);
        } catch (LengthException $error) {
            // Preserve single-definition oversized-file rejection; aggregate
            // discovery exhaustion must propagate to the JSON 413 boundary.
            if (($scan['configBytes'] ?? 0) > 0) throw $error;
            return null;
        }
        $work = is_array($workConfig) && is_array($workConfig['work'] ?? null)
            ? $workConfig['work']
            : [];
        $capabilities = is_array($work['capabilities'] ?? null) ? $work['capabilities'] : [];
        $workConverter = is_array($capabilities['converter'] ?? null) ? $capabilities['converter'] : null;
        $workType = strtolower(trim((string) ($work['type'] ?? '')));

        $definitionPath = $fullFolder . DIRECTORY_SEPARATOR . 'converter.json';
        if (is_link($definitionPath)) {
            return null;
        }
        $legacyDefinition = self::readBoundedJsonFile($definitionPath, self::MAX_DEFINITION_JSON_BYTES, $scan);
        if (
            is_array($legacyDefinition)
            && strtolower((string) ($legacyDefinition['type'] ?? 'converter')) !== 'converter'
        ) {
            if ($workConverter === null && $workType !== 'converter') {
                return null;
            }
            $legacyDefinition = null;
        }
        if ($workConverter === null && !is_array($legacyDefinition) && $workType !== 'converter') {
            return null;
        }

        $decoded = self::worktypeConverterDefinition();
        foreach ([$legacyDefinition, $workConverter] as $capabilityOverride) {
            if (is_array($capabilityOverride)) {
                if (array_key_exists('outputs', $capabilityOverride) && !array_key_exists('formats', $capabilityOverride)) {
                    $decoded['formats'] = [];
                }
                $decoded = self::mergeConverterCapability($decoded, $capabilityOverride);
            }
        }

        $folderName = basename($relativeFolder);
        $stableId = trim((string) ($decoded['stableId'] ?? ($legacyDefinition['stableId'] ?? '')));
        $decoded['id'] = $stableId !== ''
            ? self::normalizeConverterId($stableId)
            : 'converter/' . self::normalizeConverterName($folderName);
        $decoded['name'] = self::normalizeConverterName((string) ($decoded['name'] ?? $folderName));
        $decoded['folder'] = $relativeFolder;
        $decoded['templateFolder'] = $relativeFolder . '/.layout';
        $decoded['source'] = $decoded['source'] ?? 'folder';

        $definition = self::converterDefinition($decoded);
        $definition['workIdentity'] = self::folderWorkIdentity($root, is_array($workConfig) ? $workConfig : null, $scan);
        $definition['trustedExecutable'] = false;
        if (($definition['engine'] ?? '') === 'trusted-php') {
            $trustKey = json_encode([$root, $definition['workIdentity'], $definition['execution']]);
            if (!array_key_exists($trustKey, $scan['trustedChecks'] ?? [])) {
                $scan['trustedChecks'][$trustKey] = self::trustedPhpImplementation($definition, $root) !== null;
                $scan['trustedImplementationChecks'] = ($scan['trustedImplementationChecks'] ?? 0) + 1;
            }
            $definition['trustedExecutable'] = $scan['trustedChecks'][$trustKey];
        }
        if (($definition['engine'] ?? '') === 'trusted-php' && !$definition['trustedExecutable']) {
            $definition['enabled'] = false;
            $definition['disabledReason'] = 'Trusted PHP implementation is not installed or its hash does not match.';
        }
        return $definition;
    }

    private static function worktypeConverterDefinition(): array
    {
        if (!class_exists('Worktype')) {
            return [];
        }
        try {
            $worktype = Worktype::definition('converter');
        } catch (Throwable $error) {
            return [];
        }

        $capability = [];
        foreach (['description', 'accepts', 'outputs', 'formats', 'formatMimeTypes', 'engine', 'defaults', 'ui'] as $key) {
            if (array_key_exists($key, $worktype)) {
                $capability[$key] = $worktype[$key];
            }
        }
        return $capability;
    }

    private static function mergeConverterCapability(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (in_array($key, ['defaults', 'ui'], true) && is_array($value)) {
                $base[$key] = array_replace(
                    is_array($base[$key] ?? null) ? $base[$key] : [],
                    $value
                );
                continue;
            }
            $base[$key] = $value;
        }
        return $base;
    }

    private static function discoverBundledConverterGrains(string $rootDir, ?array &$scan = null): array
    {
        $base = self::SOURCE_DIRECTORY . '/worktypes/templates/converter';
        if (!is_dir($base)) {
            return [];
        }
        $root = self::normalizeRootDir($rootDir);
        $relativeBase = self::relativePathFromRoot($root, $base);
        if ($relativeBase === '') {
            $relativeBase = 'worktypes/templates/converter';
        }

        $scan ??= [];
        $definitions = [];
        foreach (self::boundedDirectoryNames($base, $scan) as $entry) {
            if ($entry === '.' || $entry === '..' || $entry === 'default') {
                continue;
            }
            $folder = $base . DIRECTORY_SEPARATOR . $entry;
            $definitionPath = $folder . DIRECTORY_SEPARATOR . 'converter.json';
            if (is_link($folder) || !is_dir($folder) || is_link($definitionPath) || !is_file($definitionPath)) {
                continue;
            }
            $decoded = self::readBoundedJsonFile($definitionPath, self::MAX_DEFINITION_JSON_BYTES, $scan);
            if (!is_array($decoded)) {
                continue;
            }
            $decoded['id'] = 'converter/' . self::normalizeConverterName($entry);
            $decoded['name'] = self::normalizeConverterName((string) ($decoded['name'] ?? $entry));
            $decoded['folder'] = $relativeBase . '/' . $entry;
            $decoded['templateFolder'] = $relativeBase . '/' . $entry;
            $decoded['source'] = 'bundled-grain';
            $decoded['grain'] = true;
            $definition = self::converterDefinition($decoded);
            $definitions[(string) $definition['id']] = $definition;
        }

        return $definitions;
    }

    private static function boundedDirectoryNames(string $directory, ?array &$scan = null): array
    {
        $scan ??= [];
        return PoffConfig::readWorkDiscoveryDirectory($directory, $scan);
    }

    private static function readBoundedJsonFile(string $path, int $maxBytes, ?array &$scan = null): ?array
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
        $scan ??= [];
        if (array_key_exists($path, $scan['configs'] ?? [])) return $scan['configs'][$path];
        $stream = @fopen($path, 'rb');
        if (!is_resource($stream)) {
            return null;
        }
        try {
            $stat = fstat($stream);
            if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
                return null;
            }
            $contents = stream_get_contents($stream, max(0, $maxBytes) + 1);
        } finally {
            fclose($stream);
        }
        if (!is_string($contents) || strlen($contents) > max(0, $maxBytes)) {
            return null;
        }
        if (($scan['configBytes'] ?? 0) + strlen($contents) > PoffConfig::MAX_FOLDER_TOTAL_CONFIG_BYTES) {
            throw new LengthException('Converter metadata exceeds the aggregate discovery limit.');
        }
        $scan['configBytes'] = ($scan['configBytes'] ?? 0) + strlen($contents);
        $scan['configReads'] = ($scan['configReads'] ?? 0) + 1;
        $decoded = json_decode($contents, true);
        return $scan['configs'][$path] = is_array($decoded) ? $decoded : null;
    }

    private static function legacyDefinitions(): array
    {
        $imagemagickEnabled = self::imagemagickAvailable();
        $imagemagickReason = $imagemagickEnabled
            ? ''
            : 'Imagick extension missing; ImageMagick CLI requires POFF_ENABLE_IMAGEMAGICK_CLI=1 and proc_open.';

        return [
            'converter/convert-image' => self::converterDefinition([
                'name' => 'convert-image',
                'label' => 'Convert Image',
                'engine' => 'imagemagick',
                'folder' => 'poff/converters/convert-image',
                'templateFolder' => 'poff/converters/convert-image/.layout',
                'accepts' => ['image/tiff', 'image/*'],
                'outputs' => ['image/webp', 'image/jpeg', 'image/png'],
                'formats' => ['webp', 'jpeg', 'png'],
                'enabled' => $imagemagickEnabled,
                'disabledReason' => $imagemagickReason,
                'defaults' => [
                    'quality' => 'default',
                    'format' => 'webp',
                    'resize' => null,
                    'stripMetadata' => true,
                    'background' => 'white',
                    'saveMode' => 'new-hidden-work',
                    'hiddenByDefault' => true,
                ],
                'source' => 'legacy-static',
            ]),
            'converter/convert-imagemagick' => self::converterDefinition([
                'name' => 'convert-imagemagick',
                'label' => 'Convert ImageMagick',
                'engine' => 'imagemagick',
                'folder' => 'poff/converters/convert-imagemagick',
                'templateFolder' => 'poff/converters/convert-imagemagick/.layout',
                'accepts' => ['image/tiff', 'image/*'],
                'outputs' => ['image/webp', 'image/jpeg', 'image/png'],
                'formats' => ['webp', 'jpeg', 'png'],
                'enabled' => $imagemagickEnabled,
                'disabledReason' => $imagemagickReason,
                'defaults' => [
                    'quality' => 'default',
                    'format' => 'webp',
                    'resize' => null,
                    'stripMetadata' => true,
                    'background' => 'white',
                    'saveMode' => 'new-hidden-work',
                    'hiddenByDefault' => true,
                ],
                'source' => 'legacy-static',
            ]),
            'converter/convert-simple-image' => self::converterDefinition([
                'name' => 'convert-simple-image',
                'label' => 'Convert Simple Image',
                'engine' => 'simple-image',
                'folder' => 'poff/converters/convert-simple-image',
                'templateFolder' => 'poff/converters/convert-simple-image/.layout',
                'accepts' => ['image/*'],
                'outputs' => ['image/webp', 'image/jpeg', 'image/png'],
                'formats' => ['webp', 'jpeg', 'png'],
                'enabled' => $imagemagickEnabled,
                'disabledReason' => $imagemagickReason,
                'defaults' => [
                    'quality' => 'default',
                    'format' => 'webp',
                    'saveMode' => 'new-hidden-work',
                    'hiddenByDefault' => true,
                ],
                'source' => 'legacy-static',
            ]),
            'converter/convert-remote-node' => self::converterDefinition([
                'name' => 'convert-remote-node',
                'label' => 'Convert Remote Node',
                'engine' => 'remote-node',
                'folder' => 'poff/converters/convert-remote-node',
                'templateFolder' => 'poff/converters/convert-remote-node/.layout',
                'accepts' => ['image/tiff', 'image/*'],
                'outputs' => ['image/webp', 'image/jpeg', 'image/png'],
                'formats' => ['webp', 'jpeg', 'png'],
                'enabled' => true,
                'defaults' => [
                    'quality' => 'default',
                    'format' => 'webp',
                    'saveMode' => 'new-hidden-work',
                    'hiddenByDefault' => true,
                ],
                'source' => 'legacy-static',
            ]),
            'converter/convert-text' => self::converterDefinition([
                'name' => 'convert-text',
                'label' => 'Convert Text',
                'engine' => 'text-copy',
                'folder' => 'poff/converters/convert-text',
                'templateFolder' => 'poff/converters/convert-text/.layout',
                'accepts' => ['text/plain', 'text/*'],
                'outputs' => ['text/plain'],
                'formats' => ['txt'],
                'enabled' => true,
                'defaults' => [
                    'quality' => 'default',
                    'format' => 'txt',
                    'saveMode' => 'new-hidden-work',
                    'hiddenByDefault' => true,
                ],
                'ui' => [
                    'format' => [
                        'type' => 'select',
                        'label' => 'Output format',
                        'options' => ['txt'],
                    ],
                    'quality' => [
                        'type' => 'select',
                        'label' => 'Quality',
                        'options' => ['preview', 'default', 'archival', 'small-web'],
                    ],
                ],
                'source' => 'legacy-static',
            ]),
        ];
    }

    public static function availableFor(string $mimeType, string $kind, string $extension, string $rootDir = ''): array
    {
        $mime = strtolower(trim($mimeType));
        $kind = strtolower(trim($kind));
        $extension = strtolower(trim($extension, '. '));
        if ($mime === '' && $extension !== '') {
            $mime = MediaType::mimeFromExtension($extension);
        }

        $available = [];
        foreach (self::discoverySnapshot($rootDir)['catalog'] as $definition) {
            if (!self::matches($definition, $mime, $kind, $extension)) {
                continue;
            }
            $available[] = $definition;
        }

        return $available;
    }

    public static function offerableFor(string $mimeType, string $kind, string $extension, string $rootDir = ''): array
    {
        return array_values(array_filter(
            self::availableFor($mimeType, $kind, $extension, $rootDir),
            static fn(array $definition): bool => self::canOffer($definition)
                && self::networkPublicationEnabled($definition)
        ));
    }
}
