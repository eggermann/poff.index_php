<?php
declare(strict_types=1);

trait ConverterInstallation
{
    public static function defaultGrain(): array
    {
        return [
            'id' => 'converter/default',
            'type' => 'converter-grain',
            'name' => 'default',
            'label' => 'Default Converter',
            'folder' => 'src/includes/worktypes/templates/converter/default',
            'templateFolder' => 'src/includes/worktypes/templates/converter/default',
        ];
    }

    public static function ensureDefaultConverterFolder(string $rootDir, string $name): array
    {
        $root = self::normalizeRootDir($rootDir);
        $name = self::normalizeConverterName($name);
        if ($name === '') {
            return self::error('Missing converter name.');
        }

        $targetRelative = 'poff/converters/' . $name;
        $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $targetRelative);
        $grainFiles = self::defaultGrainFiles($name);
        if ($grainFiles === null) {
            return self::error('Default converter grain is missing.');
        }
        $layoutDir = self::ensureConverterInstallDirectories($root, $targetRelative);
        if (!is_string($layoutDir)) {
            return self::error('Converter destination contains an unsafe path.');
        }

        foreach (ConverterStarterAssets::FILES as $file) {
            if (array_key_exists($file, $grainFiles)
                && !self::writeNewConverterFile($layoutDir . DIRECTORY_SEPARATOR . $file, (string) $grainFiles[$file])) {
                return self::error('Failed to safely install converter starter files.');
            }
        }

        $converterJson = $target . DIRECTORY_SEPARATOR . 'converter.json';
        if (!is_file($converterJson)) {
            $definition = self::starterDefinitionForName($name);
            self::writeJson($converterJson, $definition);
        }

