<?php
declare(strict_types=1);

require_once __DIR__ . '/../peer-auth.php';
require_once __DIR__ . '/../text-operation.php';

function pageoffRemoteTextConverterHandle(array $payload): array
{
    $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
    $converter = is_array($payload['converter'] ?? null) ? $payload['converter'] : [];
    $editor = is_array($payload['editor'] ?? null) ? $payload['editor'] : [];
    $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];

    if (array_key_exists('workIdentity', $converter) && $converter['workIdentity'] !== null) {
        return ['ok' => false, 'error' => 'Legacy endpoint cannot resolve Work identity. Use the signed JSON Node API convert-offered route.'];
    }

    $converterId = strtolower(trim((string) ($converter['id'] ?? '')));
    if ($converterId !== 'converter/convert-pageoff-remote-text') {
        return [
            'ok' => false,
            'error' => 'Unsupported converter for pageoff local PHP endpoint.',
        ];
    }

    $sourcePath = str_replace('\\', '/', trim((string) ($source['path'] ?? ''), '/'));
    $sourceName = (string) ($source['name'] ?? ($sourcePath !== '' ? basename($sourcePath) : 'text-source'));
    $requestedFormat = strtolower(trim((string) ($converter['format'] ?? 'html')));
    if (!in_array($requestedFormat, ['html', 'txt'], true)) {
        return ['ok' => false, 'error' => 'Output format is not supported.'];
    }
    $actualFormat = $requestedFormat === 'txt' ? 'txt' : 'html';
    $requestedFontSize = trim((string) ($converter['fontSize'] ?? ($editor['fontSize'] ?? '16px')));
    $fontSize = PoffConverterTextOperation::fontSize($requestedFontSize);
    $outputName = trim((string) ($target['saveAs'] ?? ''));
    if ($outputName === '') {
        $baseName = pathinfo($sourceName, PATHINFO_FILENAME);
        $outputName = $baseName . '.' . $actualFormat;
    }
    $content = array_key_exists('content', $editor) ? (string) ($editor['content'] ?? '') : '';
    if (strlen($content) > 104857600) {
        return ['ok' => false, 'error' => 'Converter text input exceeds the allowed size.'];
    }

    $operation = PoffConverterTextOperation::transform($content, $actualFormat, $sourcePath, (string) ($source['mimeType'] ?? ''), $sourceName, '', 'remote-text', $fontSize);
    $body = $operation['body'];
    $mimeType = $operation['mimeType'];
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
            'mimeType' => $mimeType,
            'kind' => 'text',
            'size' => strlen($body),
            'bodyBase64' => base64_encode($body),
        ],
        'generatedBy' => [
            'type' => 'converter',
            'name' => 'convert-pageoff-remote-text',
            'id' => 'converter/convert-pageoff-remote-text',
            'node' => 'pageoff-local-php',
            'engine' => 'remote-node',
            'fontSize' => $fontSize,
            'format' => $actualFormat,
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
    PoffConverterPeerAuth::requireDirectEndpointEnabled('converter/convert-pageoff-remote-text');

    $executionSlots = PoffConverterPeerAuth::acquireExecutionSlots(PoffConverterPeerAuth::requestPeerId());
    if ($executionSlots === false) {
        PoffConverterPeerAuth::rejectOverCapacity();
    }
    try {
        $result = pageoffRemoteTextConverterHandle($payload);
    } finally {
        PoffConverterPeerAuth::releaseExecutionSlots($executionSlots);
    }

    header('Content-Type: application/json');
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
    exit;
}
