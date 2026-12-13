<?php
declare(strict_types=1);

trait ConverterExecution
{
    public static function convert(array $payload, string $rootDir): array
    {
        if (!self::enforceExecutionTimeLimit()) {
            return self::error('Converter execution timeout could not be enforced.');
        }
        $root = realpath($rootDir) ?: $rootDir;
        $slots = PoffConverterPeerAuth::acquireExecutionSlots('local-editor:' . hash('sha256', $root));
        if ($slots === false) {
            return self::error('Converter capacity is temporarily full.', ['retryAfterSeconds' => 5]);
        }
        try {
            return self::convertSelected($payload, $rootDir);
        } finally {
            PoffConverterPeerAuth::releaseExecutionSlots($slots);
        }
    }

    private static function convertSelected(array $payload, string $rootDir): array
    {
        $converter = is_array($payload['converter'] ?? null) ? $payload['converter'] : [];
        $converter = self::normalizeSelectedConverter($converter);
        $payload['converter'] = $converter;
        $definition = is_array($converter['node'] ?? null)
            ? self::definitionFromRemoteSelection($converter)
            : self::definitionForReference($converter, $rootDir);
        if ($definition === null && is_array($converter['node'] ?? null)
            && (!array_key_exists('workIdentity', $converter) || $converter['workIdentity'] === null)) {
            // Older explicit providers store only endpoint/id; their registered
            // transport definition supplies formats, never a local owner engine.
            $legacy = self::definition((string) ($converter['id'] ?? ''), $rootDir);
            if (($legacy['engine'] ?? '') === 'remote-node') $definition = $legacy;
        }
        if ($definition === null && !is_array($converter['node'] ?? null)
            && !array_key_exists('workIdentity', $converter)) {
            $definition = self::definitionFromRemoteSelection($converter);
        }
        if ($definition === null) {
            return self::error('Unknown converter.');
        }
        $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
        $mime = strtolower(trim((string) ($source['mimeType'] ?? '')));
        if (!self::mimeAccepted($mime, $definition['accepts'] ?? [])) {
            return self::error('Source MIME type is not accepted.');
        }

        $root = realpath($rootDir);
        $sourcePath = str_replace('\\', '/', trim((string) ($source['path'] ?? ''), '/'));
        if ($sourcePath !== '' && PoffFilesystemPathPolicy::crossesNodeBoundary($rootDir, $sourcePath)) {
            return self::error('Source file is outside this Node.');
        }
        $validatedSourcePath = null;
        if (is_string($root) && $root !== '' && $sourcePath !== '') {
            $fullPath = realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourcePath));
            if (is_string($fullPath)
                && is_file($fullPath)
                && str_starts_with($fullPath, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
            ) {
                $actualSize = @filesize($fullPath);
                if (!is_int($actualSize)) {
                    return self::error('Could not determine source file size.');
                }
                $source['size'] = $actualSize;
                $payload['source'] = $source;
                $validatedSourcePath = $fullPath;
            }
        }
        if ((int) ($source['size'] ?? 0) > self::MAX_SOURCE_BYTES) {
            return self::error('Source file is too large.');
        }
        $engine = strtolower((string) ($definition['engine'] ?? ''));
        $imageEngine = in_array($engine, ['imagemagick', 'simple-image', 'trusted-php', 'remote-node'], true);
        if ($validatedSourcePath !== null && str_starts_with($mime, 'image/')) {
            $imageInfo = @getimagesize($validatedSourcePath);
            if (($imageEngine && self::sourceFileLooksLikeSvg($validatedSourcePath, $mime))
                || ($imageEngine
                    && !self::imageContentMatchesMime(is_array($imageInfo) ? $imageInfo : null, $mime, self::readImageHeader($validatedSourcePath)))) {
                return self::error('Source image content does not match its MIME type.');
            }
            if ($engine !== 'remote-node'
                && !PoffConverterImagePolicy::dimensionsWithinBudget(is_array($imageInfo) ? $imageInfo : null)) {
                return self::error('Source image exceeds the dimension or pixel limit.');
            }
        }
        if (($definition['enabled'] ?? false) !== true) {
            $reason = trim((string) ($definition['disabledReason'] ?? ''));
            return self::error($reason !== '' ? $reason : 'Converter disabled.');
        }

