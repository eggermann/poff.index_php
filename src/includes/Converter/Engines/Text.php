<?php
declare(strict_types=1);

trait ConverterEnginesText
{
    private static function convertText(array $payload, array $definition, string $rootDir): array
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
        $editor = is_array($payload['editor'] ?? null) ? $payload['editor'] : [];
        $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];
        $format = self::normalizeFormat((string) ($converter['format'] ?? ($definition['defaults']['format'] ?? 'source')));
        $actualFormat = self::resolveTextOutputFormat($format, $sourcePath, (string) ($source['mimeType'] ?? ''));
        $outputMime = self::textMimeFromFormat($format, $sourcePath, (string) ($source['mimeType'] ?? ''));
        $defaultOutputName = $format === 'source'
            ? basename($sourcePath)
            : (pathinfo($fullPath, PATHINFO_FILENAME) . '.' . $actualFormat);
        $outputName = self::sanitizeOutputName((string) ($target['saveAs'] ?? $defaultOutputName));
        $body = array_key_exists('content', $editor)
            ? (string) ($editor['content'] ?? '')
            : (self::readBoundedFileContents($fullPath, self::MAX_SOURCE_BYTES) ?? '');
        if (strlen($body) > self::MAX_SOURCE_BYTES) return self::error('Converter text input exceeds the allowed size.');
        $profile = (string) ($definition['textProfile'] ?? 'default');
        if (!in_array($profile, ['default', 'editor', 'remote-text'], true)) return self::error('Unsupported text transformation profile.');
        $operation = PoffConverterTextOperation::transform(
            $body, $format, $sourcePath, (string) ($source['mimeType'] ?? ''),
            (string) ($source['name'] ?? basename($sourcePath)),
            (string) ($definition['label'] ?? ($definition['name'] ?? 'Text Editor Converter')),
            $profile, (string) ($converter['fontSize'] ?? $editor['fontSize'] ?? $definition['defaults']['fontSize'] ?? '16px')
        );
        $body = $operation['body'];
        if (strlen($body) > self::MAX_REMOTE_OUTPUT_BYTES) {
            return self::error('Converted output exceeds the allowed size.');
        }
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
                'kind' => 'text',
                'size' => strlen($body),
                'bodyBase64' => base64_encode($body),
            ],
            'generatedBy' => [
                'type' => 'converter',
                'name' => (string) ($definition['name'] ?? ''),
                'id' => (string) ($definition['id'] ?? ''),
                'workIdentity' => $definition['workIdentity'] ?? null,
                'folder' => (string) ($definition['folder'] ?? ''),
                'node' => 'local',
                'engine' => (string) ($definition['engine'] ?? 'text-copy'),
                'quality' => self::normalizeQuality((string) ($converter['quality'] ?? 'default')),
                'format' => $format,
                'outputFormat' => $actualFormat,
                'convertedAt' => date('c'),
            ],
        ];
    }

    private static function renderTextEditorHtmlDocument(string $content, string $sourceName, string $converterLabel): string
    {
        return PoffConverterTextOperation::defaultHtml($content, $sourceName, $converterLabel);
    }
}
