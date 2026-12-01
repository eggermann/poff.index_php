<?php
declare(strict_types=1);

require_once __DIR__ . '/../peer-auth.php';
require_once __DIR__ . '/../text-operation.php';

function textEditorConverterResolveFormat(string $format, string $sourcePath, string $sourceMime): string
{
    return PoffConverterTextOperation::resolveFormat($format, $sourcePath, $sourceMime);
}

function textEditorConverterMimeFromFormat(string $format, string $sourcePath, string $sourceMime): string
{
    return PoffConverterTextOperation::mimeFromFormat($format, $sourcePath, $sourceMime);
}

function textEditorConverterRenderHtml(string $content, string $sourceName, string $converterLabel): string
{
    return PoffConverterTextOperation::editorHtml($content, $sourceName, $converterLabel);
}

function textEditorConverterHandle(array $payload): array
{
    $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
    $converter = is_array($payload['converter'] ?? null) ? $payload['converter'] : [];
    $editor = is_array($payload['editor'] ?? null) ? $payload['editor'] : [];
    $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];

    if (array_key_exists('workIdentity', $converter) && $converter['workIdentity'] !== null) {
        return ['ok' => false, 'error' => 'Legacy endpoint cannot resolve Work identity. Use the signed JSON Node API convert-offered route.'];
    }

    $converterId = strtolower(trim((string) ($converter['id'] ?? '')));
    if ($converterId !== 'converter/convert-text-editor') {
        return [
            'ok' => false,
            'error' => 'Unsupported converter for text editor local PHP endpoint.',
        ];
    }

    $sourcePath = str_replace('\\', '/', trim((string) ($source['path'] ?? ''), '/'));
    $sourceName = (string) ($source['name'] ?? ($sourcePath !== '' ? basename($sourcePath) : 'text-source'));
    $requestedFormat = strtolower(trim((string) ($converter['format'] ?? 'source')));
    if (!in_array($requestedFormat, ['source', 'json', 'html', 'txt', 'md', 'markdown'], true)) {
        return ['ok' => false, 'error' => 'Output format is not supported.'];
    }
    $actualFormat = textEditorConverterResolveFormat($requestedFormat, $sourcePath, (string) ($source['mimeType'] ?? ''));
    $outputMime = textEditorConverterMimeFromFormat($requestedFormat, $sourcePath, (string) ($source['mimeType'] ?? ''));
    $outputName = trim((string) ($target['saveAs'] ?? ''));
    if ($outputName === '') {
        $baseName = pathinfo($sourceName, PATHINFO_FILENAME);
        $outputName = $requestedFormat === 'source'
            ? $sourceName
            : $baseName . '.' . $actualFormat;
    }

    $body = array_key_exists('content', $editor) ? (string) ($editor['content'] ?? '') : '';
    if (strlen($body) > 104857600) {
        return ['ok' => false, 'error' => 'Converter text input exceeds the allowed size.'];
    }
    if ($actualFormat === 'html') {
        $body = textEditorConverterRenderHtml(
            $body,
            $sourceName,
            (string) ($converter['label'] ?? 'Convert Text Editor')
        );
    }
    if (strlen($body) > 104857600) {
        return ['ok' => false, 'error' => 'Converter output exceeds the allowed size.'];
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
            'name' => 'convert-text-editor',
            'id' => 'converter/convert-text-editor',
            'node' => 'text-editor-local-php',
            'engine' => 'remote-node',
            'quality' => strtolower(trim((string) ($converter['quality'] ?? 'default'))),
            'format' => $requestedFormat,
            'outputFormat' => $actualFormat,
            'usedPhp' => true,
            'convertedAt' => date('c'),
        ],
    ];
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    PoffConverterPeerAuth::requireExecutionTimeLimit();
    $payload = PoffConverterPeerAuth::readBoundedJson(150000000);
    if (!PoffConverterPeerAuth::authenticate($payload)) {
        PoffConverterPeerAuth::rejectDirectRequest();
    }
    PoffConverterPeerAuth::requireDirectEndpointEnabled('converter/convert-text-editor');

    $executionSlots = PoffConverterPeerAuth::acquireExecutionSlots(PoffConverterPeerAuth::requestPeerId());
    if ($executionSlots === false) {
        PoffConverterPeerAuth::rejectOverCapacity();
    }
    try {
        $result = textEditorConverterHandle($payload);
    } finally {
        PoffConverterPeerAuth::releaseExecutionSlots($executionSlots);
    }

    header('Content-Type: application/json');
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
    exit;
}