        if (($definition['engine'] ?? '') === 'remote-node') {
            $fullPath = is_string($root) && $sourcePath !== ''
                ? realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $sourcePath)) : false;
            if (!is_string($fullPath) || !is_file($fullPath)
                || !str_starts_with($fullPath, rtrim((string) $root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                return self::error('Source file not found.');
            }
            $body = @file_get_contents($fullPath, false, null, 0, self::MAX_SOURCE_BYTES + 1);
            if (!is_string($body) || $body === '') {
                return self::error('Source file is empty or could not be read.');
            }
            if (strlen($body) > self::MAX_SOURCE_BYTES) {
                return self::error('Source file is too large.');
            }
            $source['size'] = strlen($body);
            $source['bodyBase64'] = base64_encode($body);
            $payload['source'] = $source;
        }

        $requestedFormat = (string) ($converter['format'] ?? ($definition['defaults']['format'] ?? 'webp'));
        if (!self::formatAllowed($requestedFormat, $definition)) {
            return self::error('Output format is not supported.');
        }
        $format = self::normalizeFormat($requestedFormat);
        $engine = (string) ($definition['engine'] ?? '');
        $outputMime = ($engine === 'trusted-php' || ($engine === 'remote-node' && isset($definition['formatMimeTypes'][$format])))
            ? strtolower(trim((string) (($definition['formatMimeTypes'][$format] ?? ''))))
            : ((
            $engine === 'text-copy'
            || ($engine === 'remote-node' && self::remoteUsesTextFormats($format, $definition))
        )
            ? self::textMimeFromFormat($format, (string) ($source['path'] ?? ''), $mime)
            : self::mimeFromFormat($format));
        if (!self::mimeAccepted($outputMime, $definition['outputs'] ?? [])) {
            return self::error('Output MIME type is not allowed.');
        }

        if (($definition['engine'] ?? '') === 'remote-node') {
            return self::convertRemote($payload, $definition, $rootDir, $outputMime);
        }

        return self::executeOwnerOperation($payload, $definition, $rootDir, $outputMime);
    }

    public static function convertOffered(array $payload, string $rootDir): array
    {
        if (!self::enforceExecutionTimeLimit()) {
            return self::error('Converter execution timeout could not be enforced.');
        }
        $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
        $converter = self::normalizeSelectedConverter(
            is_array($payload['converter'] ?? null) ? $payload['converter'] : []
        );
        $definition = self::definitionForReference($converter, $rootDir);
        if (
            $definition === null
            || !self::canOffer($definition)
            || !self::networkPublicationEnabled($definition)
        ) {
            return self::error('Converter is not offered by this Poff node.');
        }

        $bodyBase64 = (string) ($source['bodyBase64'] ?? '');
        if ($bodyBase64 === '' || strlen($bodyBase64) > (int) ceil(self::MAX_SOURCE_BYTES * 4 / 3) + 4) {
            return self::error('Missing or oversized inline source payload.');
        }
        $body = base64_decode($bodyBase64, true);
        if (!is_string($body) || $body === '' || strlen($body) > self::MAX_SOURCE_BYTES) {
            return self::error('Invalid inline source payload.');
        }

        $mime = strtolower(trim((string) ($source['mimeType'] ?? '')));
        $sourceName = basename((string) ($source['name'] ?? $source['path'] ?? 'source'));
        $extension = strtolower(pathinfo($sourceName, PATHINFO_EXTENSION));
        $kind = $extension !== '' ? MediaType::classifyExtension($sourceName) : '';
        if (!self::matches($definition, $mime, $kind, $extension)) {
            return self::error('Source MIME type is not accepted.');
        }
        $engine = strtolower((string) ($definition['engine'] ?? ''));
        $imageEngine = in_array($engine, ['imagemagick', 'simple-image', 'trusted-php'], true);
        if (str_starts_with($mime, 'image/')) {
            $imageInfo = @getimagesizefromstring($body);
            if (($imageEngine && self::sourceBytesLookLikeSvg($body, $mime))
                || ($imageEngine && !self::imageContentMatchesMime(is_array($imageInfo) ? $imageInfo : null, $mime, substr($body, 0, 64)))) {
                return self::error('Source image content does not match its MIME type.');
            }
            if ($engine !== 'remote-node'
                && !PoffConverterImagePolicy::dimensionsWithinBudget(is_array($imageInfo) ? $imageInfo : null)) {
                return self::error('Source image exceeds the dimension or pixel limit.');
            }
        }

        $requestedFormat = (string) ($converter['format'] ?? ($definition['defaults']['format'] ?? 'webp'));
        if (!self::formatAllowed($requestedFormat, $definition)) {
            return self::error('Output format is not supported.');
        }
        $format = self::normalizeFormat($requestedFormat);
        $outputMime = $engine === 'trusted-php'
            ? strtolower(trim((string) ($definition['formatMimeTypes'][$format] ?? '')))
            : ($engine === 'text-copy'
                ? self::textMimeFromFormat($format, $sourceName, $mime)
                : self::mimeFromFormat($format));
        if (!self::mimeAccepted($outputMime, $definition['outputs'] ?? [])) {
            return self::error('Output MIME type is not allowed.');
        }

        $payload['converter'] = $converter;
        $payload['source']['mimeType'] = $mime;
        return self::executeOwnerOperation($payload, $definition, $rootDir, $outputMime, $body);
    }

    /** Execute only owner-side engines after local/editor or peer admission. */

    private static function executeOwnerOperation(
        array $payload,
        array $definition,
        string $rootDir,
        string $outputMime,
        ?string $inlineBody = null
    ): array {
        $engine = strtolower((string) ($definition['engine'] ?? ''));
        if (!in_array($engine, ['text-copy', 'trusted-php', 'imagemagick', 'simple-image'], true)) {
            return self::error('Unsupported owner converter engine.');
        }
        $payload['converter']['format'] = self::normalizeFormat((string) (
            $payload['converter']['format'] ?? $definition['defaults']['format'] ?? 'source'
        ));
        if ($engine === 'trusted-php') {
            $body = $inlineBody;
            if ($body === null) {
                $root = realpath($rootDir);
                $sourcePath = str_replace('\\', '/', trim((string) ($payload['source']['path'] ?? ''), '/'));
                $fullPath = is_string($root) && $sourcePath !== ''
                    ? realpath($root . DIRECTORY_SEPARATOR . $sourcePath) : false;
                if (!is_string($fullPath) || !is_file($fullPath)
                    || !str_starts_with($fullPath, rtrim((string) $root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)) {
                    return self::error('Source file not found.');
                }
                $body = self::readBoundedFileContents($fullPath, self::MAX_SOURCE_BYTES);
            }
            return is_string($body)
                ? self::executeTrustedPhp($payload, $definition, $body, $outputMime, $rootDir, $inlineBody !== null)
                : self::error('Could not read source file.');
        }

        $run = static fn(array $request, string $inputRoot): array => $engine === 'text-copy'
            ? self::convertText($request, $definition, $inputRoot)
            : self::convertLocalImage($request, $definition, $inputRoot);
        if ($inlineBody === null) {
            return $run($payload, $rootDir);
        }

        // Peer bytes become a private input, never an arbitrary provider path.
        // Use the same text/image operation and always remove its workspace.
        $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
        $sourceName = basename(str_replace('\\', '/', (string) ($source['name'] ?? $source['path'] ?? 'source')));
        if (str_contains($sourceName, "\0")) {
            return self::error('Invalid source name.');
        }
        $workspace = self::privateImageWorkspace();
        if ($workspace === null) {
            return self::error('Failed to prepare inline source payload.');
        }
        $inputName = in_array($sourceName, ['', '.', '..'], true) ? 'source.bin' : $sourceName;
        $input = $workspace . DIRECTORY_SEPARATOR . $inputName;
        try {
            if (@file_put_contents($input, $inlineBody, LOCK_EX) !== strlen($inlineBody)) {
                return self::error('Failed to prepare inline source payload.');
            }
            $payload['source']['path'] = $inputName;
            $result = $run($payload, $workspace);
        } finally {
            @unlink($input);
            @rmdir($workspace);
        }
        if (($result['ok'] ?? false) !== true) {
            if (($result['error'] ?? '') === 'Local conversion unavailable or failed.') {
                $result['error'] = 'Offered converter failed.';
            }
            return $result;
        }
        if (($result['output']['size'] ?? 0) === 0 && $engine !== 'text-copy') {
            return self::error('Offered converter failed.');
        }
        $result['source']['path'] = (string) ($source['path'] ?? $sourceName);
        $result['generatedBy']['node'] = 'provider';
        unset($result['generatedBy']['folder'], $result['generatedBy']['outputFormat']);
        return $result;
    }

    private static function enforceExecutionTimeLimit(): bool
    {
        if (!function_exists('set_time_limit') || @set_time_limit(self::MAX_TRUSTED_PHP_SECONDS) !== true) {
            return false;
        }
        $limit = ini_get('max_execution_time');
        return is_string($limit) && (int) $limit > 0 && (int) $limit <= self::MAX_TRUSTED_PHP_SECONDS;
    }
}
