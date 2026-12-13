<?php
declare(strict_types=1);

trait ConverterDefinition
{
    private static function converterDefinition(array $definition): array
    {
        $name = self::normalizeConverterName((string) ($definition['name'] ?? 'converter'));
        $id = self::normalizeConverterId((string) ($definition['id'] ?? ('converter/' . $name)));
        $label = trim((string) ($definition['label'] ?? ucfirst($name)));
        $outputs = array_values(array_map('strtolower', (array) ($definition['outputs'] ?? [])));
        $formats = array_values(array_map('strtolower', (array) ($definition['formats'] ?? [])));
        if ($formats === []) {
            $formats = self::formatsFromOutputs($outputs);
        }
        $engine = (string) ($definition['engine'] ?? $name);
        $enabled = (bool) ($definition['enabled'] ?? true);
        $disabledReason = (string) ($definition['disabledReason'] ?? '');
        if (in_array($engine, ['imagemagick', 'simple-image'], true) && !self::imagemagickAvailable()) {
            $enabled = false;
            $disabledReason = $disabledReason !== '' ? $disabledReason : 'Imagick extension missing; ImageMagick CLI requires POFF_ENABLE_IMAGEMAGICK_CLI=1 and proc_open.';
        }
        $folder = (string) ($definition['folder'] ?? '');
        $templateFolder = (string) ($definition['templateFolder'] ?? ($folder !== '' ? $folder . '/.layout' : '.layout/converters/' . $name));
        $path = self::definitionPath($folder);
        $viewerHref = $path !== '' ? '?view=1&path=' . rawurlencode($path) : '';
        $remote = is_array($definition['remote'] ?? null) ? $definition['remote'] : [];
        $url = trim((string) ($definition['url'] ?? $remote['url'] ?? $remote['publicUrl'] ?? $viewerHref));

        return [
            'id' => $id,
            'type' => 'converter',
            'name' => $name,
            'label' => $label,
            'description' => (string) ($definition['description'] ?? ''),
            'accepts' => array_values(array_map('strtolower', (array) ($definition['accepts'] ?? []))),
            'outputs' => $outputs,
            'formats' => $formats,
            'engine' => $engine,
            'textProfile' => (string) ($definition['textProfile'] ?? 'default'),
            'imageProfile' => (string) ($definition['imageProfile'] ?? 'default'),
            'folder' => $folder,
            'templateFolder' => $templateFolder,
            'path' => $path,
            'viewerHref' => $viewerHref,
            'url' => $url,
            'enabled' => $enabled,
            'disabledReason' => $disabledReason,
            'defaults' => is_array($definition['defaults'] ?? null) ? $definition['defaults'] : [],
            'ui' => is_array($definition['ui'] ?? null) ? $definition['ui'] : self::defaultUi(),
            'remote' => $remote,
            'network' => is_array($definition['network'] ?? null) ? $definition['network'] : [],
            'source' => (string) ($definition['source'] ?? ''),
            'grain' => (bool) ($definition['grain'] ?? false),
            'execution' => is_array($definition['execution'] ?? null) ? $definition['execution'] : [],
            'formatMimeTypes' => is_array($definition['formatMimeTypes'] ?? null) ? $definition['formatMimeTypes'] : [],
            'trustedExecutable' => false,
        ];
    }

    private static function defaultUi(): array
    {
        return [
            'quality' => [
                'type' => 'select',
                'label' => 'Quality',
                'options' => ['preview', 'default', 'archival', 'small-web'],
            ],
            'format' => [
                'type' => 'select',
                'label' => 'Output format',
                'options' => ['webp', 'jpeg', 'png'],
            ],
            'saveMode' => [
                'type' => 'select',
                'label' => 'Save mode',
                'options' => ['new-hidden-work', 'replace-generated-work', 'temporary-preview-only'],
            ],
        ];
    }

    private static function readBoundedFileContents(string $path, int $maxBytes): ?string
    {
        if (is_link($path) || !is_file($path)) {
            return null;
        }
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
        return is_string($contents) && strlen($contents) <= max(0, $maxBytes)
            ? $contents
            : null;
    }

