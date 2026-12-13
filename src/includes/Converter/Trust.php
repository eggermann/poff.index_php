<?php
declare(strict_types=1);

trait ConverterTrust
{
    private static function trustedPhpImplementation(array $definition, string $rootDir, ?string &$expectedHash = null): ?string
    {
        if (($definition['engine'] ?? '') !== 'trusted-php') {
            return null;
        }
        $identity = is_array($definition['workIdentity'] ?? null) ? $definition['workIdentity'] : [];
        $nodeId = trim((string) ($identity['nodeId'] ?? ''));
        $workId = trim((string) ($identity['workId'] ?? ''));
        $execution = is_array($definition['execution'] ?? null) ? $definition['execution'] : [];
        $file = trim(str_replace('\\', '/', (string) ($execution['file'] ?? '')));
        if (
            $nodeId === ''
            || $workId === ''
            || $file === ''
            || basename($file) !== $file
            || preg_match('/^[A-Za-z0-9._-]+$/D', $file) !== 1
        ) {
            return null;
        }

        $registryJson = getenv('POFF_CONVERTER_TRUSTED_IMPLEMENTATIONS');
        $registry = is_string($registryJson) ? json_decode($registryJson, true) : null;
        $entry = is_array($registry) ? ($registry[$nodeId . ':' . $workId] ?? null) : null;
        if (!is_array($entry)) {
            return null;
        }
        $registeredPath = trim((string) ($entry['path'] ?? ''));
        $hash = strtolower(trim((string) ($entry['sha256'] ?? '')));
        if ($registeredPath === '' || !str_starts_with($registeredPath, DIRECTORY_SEPARATOR) || preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
            return null;
        }
        if (basename($registeredPath) !== $file) {
            return null;
        }

        $root = realpath($rootDir);
        $resolvedPath = realpath($registeredPath);
        $implementationSize = is_string($resolvedPath) && is_file($resolvedPath)
            ? @filesize($resolvedPath)
            : false;
        if (
            !is_string($root)
            || !is_string($resolvedPath)
            || is_link($registeredPath)
            || !is_file($resolvedPath)
            || !is_int($implementationSize)
            || $implementationSize > self::MAX_TRUSTED_PHP_IMPLEMENTATION_BYTES
            || ($resolvedPath === $root || str_starts_with($resolvedPath, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))
        ) {
            return null;
        }
        $actualHash = @hash_file('sha256', $resolvedPath);
        if (!is_string($actualHash) || !hash_equals($hash, $actualHash)) {
            return null;
        }
        $expectedHash = $hash;
        return $resolvedPath;
    }

    private static function executeTrustedPhp(
        array $payload,
        array $definition,
        string $sourceBody,
        string $expectedOutputMime,
        string $rootDir,
        bool $offered = false
    ): array {
        if (strlen($sourceBody) > self::MAX_SOURCE_BYTES) {
            return self::error('Source file is too large.');
        }
        $expectedHash = null;
        $implementationPath = self::trustedPhpImplementation($definition, $rootDir, $expectedHash);
        if (!is_string($implementationPath) || $implementationPath === '') {
            return self::error('Trusted PHP implementation is unavailable.');
        }

        $previousExecutionLimit = (int) ini_get('max_execution_time');
        $restoreExecutionLimit = $previousExecutionLimit === 0 || $previousExecutionLimit > self::MAX_TRUSTED_PHP_SECONDS;
        if ($restoreExecutionLimit && (!function_exists('set_time_limit') || @set_time_limit(self::MAX_TRUSTED_PHP_SECONDS) !== true)) {
            return self::error('Trusted PHP execution timeout could not be enforced.');
        }
        try {
            $implementationCode = self::readBoundedFileContents(
                $implementationPath,
                self::MAX_TRUSTED_PHP_IMPLEMENTATION_BYTES
            );
            if (!is_string($implementationCode) || !is_string($expectedHash) || !hash_equals($expectedHash, hash('sha256', $implementationCode))) {
                return self::error('Trusted PHP implementation changed after verification.');
            }
            if (!str_starts_with($implementationCode, '<?php')) {
                return self::error('Trusted PHP implementation has an invalid interface.');
            }
            $handler = eval(substr($implementationCode, 5));
            if (!is_callable($handler)) {
                return self::error('Trusted PHP implementation has an invalid interface.');
            }
            $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
            $converter = is_array($payload['converter'] ?? null) ? $payload['converter'] : [];
            $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];
            $handlerResult = $handler([
                'source' => [
                    'name' => basename((string) ($source['name'] ?? $source['path'] ?? 'source')),
                    'mimeType' => strtolower(trim((string) ($source['mimeType'] ?? ''))),
                    'size' => strlen($sourceBody),
                    'body' => $sourceBody,
                ],
                'converter' => [
                    'format' => self::normalizeFormat((string) ($converter['format'] ?? 'source')),
                    'quality' => self::normalizeQuality((string) ($converter['quality'] ?? 'default')),
                    'options' => is_array($converter['options'] ?? null) ? $converter['options'] : [],
                ],
                'target' => [
                    'saveAs' => self::sanitizeOutputName((string) ($target['saveAs'] ?? 'converted-output')),
                ],
            ]);
        } catch (Throwable $error) {
            return self::error('Trusted PHP converter failed.');
        } finally {
            if ($restoreExecutionLimit) {
                @set_time_limit($previousExecutionLimit);
            }
        }

