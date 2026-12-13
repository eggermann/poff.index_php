<?php
declare(strict_types=1);

trait ConverterEnginesImage
{
    private static function convertLocalImage(array $payload, array $definition, string $rootDir): array
    {
        if (($definition['enabled'] ?? false) !== true) {
            return self::error((string) ($definition['disabledReason'] ?? 'Converter disabled.'));
        }

        $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
        $sourcePath = str_replace('\\', '/', trim((string) ($source['path'] ?? ''), '/'));
        $root = realpath($rootDir);
        if (!is_string($root) || $root === '' || $sourcePath === '') {
            return self::error('Invalid source.');
        }
        $fullPath = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourcePath));
        if (!is_string($fullPath) || !is_file($fullPath) || !str_starts_with($fullPath, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
            return self::error('Source file not found.');
        }

        $converter = is_array($payload['converter'] ?? null) ? $payload['converter'] : [];
        $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];
        $format = self::normalizeFormat((string) ($converter['format'] ?? ($definition['defaults']['format'] ?? 'webp')));
        $preset = self::qualityPreset((string) ($converter['quality'] ?? 'default'));
        $legacyProfile = ($definition['imageProfile'] ?? '') === 'legacy-remote';
        if ($legacyProfile) $preset['maxWidth'] = null;
        $outputName = self::sanitizeOutputName((string) ($target['saveAs'] ?? (pathinfo($fullPath, PATHINFO_FILENAME) . '.' . $format)));
        $outputMime = self::mimeFromFormat($format);

        $body = self::convertWithImagick($fullPath, $format, $preset);
        if ($body === null && self::cliEnabled()) {
            $body = PoffConverterImageOperation::convertWithCli($fullPath, $format, $preset, $legacyProfile);
        }
        if ($body === null) {
            return self::error('Local conversion unavailable or failed.');
        }
        if (strlen($body) > self::MAX_REMOTE_OUTPUT_BYTES) {
            return self::error('Converted output exceeds the allowed size.');
        }
        if (!self::outputImageMatchesMime($body, $outputMime)) {
            return self::error('Converted image content does not match its MIME type.');
        }

        $size = strlen($body);
        return [
            'ok' => true,
            'type' => 'converted-work',
            'source' => [
                'path' => $sourcePath,
                'mimeType' => (string) ($source['mimeType'] ?? ''),
            ],
            'output' => [
                'name' => $outputName,
                'mimeType' => $outputMime,
                'kind' => 'image',
                'size' => $size,
                'bodyBase64' => base64_encode($body),
            ],
            'generatedBy' => [
                'type' => 'converter',
                'name' => (string) ($definition['name'] ?? ''),
                'id' => (string) ($definition['id'] ?? ''),
                'workIdentity' => $definition['workIdentity'] ?? null,
                'folder' => (string) ($definition['folder'] ?? ''),
                'node' => 'local',
                'engine' => (string) ($definition['engine'] ?? 'imagemagick'),
                'quality' => self::normalizeQuality((string) ($converter['quality'] ?? 'default')),
                'format' => $format,
                'convertedAt' => date('c'),
            ],
        ];
    }

    private static function qualityPreset(string $quality): array
    {
        return PoffConverterImageOperation::qualityPreset($quality);
    }

    private static function imagemagickAvailable(): bool
    {
        return class_exists('Imagick') || self::cliEnabled();
    }

    private static function cliEnabled(): bool
    {
        return getenv('POFF_ENABLE_IMAGEMAGICK_CLI') === '1'
            && PoffConverterImageOperation::cliProcessAvailable()
            && (self::findCliBinary() !== null);
    }

    private static function findCliBinary(): ?string
    {
        return PoffConverterImageOperation::findCliBinary();
    }

    private static function convertWithImagick(string $path, string $format, array $preset): ?string
    {
        return PoffConverterImageOperation::convertWithImagick($path, $format, $preset);
    }

    private static function convertWithCli(string $path, string $format, array $preset): ?string
    {
        return PoffConverterImageOperation::convertWithCli($path, $format, $preset);
    }

    private static function privateImageWorkspace(): ?string
    {
        return PoffConverterImageOperation::privateWorkspace();
    }
}
