<?php
declare(strict_types=1);

require_once __DIR__ . '/../peer-auth.php';
require_once __DIR__ . '/../image-policy.php';
require_once __DIR__ . '/../image-operation.php';

function pageoffRemoteImagePayloadLooksLikeSvg(string $bytes, string $declaredMime): bool
{
    if (strtolower(trim($declaredMime)) === 'image/svg+xml') {
        return true;
    }
    if (class_exists('finfo') && strtolower((string) (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes)) === 'image/svg+xml') {
        return true;
    }
    return preg_match(
        '/^(?:\\xEF\\xBB\\xBF)?\\s*(?:<\\?xml\\b.*?\\?>\\s*)?(?:<!--.*?-->\\s*)*(?:<!DOCTYPE\\s+svg\\b[^>]*>\\s*)?<(?:[a-z_][\\w.-]*:)?svg\\b/is',
        substr($bytes, 0, 65536)
    ) === 1;
}

function pageoffRemoteImageContentMatchesMime(string $bytes, string $declaredMime): bool
{
    $imageInfo = @getimagesizefromstring($bytes);
    $detectedMime = strtolower(trim((string) ($imageInfo['mime'] ?? '')));
    $mime = strtolower(trim($declaredMime));
    if ($detectedMime !== '' && $detectedMime === $mime) {
        return true;
    }
    if (!in_array($mime, ['image/heic', 'image/heif', 'image/avif'], true)
        || strlen($bytes) < 12 || substr($bytes, 4, 4) !== 'ftyp') {
        return false;
    }
    $brands = [substr($bytes, 8, 4)];
    for ($offset = 16; $offset + 4 <= min(strlen($bytes), 64); $offset += 4) {
        $brands[] = substr($bytes, $offset, 4);
    }
    $expectedBrands = match ($mime) {
        'image/heic' => ['heic', 'heix', 'hevc', 'hevx'],
        'image/heif' => ['mif1', 'msf1'],
        'image/avif' => ['avif', 'avis'],
    };
    return array_intersect($brands, $expectedBrands) !== [];
}