    public static function matches(array $definition, string $mimeType, string $kind, string $extension): bool
    {
        $mime = strtolower(trim($mimeType));
        $kind = strtolower(trim($kind));
        $extension = strtolower(trim($extension, '. '));
        $accepts = array_values(array_map('strtolower', (array) ($definition['accepts'] ?? [])));
        if ($mime !== '') {
            return self::mimeAccepted($mime, $accepts);
        }
        if ($kind !== '') {
            foreach ($accepts as $pattern) {
                if ($pattern === $kind || str_starts_with($pattern, $kind . '/')) {
                    return true;
                }
            }
        }
        if ($extension !== '') {
            if (in_array($extension, $accepts, true)) {
                return true;
            }
            $mimeFromExtension = MediaType::mimeFromExtension($extension);
            if ($mimeFromExtension !== '' && self::mimeAccepted($mimeFromExtension, $accepts)) {
                return true;
            }
        }
        return false;
    }

    public static function networkPublicationEnabled(array $definition): bool
    {
        return ($definition['network']['publish'] ?? false) === true;
    }

    public static function canOffer(array $definition): bool
    {
        if (($definition['enabled'] ?? false) !== true) {
            return false;
        }

        $engine = strtolower(trim((string) ($definition['engine'] ?? '')));
        if ($engine === 'text-copy') {
            return true;
        }
        if ($engine === 'trusted-php') {
            return ($definition['trustedExecutable'] ?? false) === true;
        }
        if (in_array($engine, ['imagemagick', 'simple-image'], true)) {
            return class_exists('Imagick') || self::cliEnabled();
        }
        return false;
    }

    public static function normalizeSelectedConverter(array $converter): array
    {
        $id = strtolower(trim((string) ($converter['id'] ?? $converter['name'] ?? '')));
        $format = strtolower(trim((string) ($converter['format'] ?? '')));
        $map = [
            'imagemagick-image-webp' => ['converter/convert-imagemagick', 'webp'],
            'imagemagick-image-jpeg' => ['converter/convert-imagemagick', 'jpeg'],
            'imagemagick-image-png' => ['converter/convert-imagemagick', 'png'],
            'converter/imagemagick-image-webp' => ['converter/convert-imagemagick', 'webp'],
            'converter/imagemagick-image-jpeg' => ['converter/convert-imagemagick', 'jpeg'],
            'converter/imagemagick-image-png' => ['converter/convert-imagemagick', 'png'],
            'remote-node-converter' => ['converter/convert-remote-node', ''],
            'converter/remote-node-converter' => ['converter/convert-remote-node', ''],
            'converter/imagemagick' => ['converter/convert-imagemagick', ''],
            'imagemagick' => ['converter/convert-imagemagick', ''],
            'converter/simple-image' => ['converter/convert-simple-image', ''],
            'simple-image' => ['converter/convert-simple-image', ''],
            'converter/remote-node' => ['converter/convert-remote-node', ''],
            'remote-node' => ['converter/convert-remote-node', ''],
            'convert-text' => ['converter/convert-text', 'txt'],
            'converter/convert-text' => ['converter/convert-text', 'txt'],
            'text-copy' => ['converter/convert-text', 'txt'],
            'converter/text-copy' => ['converter/convert-text', 'txt'],
            'convert-text-editor' => ['converter/convert-text-editor', 'source'],
            'converter/convert-text-editor' => ['converter/convert-text-editor', 'source'],
            'text-editor' => ['converter/convert-text-editor', 'source'],
            'converter/text-editor' => ['converter/convert-text-editor', 'source'],
        ];

        if (isset($map[$id])) {
            [$mappedId, $mappedFormat] = $map[$id];
            $converter['id'] = $mappedId;
            if ($format === '' && $mappedFormat !== '') {
                $converter['format'] = $mappedFormat;
            }
        } else {
            $converter['id'] = self::normalizeConverterId($id);
        }

        $converter['type'] = 'converter';
        $converter['name'] = self::normalizeConverterName((string) ($converter['name'] ?? $converter['id'] ?? ''));
        if ($converter['name'] === '' || isset($map[$id])) {
            $converter['name'] = self::normalizeConverterName((string) ($converter['id'] ?? ''));
        }
        if (!isset($converter['saveMode'])) {
            $converter['saveMode'] = (string) ($converter['id'] ?? '') === 'converter/convert-text-editor'
                ? 'replace-source-file'
                : 'new-hidden-work';
        }
        if (!array_key_exists('hiddenByDefault', $converter)) {
            $converter['hiddenByDefault'] = true;
        }
        if (!isset($converter['quality'])) {
            $converter['quality'] = 'default';
        }
        if (!isset($converter['format'])) {
            $converter['format'] = str_contains((string) ($converter['id'] ?? ''), 'convert-text') ? 'source' : 'webp';
        }
        if (isset($converter['path'])) {
            $converter['path'] = trim(str_replace('\\', '/', (string) $converter['path']), '/');
        }
        if (isset($converter['viewerHref'])) {
            $converter['viewerHref'] = trim((string) $converter['viewerHref']);
        }
        if (isset($converter['url'])) {
            $converter['url'] = trim((string) $converter['url']);
        }
        return $converter;
    }