        if (!is_array($handlerResult) || ($handlerResult['ok'] ?? true) !== true) {
            $message = is_array($handlerResult) ? trim((string) ($handlerResult['error'] ?? '')) : '';
            return self::error($message !== '' ? $message : 'Trusted PHP converter returned an invalid response.');
        }
        $output = is_array($handlerResult['output'] ?? null) ? $handlerResult['output'] : $handlerResult;
        $body = $output['body'] ?? null;
        $outputMime = strtolower(trim((string) ($output['mimeType'] ?? '')));
        if (!is_string($body) || $body === '' || strlen($body) > self::MAX_SOURCE_BYTES) {
            return self::error('Trusted PHP converter returned missing or oversized output.');
        }
        if (
            $outputMime === ''
            || $outputMime !== strtolower($expectedOutputMime)
            || !self::mimeAccepted($outputMime, (array) ($definition['outputs'] ?? []))
        ) {
            return self::error('Trusted PHP converter returned an unapproved output MIME type.');
        }
        if (!self::outputImageMatchesMime($body, $outputMime)) {
            return self::error('Trusted PHP converter returned invalid image content.');
        }

        $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];
        $source = is_array($payload['source'] ?? null) ? $payload['source'] : [];
        $requestedName = (string) ($output['name'] ?? $target['saveAs'] ?? 'converted-output');
        $outputName = self::sanitizeOutputName($requestedName);
        $converterOptions = is_array($payload['converter'] ?? null) ? $payload['converter'] : [];
        $format = self::normalizeFormat((string) ($converterOptions['format'] ?? 'source'));
        return [
            'ok' => true,
            'type' => 'converted-work',
            'source' => [
                'path' => (string) ($source['path'] ?? basename((string) ($source['name'] ?? 'source'))),
                'mimeType' => strtolower(trim((string) ($source['mimeType'] ?? ''))),
            ],
            'output' => [
                'name' => $outputName,
                'mimeType' => $outputMime,
                'kind' => MediaType::classifyExtension($outputName),
                'size' => strlen($body),
                'bodyBase64' => base64_encode($body),
            ],
            'generatedBy' => [
                'type' => 'converter',
                'name' => (string) ($definition['name'] ?? ''),
                'id' => (string) ($definition['id'] ?? ''),
                'workIdentity' => $definition['workIdentity'] ?? null,
                'node' => $offered ? 'provider' : 'local',
                'engine' => 'trusted-php',
                'format' => $format,
                'convertedAt' => date('c'),
            ],
        ];
    }

    public static function peerRequestSignature(
        array $payload,
        string $timestamp,
        string $nonce,
        string $secret,
        ?string $canonicalBody = null
    ): string
    {
        $body = $canonicalBody ?? json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($body) || $secret === '') {
            return '';
        }
        $canonical = "poff-converter/1\nPOST\nconvert-offered\n"
            . $timestamp . "\n" . $nonce . "\n" . hash('sha256', $body);
        return hash_hmac('sha256', $canonical, $secret);
    }
}