        $definition = self::definitionFromFolder($root, $targetRelative);
        return [
            'ok' => $definition !== null,
            'folder' => $targetRelative,
            'definition' => $definition,
        ];
    }

    public static function ensureVisibleConverterFolder(string $rootDir, string $name): array
    {
        $root = self::normalizeRootDir($rootDir);
        try {
            return PoffConfig::withNodeMutationLock(
                $root,
                static fn(): array => self::ensureVisibleConverterFolderLocked($root, $name)
            );
        } catch (RuntimeException) {
            return self::error('Could not lock Node converter creation.');
        }
    }

    /** Caller holds the Node mutation lock for this root. */
    public static function ensureVisibleConverterFolderLocked(string $rootDir, string $name): array
    {
        $root = self::normalizeRootDir($rootDir);
        $name = self::normalizeConverterName($name);
        if ($name === '') {
            return self::error('Missing converter name.');
        }

        $targetRelative = 'converters/' . $name;
        $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $targetRelative);
        $grainFiles = self::defaultGrainFiles($name);
        if ($grainFiles === null) {
            return self::error('Default converter grain is missing.');
        }
        $parent = self::ensureConverterInstallFolder($root, 'converters');
        if ($parent === null || is_link($target) || (file_exists($target) && !is_dir($target))) {
            return self::error('Converter destination contains an unsafe path.');
        }

        $journal = $parent . DIRECTORY_SEPARATOR . self::INSTALL_STAGE_PREFIX . hash('sha256', $name) . '.journal';
        if (!self::recoverConverterInstall($parent, $journal, array_keys($grainFiles))) {
            return self::error('Interrupted Converter installation needs manual recovery.');
        }

        // Creating a normal Work is an explicit mutation, unlike discovery.
        try {
            if (PoffNodeIdentity::read($root) === null) PoffNodeIdentity::ensure($root);
        } catch (Throwable) {
            return self::error('Could not initialize the owning Node identity.');
        }

        if (is_dir($target)) {
            $layout = self::ensureConverterInstallDirectories($root, $targetRelative);
            if ($layout === null || !self::installVisibleConverterFiles($layout, $name, $grainFiles)) {
                return self::error('Failed to safely install converter starter files.');
            }
        } elseif (!self::publishNewVisibleConverter($parent, $name, $journal, $grainFiles)) {
            return self::error('Failed to safely publish the new Converter Work.');
        }

        $definition = self::definitionFromFolder($root, $targetRelative);
        return [
            'ok' => $definition !== null,
            'folder' => $targetRelative,
            'definition' => $definition,
        ];
    }

    private static function installVisibleConverterFiles(string $layout, string $name, array $grainFiles): bool
    {
        foreach ($grainFiles as $file => $contents) {
            if (!self::writeNewConverterFile($layout . DIRECTORY_SEPARATOR . $file, $contents)) {
                return false;
            }
        }

        $configPath = dirname($layout) . DIRECTORY_SEPARATOR . 'poff.config.json';
        if (is_link($configPath)) {
            return false;
        }
        if (is_file($configPath)) {
            return true;
        }
        $config = self::starterFolderConfigForName($name);
        $config['id'] = PoffConfig::newWorkId();
        return self::writeJson($configPath, $config);
    }

    private static function publishNewVisibleConverter(string $parent, string $name, string $journal, array $grainFiles): bool
    {
        $stage = $parent . DIRECTORY_SEPARATOR . self::INSTALL_STAGE_PREFIX . bin2hex(random_bytes(16));
        if (!@mkdir($stage, 0700)) {
            return false;
        }
        $crashHook = $GLOBALS['__poff_converter_install_stage_hook'] ?? null;
        if (is_callable($crashHook)) {
            $crashHook('after-stage-mkdir', $stage);
        }
        if (!self::recordConverterInstallStage($stage, $journal)) {
            @rmdir($stage);
            return false;
        }

        $layout = $stage . DIRECTORY_SEPARATOR . '.layout';
        $target = $parent . DIRECTORY_SEPARATOR . $name;
        try {
            if (!@mkdir($layout, 0755) || !self::installVisibleConverterFiles($layout, $name, $grainFiles)) {
                return false;
            }

            clearstatcache(true, $target);
            return !file_exists($target)
                && !is_link($target)
                && @chmod($stage, 0755 & ~umask())
                && @rename($stage, $target);
        } finally {
            self::recoverConverterInstall($parent, $journal, array_keys($grainFiles));
        }
    }

    private static function recordConverterInstallStage(string $stage, string $journal): bool
    {
        $identity = @lstat($stage);
        if (!is_array($identity) || ($identity['mode'] & 0170000) !== 0040000) {
            return false;
        }
        $record = json_encode([
            'version' => 1,
            'stage' => basename($stage),
            'device' => $identity['dev'],
            'inode' => $identity['ino'],
        ]);
        if (!is_string($record)) {
            return false;
        }
        $temporary = @tempnam(dirname($journal), self::INSTALL_STAGE_PREFIX . 'journal-');
        if (!is_string($temporary) || dirname($temporary) !== dirname($journal)) {
            if (is_string($temporary)) {
                @unlink($temporary);
            }
            return false;
        }
        try {
            return @file_put_contents($temporary, $record, LOCK_EX) === strlen($record)
                && @chmod($temporary, 0600)
                && @rename($temporary, $journal);
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private static function recoverConverterInstall(string $parent, string $journal, array $layoutNames): bool
    {
        clearstatcache(true, $journal);
        if (!file_exists($journal) && !is_link($journal)) {
            return self::recoverOrphanedConverterStages($parent);
        }
        try {
            $contents = PoffConfig::readBoundedRegularFileContents($journal, 512, true);
        } catch (LengthException) {
            return false;
        }
        $record = is_string($contents) ? json_decode($contents, true) : null;
        if (!is_array($record) || ($record['version'] ?? null) !== 1
            || !is_string($record['stage'] ?? null)
            || !preg_match('/^\.poff-converter-[a-f0-9]{32}$/D', $record['stage'])
            || !is_int($record['device'] ?? null) || !is_int($record['inode'] ?? null)) {
            return false;
        }
        $stage = $parent . DIRECTORY_SEPARATOR . $record['stage'];
        clearstatcache(true, $stage);
        if (file_exists($stage) || is_link($stage)) {
            $identity = @lstat($stage);
            if (!is_array($identity) || ($identity['mode'] & 0170000) !== 0040000
                || $identity['dev'] !== $record['device'] || $identity['ino'] !== $record['inode']
                || !self::removeConverterInstallStage($stage, $record['device'], $layoutNames)) {
                return false;
            }
        }
        return !is_link($journal)
            && @unlink($journal)
            && self::recoverOrphanedConverterStages($parent);
    }

    private static function recoverOrphanedConverterStages(string $parent): bool
    {
        $entries = @scandir($parent);
        $parentIdentity = @lstat($parent);
        if (!is_array($entries) || count($entries) > 256
            || !is_array($parentIdentity)
            || (($parentIdentity['mode'] ?? 0) & 0170000) !== 0040000) {
            return false;
        }
        $parentDevice = (int) ($parentIdentity['dev'] ?? -1);

        foreach ($entries as $entry) {
            if (preg_match('/^\.poff-converter-[a-f0-9]{32}$/D', $entry) !== 1) {
                continue;
            }
            $stage = $parent . DIRECTORY_SEPARATOR . $entry;
            $identity = @lstat($stage);
            if (!is_array($identity)
                || (($identity['mode'] ?? 0) & 0170000) !== 0040000
                || (int) ($identity['dev'] ?? -1) !== $parentDevice) {
                return false;
            }
            $stageEntries = @scandir($stage);
            if (!is_array($stageEntries) || count($stageEntries) !== 2 || !@rmdir($stage)) {
                return false;
            }
        }

        return true;
    }

    private static function removeConverterInstallStage(string $stage, int $device, array $layoutNames): bool
    {
        $layout = $stage . DIRECTORY_SEPARATOR . '.layout';
        $files = [];
        $hasLayout = false;
        try {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($entries as $entry) {
                if ($entry->isLink()) {
                    return false;
                }
                if ($entry->getPathname() === $layout && $entry->isDir()) {
                    $identity = @lstat($layout);
                    if (!is_array($identity) || $identity['dev'] !== $device) {
                        return false;
                    }
                    $hasLayout = true;
                    continue;
                }
                $name = $entry->getFilename();
                $expected = $entries->getDepth() === 0
                    ? $name === 'poff.config.json' || preg_match('/^\.poff-config-[a-zA-Z0-9]{6,32}$/D', $name) === 1
                    : $entries->getDepth() === 1 && $entry->getPath() === $layout && in_array($name, $layoutNames, true);
                $identity = $expected ? @lstat($entry->getPathname()) : false;
                if (!is_array($identity) || ($identity['mode'] & 0170000) !== 0100000
                    || $identity['dev'] !== $device || $identity['nlink'] !== 1
                    || count($files) >= count($layoutNames) + 2) {
                    return false;
                }
                $files[] = $entry->getPathname();
            }
        } catch (RuntimeException) {
            return false;
        }
        unset($entries);
        foreach ($files as $file) {
            if (!@unlink($file)) {
                return false;
            }
        }
        return (!$hasLayout || @rmdir($layout)) && @rmdir($stage);
    }

    private static function starterDefinitionForName(string $name): array
    {
        $label = ucwords(str_replace(['-', '_'], ' ', preg_replace('/^convert-/', '', $name) ?: $name));
        $definition = [
            'type' => 'converter',
            'stableId' => 'converter/' . $name,
            'name' => $name,
            'label' => 'Convert ' . $label,
            'description' => 'Converts incoming payloads into browser-readable poff works.',
            'accepts' => ['image/tiff', 'image/*'],
            'outputs' => ['image/webp', 'image/jpeg', 'image/png'],
            'engine' => str_contains($name, 'remote') ? 'remote-node' : (str_contains($name, 'simple') ? 'simple-image' : 'imagemagick'),
            'defaults' => [
                'format' => 'webp',
                'quality' => 'default',
                'saveMode' => 'new-hidden-work',
                'hiddenByDefault' => true,
            ],
            'ui' => self::defaultUi(),
        ];
        $definition['network'] = ['publish' => false];
        if ($name === 'convert-pageoff-remote-image') {
            $definition['engine'] = 'imagemagick';
            $definition['imageProfile'] = 'legacy-remote';
            $definition['formats'] = ['png', 'jpeg', 'webp'];
            $definition['defaults']['format'] = 'png';
        } elseif (in_array($name, ['convert-pageoff-remote-text', 'convert-text-editor'], true)) {
            $editor = $name === 'convert-text-editor';
            $definition['engine'] = 'text-copy';
            $definition['textProfile'] = $editor ? 'editor' : 'remote-text';
            $definition['accepts'] = ['text/*', 'application/json'];
            $definition['outputs'] = $editor
                ? ['application/json', 'text/html', 'text/plain', 'text/markdown'] : ['text/html', 'text/plain'];
            $definition['formats'] = $editor ? ['json', 'html', 'txt', 'md'] : ['html', 'txt'];
            $definition['defaults']['format'] = $editor ? 'source' : 'html';
            $definition['defaults']['saveMode'] = $editor ? 'replace-source-file' : 'new-hidden-work';
            $definition['ui']['format']['options'] = $editor ? ['source', 'json', 'html', 'txt', 'md'] : ['html', 'txt'];
            $definition['ui']['saveMode']['options'] = $editor
                ? ['replace-source-file', 'new-hidden-work', 'temporary-preview-only']
                : ['new-hidden-work', 'replace-generated-work', 'temporary-preview-only'];
        }
        return $definition;
    }

    private static function starterFolderConfigForName(string $name): array
    {
        $label = ucwords(str_replace(['-', '_'], ' ', preg_replace('/^convert-/', '', $name) ?: $name));
        return [
            'title' => 'Convert ' . $label,
            'folderName' => $name,
            'description' => 'Converter app folder. Open this work to configure and run conversions.',
            'work' => [
                'type' => 'converter',
                'template' => 'converter',
                'capabilities' => [
                    'converter' => self::starterDefinitionForName($name),
                ],
            ],
        ];
    }

    private static function defaultGrainFiles(string $name = ''): ?array
    {
        $template = in_array($name, ConverterStarterAssets::NAMES, true) ? $name : 'default';
        $grainDir = self::SOURCE_DIRECTORY . '/worktypes/templates/converter/' . $template;
        // Never patch a partial local package with files from a different release.
        if (!is_dir($grainDir) && !file_exists($grainDir) && !is_link($grainDir)
            && defined('POFF_CONVERTER_STARTERS')) {
            return POFF_CONVERTER_STARTERS[$template] ?? null;
        }
        if (!is_dir($grainDir) || is_link($grainDir)) {
            return null;
        }

        $files = [];
        foreach (ConverterStarterAssets::FILES as $file) {
            $path = $grainDir . DIRECTORY_SEPARATOR . $file;
            if (!is_file($path)) {
                return null;
            }
            $content = self::readBoundedFileContents($path, self::MAX_TEMPLATE_PACKAGE_FILE_BYTES);
            if ($content === null) {
                return null;
            }
            $files[$file] = $content;
        }

        return $files;
    }

    private static function ensureConverterInstallDirectories(string $rootDir, string $relativeFolder): ?string
    {
        $folder = self::ensureConverterInstallFolder($rootDir, $relativeFolder);
        if ($folder === null) {
            return null;
        }

        $layoutDir = $folder . DIRECTORY_SEPARATOR . '.layout';
        if (is_link($layoutDir) || (file_exists($layoutDir) && !is_dir($layoutDir))) {
            return null;
        }
        if (!is_dir($layoutDir) && !@mkdir($layoutDir, 0755) && !is_dir($layoutDir)) {
            return null;
        }
        $resolvedLayoutDir = realpath($layoutDir);
        return !is_link($layoutDir) && $resolvedLayoutDir === $layoutDir ? $resolvedLayoutDir : null;
    }

    private static function ensureConverterInstallFolder(string $rootDir, string $relativeFolder): ?string
    {
        $root = realpath($rootDir);
        $relative = str_replace('\\', '/', trim($relativeFolder, "/\\"));
        if (!is_string($root) || !is_dir($root) || $relative === '') {
            return null;
        }

        $segments = explode('/', $relative);
        if (in_array('', $segments, true) || in_array('.', $segments, true) || in_array('..', $segments, true)) {
            return null;
        }
        if (PoffFilesystemPathPolicy::crossesNodeBoundary($root, $relative)) {
            return null;
        }

        $cursor = rtrim($root, DIRECTORY_SEPARATOR);
        $rootPrefix = $cursor . DIRECTORY_SEPARATOR;
        foreach ($segments as $segment) {
            $cursor .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($cursor) || (file_exists($cursor) && !is_dir($cursor))) {
                return null;
            }
            if (!is_dir($cursor) && !@mkdir($cursor, 0755) && !is_dir($cursor)) {
                return null;
            }
            $resolved = realpath($cursor);
            if (is_link($cursor) || !is_string($resolved) || !str_starts_with($resolved, $rootPrefix)) {
                return null;
            }
            $cursor = $resolved;
        }

        return $cursor;
    }

    private static function writeNewConverterFile(string $path, string $contents): bool
    {
        if (is_link($path)) {
            return false;
        }
        if (is_file($path)) {
            return true;
        }
        if (file_exists($path)) {
            return false;
        }

        $handle = @fopen($path, 'xb');
        if (!is_resource($handle)) {
            return false;
        }
        $written = 0;
        $length = strlen($contents);
        while ($written < $length) {
            $count = @fwrite($handle, substr($contents, $written));
            if (!is_int($count) || $count < 1) {
                fclose($handle);
                @unlink($path);
                return false;
            }
            $written += $count;
        }
        $flushed = @fflush($handle);
        fclose($handle);
        if (!$flushed) {
            @unlink($path);
            return false;
        }

        return true;
    }
}
