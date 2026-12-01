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

        foreach (['template.hbs', 'work.hbs', 'external.hbs', 'style.css', 'script.js'] as $file) {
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
        $layoutDir = self::ensureConverterInstallDirectories($root, $targetRelative);
        if (!is_string($layoutDir)) {
            return self::error('Converter destination contains an unsafe path.');
        }

        // Creating a normal Work is an explicit mutation, unlike discovery.
        try {
            if (PoffNodeIdentity::read($root) === null) PoffNodeIdentity::ensure($root);
        } catch (Throwable) {
            return self::error('Could not initialize the owning Node identity.');
        }

        foreach (['template.hbs', 'work.hbs', 'external.hbs', 'style.css', 'script.js'] as $file) {
            if (array_key_exists($file, $grainFiles)
                && !self::writeNewConverterFile($layoutDir . DIRECTORY_SEPARATOR . $file, (string) $grainFiles[$file])) {
                return self::error('Failed to safely install converter starter files.');
            }
        }

        $folderConfigPath = $target . DIRECTORY_SEPARATOR . 'poff.config.json';
        if (!is_file($folderConfigPath)) {
            $folderConfig = self::starterFolderConfigForName($name);
            $folderConfig['id'] = class_exists('PoffConfig')
                ? PoffConfig::newWorkId()
                : 'poff_' . bin2hex(random_bytes(8));
            self::writeJson($folderConfigPath, $folderConfig);
        }

        $definition = self::definitionFromFolder($root, $targetRelative);
        return [
            'ok' => $definition !== null,
            'folder' => $targetRelative,
            'definition' => $definition,
        ];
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
        $template = in_array($name, ['convert-pageoff-remote-image', 'convert-pageoff-remote-text', 'convert-text-editor'], true) ? $name : 'default';
        $grainDir = self::SOURCE_DIRECTORY . '/worktypes/templates/converter/' . $template;
        if (!is_dir($grainDir)) {
            return null;
        }

        $files = [];
        foreach (['template.hbs', 'work.hbs', 'external.hbs', 'style.css', 'script.js'] as $file) {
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
        $root = realpath($rootDir);
        $relative = str_replace('\\', '/', trim($relativeFolder, "/\\"));
        if (!is_string($root) || !is_dir($root) || $relative === '') {
            return null;
        }

        $segments = explode('/', $relative);
        if (in_array('', $segments, true) || in_array('.', $segments, true) || in_array('..', $segments, true)) {
            return null;
        }

        $cursor = $root;
        foreach ($segments as $segment) {
            $cursor .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($cursor) || (file_exists($cursor) && !is_dir($cursor))) {
                return null;
            }
            if (!is_dir($cursor) && !@mkdir($cursor, 0755) && !is_dir($cursor)) {
                return null;
            }
            $resolved = realpath($cursor);
            $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (is_link($cursor) || !is_string($resolved) || !str_starts_with($resolved, $rootPrefix)) {
                return null;
            }
            $cursor = $resolved;
        }

        $layoutDir = $cursor . DIRECTORY_SEPARATOR . '.layout';
        if (is_link($layoutDir) || (file_exists($layoutDir) && !is_dir($layoutDir))) {
            return null;
        }
        if (!is_dir($layoutDir) && !@mkdir($layoutDir, 0755) && !is_dir($layoutDir)) {
            return null;
        }
        $resolvedLayoutDir = realpath($layoutDir);
        if (is_link($layoutDir) || !is_string($resolvedLayoutDir) || !str_starts_with($resolvedLayoutDir, $rootPrefix)) {
            return null;
        }

        return $resolvedLayoutDir;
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