    public static function isWebReadableMime(string $mimeType): bool
    {
        $mime = strtolower(trim($mimeType));
        return in_array($mime, [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'image/svg+xml',
            'video/mp4',
            'video/webm',
            'audio/mpeg',
            'audio/mp4',
            'audio/ogg',
            'audio/wav',
            'application/pdf',
            'text/plain',
            'text/html',
            'text/css',
            'application/javascript',
            'application/json',
        ], true) || str_starts_with($mime, 'text/');
    }

    public static function buildPayload(array $source, array $converterOptions): array
    {
        $converterOptions = self::normalizeSelectedConverter($converterOptions);
        $sourceName = basename((string) ($source['name'] ?? $source['path'] ?? 'source'));
        $sourcePath = str_replace('\\', '/', trim((string) ($source['path'] ?? $sourceName), '/'));
        $folder = trim(dirname($sourcePath), '.');
        $folder = $folder === DIRECTORY_SEPARATOR ? '' : str_replace('\\', '/', trim($folder, '/'));
        $hasIdentity = array_key_exists('workIdentity', $converterOptions) && $converterOptions['workIdentity'] !== null;
        $definition = $hasIdentity ? null : self::definition((string) ($converterOptions['id'] ?? $converterOptions['name'] ?? ''));
        $id = trim((string) ($definition['id'] ?? $converterOptions['id'] ?? ''));
        $name = trim((string) ($definition['name'] ?? $converterOptions['name'] ?? 'converter'));
        $format = self::normalizeFormat((string) ($converterOptions['format'] ?? $converterOptions['defaults']['format'] ?? $definition['defaults']['format'] ?? 'webp'));
        $baseName = pathinfo($sourceName, PATHINFO_FILENAME);
        if (((string) ($definition['engine'] ?? $converterOptions['engine'] ?? '') === 'remote-node'
            || is_array($converterOptions['node'] ?? null)
            || in_array($id, ['converter/convert-pageoff-remote-image', 'converter/convert-pageoff-remote-text', 'converter/convert-text-editor'], true))
            && !str_starts_with($baseName, 'external-')) {
            $baseName = 'external-' . $baseName;
        }
        $saveAs = $format === 'source'
            ? $sourceName
            : self::sanitizeOutputName($baseName . '.' . $format);

        return [
            'source' => [
                'name' => $sourceName,
                'path' => $sourcePath,
                'mimeType' => strtolower(trim((string) ($source['mimeType'] ?? ''))),
                'extension' => strtolower(pathinfo($sourceName, PATHINFO_EXTENSION)),
                'size' => (int) ($source['size'] ?? 0),
                'srcUrl' => (string) ($source['srcUrl'] ?? ''),
            ],
            'converter' => [
                'type' => 'converter',
                'name' => $name,
                'id' => $id,
                'folder' => (string) ($definition['folder'] ?? $converterOptions['folder'] ?? ''),
                'quality' => self::normalizeQuality((string) ($converterOptions['quality'] ?? 'default')),
                'format' => $format,
                'node' => $converterOptions['node'] ?? 'local',
                'workIdentity' => $converterOptions['workIdentity'] ?? null,
            ],
            'target' => [
                'folder' => $folder,
                'saveAs' => $saveAs,
                'mode' => self::normalizeSaveMode((string) ($converterOptions['saveMode'] ?? 'new-hidden-work')),
            ],
            'requestingNode' => [
                'id' => (string) ($converterOptions['requestingNode']['id'] ?? 'local'),
                'baseUrl' => (string) ($converterOptions['requestingNode']['baseUrl'] ?? ''),
            ],
        ];
    }