function pageoffRemoteImageConverterHandle(array $payload): array
{
    $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
    $converter = is_array($payload['converter'] ?? null) ? $payload['converter'] : [];
    $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];

    if (array_key_exists('workIdentity', $converter) && $converter['workIdentity'] !== null) {
        return ['ok' => false, 'error' => 'Legacy endpoint cannot resolve Work identity. Use the signed JSON Node API convert-offered route.'];
    }

    $converterId = strtolower(trim((string) ($converter['id'] ?? '')));
    if ($converterId !== 'converter/convert-pageoff-remote-image') {
        return [
            'ok' => false,
            'error' => 'Unsupported converter for pageoff remote image endpoint.',
        ];
    }

    $bodyBase64 = (string) ($source['bodyBase64'] ?? '');
    if ($bodyBase64 === '' || strlen($bodyBase64) > (int) ceil(104857600 * 4 / 3) + 4) {
        return ['ok' => false, 'error' => 'Missing or oversized source image payload.'];
    }
    $inputBytes = base64_decode($bodyBase64, true);
    if (!is_string($inputBytes) || $inputBytes === '' || strlen($inputBytes) > 104857600) {
        return ['ok' => false, 'error' => 'Invalid or oversized source image payload.'];
    }
    $sourceMime = strtolower(trim((string) ($source['mimeType'] ?? '')));
    if ($sourceMime === '' || !str_starts_with($sourceMime, 'image/')) {
        return ['ok' => false, 'error' => 'Source MIME type is not an image.'];
    }
    if (pageoffRemoteImagePayloadLooksLikeSvg($inputBytes, $sourceMime)) {
        return ['ok' => false, 'error' => 'SVG source images are not supported.'];
    }
    if (!pageoffRemoteImageContentMatchesMime($inputBytes, $sourceMime)) {
        return ['ok' => false, 'error' => 'Source image content does not match its MIME type.'];
    }
    $imageInfo = @getimagesizefromstring($inputBytes);
    if (!PoffConverterImagePolicy::dimensionsWithinBudget(is_array($imageInfo) ? $imageInfo : null)) {
        return ['ok' => false, 'error' => 'Source image exceeds the dimension or pixel limit.'];
    }

    $format = strtolower(trim((string) ($converter['format'] ?? 'png')));
    if ($format === 'jpg') {
        $format = 'jpeg';
    }
    if (!in_array($format, ['png', 'jpeg', 'webp'], true)) {
        return ['ok' => false, 'error' => 'Output format is not supported.'];
    }
    $outputMime = match ($format) {
        'jpeg' => 'image/jpeg',
        'webp' => 'image/webp',
        default => 'image/png',
    };

    try {
        $temporaryDirectory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'poff-converter-' . bin2hex(random_bytes(12));
    } catch (Throwable $error) {
        return ['ok' => false, 'error' => 'Failed to create temporary image workspace.'];
    }
    if (!@mkdir($temporaryDirectory, 0700) || is_link($temporaryDirectory)) {
        return ['ok' => false, 'error' => 'Failed to create temporary image workspace.'];
    }
    @chmod($temporaryDirectory, 0700);
    $directoryMode = @fileperms($temporaryDirectory);
    if (!is_int($directoryMode) || (($directoryMode & 0077) !== 0)) {
        @rmdir($temporaryDirectory);
        return ['ok' => false, 'error' => 'Temporary image workspace is not private.'];
    }
    $input = $temporaryDirectory . DIRECTORY_SEPARATOR . 'source.bin';
    $output = $temporaryDirectory . DIRECTORY_SEPARATOR . 'output.' . $format;
    if (file_put_contents($input, $inputBytes, LOCK_EX) !== strlen($inputBytes)) {
        @unlink($input);
        @rmdir($temporaryDirectory);
        return ['ok' => false, 'error' => 'Failed to write temporary source image.'];
    }
    @chmod($input, 0600);

    $binary = trim((string) @shell_exec('command -v magick 2>/dev/null || command -v convert 2>/dev/null'));
    if ($binary === '') {
        @unlink($input);
        @rmdir($temporaryDirectory);
        return [
            'ok' => false,
            'error' => 'ImageMagick CLI is unavailable.',
        ];
    }

    $quality = strtolower(trim((string) ($converter['quality'] ?? 'default')));
    $preset = PoffConverterImageOperation::qualityPreset($quality);
    $preset['maxWidth'] = null; // Legacy direct clients keep their original dimensions.
    try {
        $outputBytes = PoffConverterImageOperation::convertWithCli($input, $format, $preset, true, $binary) ?? '';
    } finally {
        @unlink($input);
        @rmdir($temporaryDirectory);
    }

    if ($outputBytes === '') {
        return [
            'ok' => false,
            'error' => 'Remote image conversion failed.',
        ];
    }

    $outputInfo = @getimagesizefromstring($outputBytes);
    if (!pageoffRemoteImageContentMatchesMime($outputBytes, $outputMime)
        || !PoffConverterImagePolicy::dimensionsWithinBudget(is_array($outputInfo) ? $outputInfo : null)) {
        return ['ok' => false, 'error' => 'Converted image content does not match its MIME type.'];
    }

    $sourcePath = str_replace('\\', '/', trim((string) ($source['path'] ?? ''), '/'));
    $sourceName = (string) ($source['name'] ?? ($sourcePath !== '' ? basename($sourcePath) : 'image-source.tiff'));
    $outputName = trim((string) ($target['saveAs'] ?? ''));
    if ($outputName === '') {
        $outputName = pathinfo($sourceName, PATHINFO_FILENAME) . '.' . $format;
    }

    return [
        'ok' => true,
        'type' => 'converted-work',
        'source' => [
            'path' => $sourcePath,
            'mimeType' => (string) ($source['mimeType'] ?? ''),
            'srcUrl' => '',
        ],
        'output' => [
            'name' => $outputName,
            'mimeType' => $outputMime,
            'kind' => 'image',
            'size' => strlen($outputBytes),
            'bodyBase64' => base64_encode($outputBytes),
        ],
        'generatedBy' => [
            'type' => 'converter',
            'name' => 'convert-pageoff-remote-image',
            'id' => 'converter/convert-pageoff-remote-image',
            'node' => 'pageoff-local-php',
            'engine' => 'remote-node',
            'format' => $format,
            'quality' => $quality,
            'usedMagick' => true,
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
    PoffConverterPeerAuth::requireDirectEndpointEnabled('converter/convert-pageoff-remote-image');

    $executionSlots = PoffConverterPeerAuth::acquireExecutionSlots(PoffConverterPeerAuth::requestPeerId());
    if ($executionSlots === false) {
        PoffConverterPeerAuth::rejectOverCapacity();
    }
    try {
        $result = pageoffRemoteImageConverterHandle($payload);
    } finally {
        PoffConverterPeerAuth::releaseExecutionSlots($executionSlots);
    }

    header('Content-Type: application/json');
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
    exit;
}