    private static function mimeAccepted(string $mime, array $patterns): bool
    {
        $mime = strtolower(trim($mime));
        if ($mime === '') {
            return false;
        }
        foreach ($patterns as $pattern) {
            $pattern = strtolower(trim((string) $pattern));
            if ($pattern === $mime) {
                return true;
            }
            if (str_ends_with($pattern, '/*')) {
                $prefix = substr($pattern, 0, -2);
                if ($prefix !== '' && str_starts_with($mime, $prefix . '/')) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function outputImageMatchesMime(string $body, string $mime): bool
    {
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return true;
        }
        $info = @getimagesizefromstring($body);
        return is_array($info) && strtolower((string) ($info['mime'] ?? '')) === $mime
            && PoffConverterImagePolicy::dimensionsWithinBudget($info);
    }

    private static function sourceFileLooksLikeSvg(string $path, string $declaredMime): bool
    {
        if (strtolower(trim($declaredMime)) === 'image/svg+xml') {
            return true;
        }
        if (class_exists('finfo')) {
            $detector = new finfo(FILEINFO_MIME_TYPE);
            if (strtolower((string) @$detector->file($path)) === 'image/svg+xml') {
                return true;
            }
        }
        $prefix = @file_get_contents($path, false, null, 0, 65536);
        return is_string($prefix) && self::sourceBytesLookLikeSvg($prefix, $declaredMime);
    }

    private static function sourceBytesLookLikeSvg(string $body, string $declaredMime): bool
    {
        if (strtolower(trim($declaredMime)) === 'image/svg+xml') {
            return true;
        }
        if (class_exists('finfo') && strtolower(trim((string) (new finfo(FILEINFO_MIME_TYPE))->buffer($body))) === 'image/svg+xml') {
            return true;
        }
        $prefix = substr($body, 0, 65536);
        return preg_match(
            '/^(?:\\xEF\\xBB\\xBF)?\\s*(?:<\\?xml\\b.*?\\?>\\s*)?(?:<!--.*?-->\\s*)*(?:<!DOCTYPE\\s+svg\\b[^>]*>\\s*)?<(?:[a-z_][\\w.-]*:)?svg\\b/is',
            $prefix
        ) === 1;
    }

    private static function readImageHeader(string $path): string
    {
        $header = @file_get_contents($path, false, null, 0, 64);
        return is_string($header) ? $header : '';
    }

    private static function imageContentMatchesMime(?array $imageInfo, string $declaredMime, string $header): bool
    {
        $detectedMime = strtolower(trim((string) ($imageInfo['mime'] ?? '')));
        if ($detectedMime !== '' && $detectedMime === strtolower(trim($declaredMime))) {
            return true;
        }

        $mime = strtolower(trim($declaredMime));
        if (!in_array($mime, ['image/heic', 'image/heif', 'image/avif'], true)
            || strlen($header) < 12 || substr($header, 4, 4) !== 'ftyp') {
            return false;
        }
        $brands = [substr($header, 8, 4)];
        for ($offset = 16; $offset + 4 <= strlen($header); $offset += 4) {
            $brands[] = substr($header, $offset, 4);
        }
        $expectedBrands = match ($mime) {
            'image/heic' => ['heic', 'heix', 'hevc', 'hevx'],
            'image/heif' => ['mif1', 'msf1'],
            'image/avif' => ['avif', 'avis'],
        };
        return array_intersect($brands, $expectedBrands) !== [];
    }

    private static function mimeFromFormat(string $format): string
    {
        return match (self::normalizeFormat($format)) {
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'json' => 'application/json',
            'txt' => 'text/plain',
            'md' => 'text/markdown',
            'html' => 'text/html',
            default => 'image/webp',
        };
    }

    private static function textMimeFromFormat(string $format, string $sourcePath, string $sourceMime): string
    {
        return PoffConverterTextOperation::mimeFromFormat($format, $sourcePath, $sourceMime);
    }

    private static function resolveTextOutputFormat(string $format, string $sourcePath, string $sourceMime): string
    {
        return PoffConverterTextOperation::resolveFormat(self::normalizeFormat($format), $sourcePath, $sourceMime);
    }

    private static function formatsFromOutputs(array $outputs): array
    {
        $formats = [];
        foreach ($outputs as $mime) {
            $format = match (strtolower(trim((string) $mime))) {
                'image/jpeg' => 'jpeg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'application/json' => 'json',
                'text/plain' => 'txt',
                'text/markdown' => 'md',
                'text/html' => 'html',
                default => '',
            };
            if ($format !== '' && !in_array($format, $formats, true)) {
                $formats[] = $format;
            }
        }
        return $formats;
    }

    private static function normalizeFormat(string $format): string
    {
        $format = strtolower(trim($format));
        if ($format === 'jpg') {
            return 'jpeg';
        }
        return $format === 'source' || self::isFormatToken($format) ? $format : 'webp';
    }

    private static function formatAllowed(string $format, array $definition): bool
    {
        $format = strtolower(trim($format));
        if ($format === 'source') {
            return true;
        }
        if ($format !== 'jpg' && !self::isFormatToken($format)) {
            return false;
        }
        $normalized = self::normalizeFormat($format);
        $listed = false;
        foreach ((array) ($definition['formats'] ?? []) as $allowed) {
            $allowed = strtolower(trim((string) $allowed));
            if ($allowed === $normalized || ($allowed === 'jpg' && $normalized === 'jpeg')) {
                $listed = true;
                break;
            }
        }
        if (!$listed) {
            return false;
        }

        $builtInFormats = ['webp', 'jpeg', 'png', 'json', 'txt', 'md', 'html'];
        if (in_array($normalized, $builtInFormats, true)) {
            return true;
        }

        if (!in_array(strtolower((string) ($definition['engine'] ?? '')), ['trusted-php', 'remote-node'], true)) {
            return false;
        }
        $mappedMime = strtolower(trim((string) (($definition['formatMimeTypes'] ?? [])[$normalized] ?? '')));
        return self::isSupportedConverterOutputMime($mappedMime)
            && self::mimeAccepted($mappedMime, (array) ($definition['outputs'] ?? []));
    }

    private static function isFormatToken(string $format): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', $format) === 1;
    }

    private static function isSupportedConverterOutputMime(string $mime): bool
    {
        return in_array(strtolower(trim($mime)), [
            'image/webp', 'image/jpeg', 'image/png',
            'application/json', 'text/plain', 'text/markdown', 'text/html',
        ], true);
    }

    private static function normalizeQuality(string $quality): string
    {
        $quality = strtolower(trim($quality));
        return in_array($quality, ['preview', 'default', 'archival', 'small-web'], true) ? $quality : 'default';
    }

    private static function normalizeSaveMode(string $mode): string
    {
        $mode = strtolower(trim($mode));
        return in_array($mode, ['new-hidden-work', 'replace-generated-work', 'replace-source-file', 'temporary-preview-only'], true) ? $mode : 'new-hidden-work';
    }

    private static function normalizeVisibilityMode(string $mode): string
    {
        $mode = strtolower(trim($mode));
        return in_array($mode, ['preserve', 'converted-only', 'originals-only', 'both'], true)
            ? $mode
            : 'preserve';
    }

    private static function normalizeConverterId(string $id): string
    {
        $value = strtolower(trim($id));
        if ($value === '') {
            return '';
        }
        if (!str_starts_with($value, 'converter/')) {
            $value = 'converter/' . ltrim($value, '/');
        }
        return preg_replace('/[^a-z0-9\/._-]+/i', '-', $value) ?: '';
    }

    private static function normalizeConverterName(string $name): string
    {
        $value = strtolower(trim($name));
        $value = preg_replace('/^converter\//', '', $value) ?? $value;
        $value = preg_replace('/[^a-z0-9._-]+/i', '-', $value) ?: '';
        return $value === '' || trim($value, '.') === '' || str_starts_with($value, '.') ? '' : $value;
    }

    private static function definitionPath(string $folder): string
    {
        $normalized = trim(str_replace('\\', '/', $folder), '/');
        if ($normalized === '' || str_starts_with($normalized, 'src/')) {
            return '';
        }
        return $normalized;
    }

    private static function normalizeRootDir(string $rootDir): string
    {
        $candidate = trim($rootDir);
        if ($candidate === '' && function_exists('cmsProjectRootDir')) {
            $candidate = cmsProjectRootDir();
        }
        if ($candidate === '') {
            $candidate = getcwd() ?: '.';
        }
        $resolved = realpath($candidate);
        return is_string($resolved) && $resolved !== '' ? $resolved : $candidate;
    }

    private static function relativePathFromRoot(string $rootDir, string $path): string
    {
        $root = realpath($rootDir);
        $target = realpath($path);
        if ($root === false || $target === false) {
            return '';
        }
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $target = rtrim(str_replace('\\', '/', $target), '/');
        if ($target === $root) {
            return '';
        }
        if (!str_starts_with($target . '/', $root . '/')) {
            return '';
        }
        return trim(substr($target, strlen($root)), '/');
    }

    private static function sanitizeOutputName(string $name): string
    {
        $name = basename(str_replace('\\', '/', trim($name)));
        $requestedExtension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $extension = $requestedExtension === 'jpg'
            ? 'jpg'
            : (self::isFormatToken($requestedExtension) ? $requestedExtension : 'webp');
        $base = pathinfo($name, PATHINFO_FILENAME);
        $base = preg_replace('/[^a-z0-9._-]+/i', '-', $base) ?: 'converted';
        return trim($base, '.-') . '.' . $extension;
    }

    private static function error(string $message, array $extra = []): array
    {
        return array_merge(['ok' => false, 'error' => $message], $extra);
    }
}
