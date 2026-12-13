<?php
declare(strict_types=1);

trait ConverterRemote
{
    public static function remoteDefinition(array $offered, array $node): ?array
    {
        $providerId = self::normalizeConverterId((string) ($offered['id'] ?? ''));
        $name = self::normalizeConverterName((string) ($offered['name'] ?? $providerId));
        $endpoint = trim((string) ($node['endpoint'] ?? ''));
        if ($providerId === '' || $name === '' || self::validateRemoteEndpoint($endpoint) !== null) {
            return null;
        }

        $nodeId = trim((string) ($node['id'] ?? parse_url($endpoint, PHP_URL_HOST) ?? 'remote'));
        if (array_key_exists('workIdentity', $offered) && $offered['workIdentity'] !== null) {
            $identity = $offered['workIdentity'];
            if (!is_array($identity) || trim((string) ($identity['nodeId'] ?? '')) !== $nodeId
                || trim((string) ($identity['workId'] ?? '')) === '') {
                return null;
            }
        }
        $nodeSlug = preg_replace('/[^a-z0-9._-]+/i', '-', strtolower($nodeId)) ?: 'remote';
        $definition = self::converterDefinition([
            'id' => 'converter/remote-' . $nodeSlug . '-' . $name,
            'name' => 'remote-' . $nodeSlug . '-' . $name,
            'label' => trim((string) ($offered['label'] ?? $name)) . ' · ' . $nodeId,
            'description' => (string) ($offered['description'] ?? ''),
            'accepts' => array_values((array) ($offered['accepts'] ?? [])),
            'outputs' => array_values((array) ($offered['outputs'] ?? [])),
            'formats' => array_values((array) ($offered['formats'] ?? [])),
            'formatMimeTypes' => is_array($offered['formatMimeTypes'] ?? null) ? $offered['formatMimeTypes'] : [],
            'engine' => 'remote-node',
            'enabled' => true,
            'defaults' => is_array($offered['defaults'] ?? null) ? $offered['defaults'] : [],
            'ui' => is_array($offered['ui'] ?? null) ? $offered['ui'] : [],
            'remote' => [
                'nodeId' => $nodeId,
                'endpoint' => $endpoint,
                'publicUrl' => (string) ($node['baseUrl'] ?? ''),
            ],
            'source' => 'remote-node-catalog',
        ]);
        $definition['providerConverterId'] = $providerId;
        $workIdentity = is_array($offered['workIdentity'] ?? null) ? $offered['workIdentity'] : null;
        $definition['workIdentity'] = $workIdentity !== null
            && trim((string) ($workIdentity['nodeId'] ?? '')) !== ''
            && trim((string) ($workIdentity['workId'] ?? '')) !== ''
                ? [
                    'nodeId' => trim((string) $workIdentity['nodeId']),
                    'workId' => trim((string) $workIdentity['workId']),
                ]
                : null;
        $definition['node'] = [
            'id' => $nodeId,
            'baseUrl' => (string) ($node['baseUrl'] ?? ''),
            'catalogUrl' => (string) ($node['catalogUrl'] ?? ''),
            'endpoint' => $endpoint,
            'converterId' => $providerId,
        ];
        return $definition;
    }

    private static function convertRemote(array $payload, array $definition, string $rootDir, string $expectedOutputMime): array
    {
        $converter = is_array($payload['converter'] ?? null) ? $payload['converter'] : [];
        $node = is_array($converter['node'] ?? null) ? $converter['node'] : [];
        $remote = is_array($definition['remote'] ?? null) ? $definition['remote'] : [];
        $endpoint = trim((string) ($node['endpoint'] ?? $remote['endpoint'] ?? ''));
        $validation = self::validateRemoteEndpoint($endpoint, self::isTrustedLocalPageoffConverterEndpoint($endpoint));
        if ($validation !== null) {
            return self::error($validation);
        }
        $scheme = strtolower((string) (parse_url($endpoint, PHP_URL_SCHEME) ?? ''));
        if (
            $scheme !== 'https'
            && !self::isTrustedLocalPageoffConverterEndpoint($endpoint)
        ) {
            return self::error('Remote converter requests require HTTPS.');
        }

        $remotePayload = $payload;
        $remotePayload['source'] = is_array($remotePayload['source'] ?? null)
            ? $remotePayload['source']
            : [];
        $remotePayload['source']['path'] = basename(str_replace(
            '\\',
            '/',
            (string) ($remotePayload['source']['path'] ?? $remotePayload['source']['name'] ?? 'source')
        ));
        $remotePayload['source']['srcUrl'] = '';
        $remotePayload['target'] = is_array($remotePayload['target'] ?? null)
            ? $remotePayload['target']
            : [];
        $remotePayload['target']['folder'] = '';
        $remotePayload['converter'] = is_array($remotePayload['converter'] ?? null)
            ? $remotePayload['converter']
            : [];
        $providerConverterId = trim((string) (
            $node['converterId']
            ?? $definition['providerConverterId']
            ?? $remotePayload['converter']['id']
            ?? ''
        ));
        if ($providerConverterId !== '') {
            $remotePayload['converter']['id'] = $providerConverterId;
            $remotePayload['converter']['name'] = self::normalizeConverterName($providerConverterId);
        }
        $remotePayload['converter']['node'] = 'provider';

        $providerNodeId = trim((string) ($node['id'] ?? $remote['nodeId'] ?? ''));
        $expectedIdentity = $converter['workIdentity'] ?? null;
        if ($expectedIdentity !== null && (!is_array($expectedIdentity)
            || trim((string) ($expectedIdentity['nodeId'] ?? '')) !== $providerNodeId
            || trim((string) ($expectedIdentity['workId'] ?? '')) === '')) {
            return self::error('Selected Work identity does not identify the remote provider capability.');
        }
        $response = self::httpPost($endpoint, $remotePayload, $providerNodeId);
        if (($response['ok'] ?? false) !== true) {
            $message = trim((string) ($response['error'] ?? ''));
            return self::error(
                $message !== '' ? $message : 'Remote converter request failed.',
                ['status' => $response['status'] ?? 0]
            );
        }
        $decoded = json_decode((string) ($response['body'] ?? ''), true);
        if (!is_array($decoded) || ($decoded['ok'] ?? false) !== true) {
            return self::error('Remote converter returned invalid response.');
        }
        if ($expectedIdentity !== null) {
            $actualIdentity = $decoded['generatedBy']['workIdentity'] ?? null;
            if (!is_array($actualIdentity)
                || trim((string) ($actualIdentity['nodeId'] ?? '')) !== trim((string) $expectedIdentity['nodeId'])
                || trim((string) ($actualIdentity['workId'] ?? '')) !== trim((string) $expectedIdentity['workId'])) {
                return self::error('Remote converter returned a different or missing Work identity.');
            }
        }
        $decoded['source'] = is_array($decoded['source'] ?? null) ? $decoded['source'] : [];
        $decoded['source']['path'] = (string) ($payload['source']['path'] ?? '');
        $outputMime = strtolower(trim((string) ($decoded['output']['mimeType'] ?? '')));
        if (!self::mimeAccepted($outputMime, $definition['outputs'] ?? [])) {
            return self::error('Remote output MIME type is not allowed.');
        }
        if ($outputMime !== $expectedOutputMime) {
            return self::error('Remote output MIME type does not match the selected format.');
        }
        $output = is_array($decoded['output'] ?? null) ? $decoded['output'] : [];
        if (array_key_exists('size', $output) && (!is_int($output['size']) || $output['size'] < 0 || $output['size'] > self::MAX_REMOTE_OUTPUT_BYTES)) {
            return self::error('Remote output size is invalid.');
        }
        if (array_key_exists('bodyBase64', $output)) {
            $encoded = $output['bodyBase64'];
            if (!is_string($encoded) || strlen($encoded) > (int) ceil(self::MAX_REMOTE_OUTPUT_BYTES * 4 / 3) + 4) {
                return self::error('Remote output body is invalid.');
            }
            $body = base64_decode($encoded, true);
            if (!is_string($body) || strlen($body) > self::MAX_REMOTE_OUTPUT_BYTES
                || (array_key_exists('size', $output) && $output['size'] !== strlen($body))) {
                return self::error('Remote output body is invalid.');
            }
            if (!self::outputImageMatchesMime($body, $outputMime)) {
                return self::error('Remote output image content does not match its MIME type.');
            }
        } elseif (!is_string($output['downloadUrl'] ?? null) || self::validateRemoteEndpoint($output['downloadUrl']) !== null) {
            return self::error('Remote output body is missing or download URL is invalid.');
        }

        $decoded['generatedBy'] = array_merge(
            is_array($decoded['generatedBy'] ?? null) ? $decoded['generatedBy'] : [],
            [
                'type' => 'converter',
                'name' => (string) ($definition['name'] ?? 'convert-remote-node'),
                'id' => (string) ($definition['id'] ?? 'converter/convert-remote-node'),
                'workIdentity' => $definition['workIdentity'] ?? null,
                'folder' => (string) ($definition['folder'] ?? ''),
                'node' => (string) ($node['id'] ?? $remote['nodeId'] ?? 'remote'),
                'engine' => (string) ($definition['engine'] ?? 'remote-node'),
                'endpoint' => $endpoint,
                'quality' => self::normalizeQuality((string) ($converter['quality'] ?? 'default')),
                'format' => self::normalizeFormat((string) ($converter['format'] ?? ($definition['defaults']['format'] ?? 'webp'))),
                'convertedAt' => date('c'),
            ]
        );

        return $decoded;
    }

    public static function validateRemoteEndpoint(string $url, bool $allowPrivate = false): ?string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            return 'Converter endpoint is invalid.';
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return 'Converter endpoint credentials and fragments are not allowed.';
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return 'Only http and https converter endpoints are allowed.';
        }
        if ($host === '') {
            return 'Converter endpoint host is missing.';
        }
        $devAllowsPrivate = $allowPrivate || getenv('POFF_ALLOW_PRIVATE_CONVERTER_HOSTS') === '1';
        if (!$devAllowsPrivate && self::hostIsPrivate($host)) {
            return 'Converter endpoint host is not allowed.';
        }
        return null;
    }

    public static function resolveRemoteAddresses(string $host, bool $allowPrivate = false): array
    {
        $host = trim(strtolower($host), '[]');
        if ($host === '') {
            return ['ok' => false, 'addresses' => [], 'error' => 'Converter endpoint host is missing.'];
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$host];
        } else {
            if (preg_match('/^(?:[0-9.]+|0x[0-9a-f.]+)$/i', $host)) {
                return ['ok' => false, 'addresses' => [], 'error' => 'Converter endpoint host uses an invalid numeric IP form.'];
            }
            $lookup = $GLOBALS['__poff_converter_dns_lookup'] ?? null;
            $records = is_callable($lookup) ? $lookup($host) : @dns_get_record($host, DNS_A | DNS_AAAA);
            $addresses = [];
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!is_array($record)) {
                        $addresses[] = (string) $record;
                        continue;
                    }
                    foreach (['ip', 'ipv6'] as $addressKey) {
                        if (isset($record[$addressKey])) {
                            $addresses[] = (string) $record[$addressKey];
                        }
                    }
                }
            }
            if ($addresses === []) {
                $ipv4 = @gethostbynamel($host);
                if (is_array($ipv4)) {
                    $addresses = $ipv4;
                }
            }
            $addresses = array_values(array_unique(array_filter($addresses, static fn(string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false)));
        }

        if ($addresses === []) {
            return ['ok' => false, 'addresses' => [], 'error' => 'Converter endpoint host did not resolve to an IP address.'];
        }
        foreach ($addresses as $address) {
            if (!$allowPrivate && !self::isPublicIpAddress($address)) {
                return ['ok' => false, 'addresses' => [], 'error' => 'Converter endpoint resolves to a private or reserved IP address.'];
            }
        }
        return ['ok' => true, 'addresses' => $addresses, 'error' => ''];
    }

    public static function httpRequestPinned(
        string $method,
        string $url,
        ?string $body,
        array $headers,
        int $timeoutSeconds,
        int $maxResponseBytes,
        bool $allowPrivate = false
    ): array {
        $validation = self::validateRemoteEndpoint($url, $allowPrivate);
        if ($validation !== null) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $validation];
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Converter endpoint is invalid.'];
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $resolution = self::resolveRemoteAddresses($host, $allowPrivate);
        if (($resolution['ok'] ?? false) !== true) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $resolution['error'] ?? 'Converter endpoint host is not allowed.'];
        }
        $pinnedAddress = (string) $resolution['addresses'][0];

        if (function_exists('curl_init')) {
            $responseBody = '';
            $tooLarge = false;
            $responseHeaders = [];
            $handle = curl_init($url);
            if ($handle === false) {
                return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Unable to initialize the pinned converter connection.'];
            }
            $resolveHost = str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host;
            $resolveAddress = str_contains($pinnedAddress, ':') ? '[' . trim($pinnedAddress, '[]') . ']' : $pinnedAddress;
            $resolve = $resolveHost . ':' . $port . ':' . $resolveAddress;
            curl_setopt_array($handle, [
                CURLOPT_CUSTOMREQUEST => strtoupper($method),
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => max(1, $timeoutSeconds),
                CURLOPT_CONNECTTIMEOUT => min(10, max(1, $timeoutSeconds)),
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_RESOLVE => [$resolve],
                CURLOPT_PROXY => '',
                CURLOPT_NOSIGNAL => true,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders, &$tooLarge, $maxResponseBytes): int {
                    $length = strlen($line);
                    $responseHeaders[] = trim($line);
                    if (preg_match('/^Content-Length:\\s*(\\d+)/i', $line, $matches)
                        && (int) $matches[1] > $maxResponseBytes) {
                        $tooLarge = true;
                        return 0;
                    }
                    return $length;
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$responseBody, &$tooLarge, $maxResponseBytes): int {
                    if (strlen($responseBody) + strlen($chunk) > $maxResponseBytes) {
                        $tooLarge = true;
                        return 0;
                    }
                    $responseBody .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if ($body !== null && strtoupper($method) !== 'GET') {
                curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
            }
            if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
                curl_setopt($handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            }
            $executed = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $error = curl_error($handle);
            curl_close($handle);
            if ($tooLarge) {
                return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'Remote response exceeds the allowed size.'];
            }
            return [
                'ok' => $executed !== false && $status >= 200 && $status < 300,
                'status' => $status,
                'body' => $executed !== false ? $responseBody : '',
                'error' => $executed === false ? $error : '',
            ];
        }

        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Pinned DNS transport requires the PHP cURL extension for hostnames.'];
        }
        $httpHeaders = implode("\r\n", $headers);
        $context = stream_context_create([
            'http' => [
                'method' => strtoupper($method),
                'header' => $httpHeaders,
                'content' => $body ?? '',
                'timeout' => max(1, $timeoutSeconds),
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'peer_name' => $host,
                'SNI_enabled' => true,
            ],
        ]);
        $response = self::readHttpResponse($url, $context, $maxResponseBytes, max(1, $timeoutSeconds));
        return [
            'ok' => !$response['tooLarge'] && $response['body'] !== false && $response['status'] >= 200 && $response['status'] < 300,
            'status' => $response['status'],
            'body' => $response['body'] !== false && !$response['tooLarge'] ? $response['body'] : '',
            'error' => $response['tooLarge'] ? 'Remote response exceeds the allowed size.' : '',
        ];
    }

    private static function definitionFromRemoteSelection(array $converter): ?array
    {
        $node = is_array($converter['node'] ?? null) ? $converter['node'] : [];
        if (array_key_exists('workIdentity', $converter) && $converter['workIdentity'] !== null) {
            $identity = $converter['workIdentity'];
            if (!is_array($identity) || trim((string) ($identity['nodeId'] ?? '')) === ''
                || trim((string) ($identity['nodeId'] ?? '')) !== trim((string) ($node['id'] ?? ''))
                || trim((string) ($identity['workId'] ?? '')) === '') {
                return null;
            }
        }
        $endpoint = trim((string) ($node['endpoint'] ?? ''));
        $providerId = trim((string) ($node['converterId'] ?? $converter['providerConverterId'] ?? ''));
        if ($endpoint === '' || $providerId === '') {
            return null;
        }

        if (self::validateRemoteEndpoint($endpoint) !== null) {
            return null;
        }

        $definition = self::converterDefinition([
            'id' => (string) ($converter['id'] ?? ''),
            'name' => (string) ($converter['name'] ?? $providerId),
            'label' => (string) ($converter['label'] ?? $converter['name'] ?? $providerId),
            'description' => (string) ($converter['description'] ?? ''),
            'accepts' => (array) ($converter['accepts'] ?? []),
            'outputs' => (array) ($converter['outputs'] ?? []),
            'formats' => (array) ($converter['formats'] ?? []),
            'formatMimeTypes' => is_array($converter['formatMimeTypes'] ?? null) ? $converter['formatMimeTypes'] : [],
            'engine' => 'remote-node',
            'enabled' => true,
            'defaults' => is_array($converter['defaults'] ?? null) ? $converter['defaults'] : [],
            'ui' => is_array($converter['ui'] ?? null) ? $converter['ui'] : [],
            'remote' => [
                'nodeId' => (string) ($node['id'] ?? 'remote'),
                'endpoint' => $endpoint,
                'publicUrl' => (string) ($node['baseUrl'] ?? ''),
            ],
            'source' => 'remote-node-catalog',
        ]);
        $definition['providerConverterId'] = self::normalizeConverterId($providerId);
        $workIdentity = is_array($converter['workIdentity'] ?? null) ? $converter['workIdentity'] : null;
        $definition['workIdentity'] = $workIdentity !== null
            && trim((string) ($workIdentity['nodeId'] ?? '')) !== ''
            && trim((string) ($workIdentity['workId'] ?? '')) !== ''
                ? [
                    'nodeId' => trim((string) $workIdentity['nodeId']),
                    'workId' => trim((string) $workIdentity['workId']),
                ]
                : null;
        $definition['node'] = $node;
        return $definition;
    }

    private static function hostIsPrivate(string $host): bool
    {
        $resolution = self::resolveRemoteAddresses($host, true);
        if (($resolution['ok'] ?? false) !== true) {
            return false;
        }
        foreach ($resolution['addresses'] as $address) {
            if (!self::isPublicIpAddress((string) $address)) {
                return true;
            }
        }
        return false;
    }

    private static function httpPost(string $url, array $payload, string $providerNodeId = ''): array
    {
        $override = $GLOBALS['__poff_converter_http_post'] ?? null;
        if (is_callable($override)) {
            $response = $override($url, ['Accept: application/json'], $payload);
            return is_array($response) ? $response : ['ok' => false, 'status' => 0, 'body' => ''];
        }
        $credentialsJson = getenv('POFF_CONVERTER_PEER_CREDENTIALS');
        $credentials = is_string($credentialsJson) ? json_decode($credentialsJson, true) : null;
        $credential = is_array($credentials) && is_array($credentials[$providerNodeId] ?? null)
            ? $credentials[$providerNodeId]
            : [];
        $peerId = trim((string) ($credential['peerId'] ?? ''));
        $secret = (string) ($credential['secret'] ?? '');
        $configuredOrigin = self::remoteEndpointOrigin((string) ($credential['origin'] ?? ''));
        $requestOrigin = self::remoteEndpointOrigin($url);
        if (
            $providerNodeId === ''
            || !preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $peerId)
            || strlen($secret) < 32
            || $configuredOrigin === ''
            || $requestOrigin === ''
            || !hash_equals($configuredOrigin, $requestOrigin)
        ) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Remote converter credentials do not match the selected provider.'];
        }
        $timestamp = (string) time();
        try {
            $nonce = bin2hex(random_bytes(16));
        } catch (Throwable $error) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Unable to create remote converter request signature.'];
        }
        $requestBody = self::encodeBoundedJson($payload, self::MAX_REMOTE_REQUEST_BYTES);
        if ($requestBody === null) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Remote converter request exceeds the allowed size.'];
        }
        $signature = self::peerRequestSignature($payload, $timestamp, $nonce, $secret, $requestBody);
        if ($signature === '') {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Unable to create remote converter request signature.'];
        }
        return self::httpRequestPinned(
            'POST',
            $url,
            $requestBody,
            [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-Poff-Node-Id: ' . $peerId,
                'X-Poff-Timestamp: ' . $timestamp,
                'X-Poff-Nonce: ' . $nonce,
                'X-Poff-Signature: ' . $signature,
            ],
            30,
            self::MAX_REMOTE_JSON_BYTES,
            self::isTrustedLocalPageoffConverterEndpoint($url) || getenv('POFF_ALLOW_PRIVATE_CONVERTER_HOSTS') === '1'
        );
    }

    private static function remoteUsesTextFormats(string $format, array $definition): bool
    {
        $normalized = self::normalizeFormat($format);
        if (!in_array($normalized, ['source', 'json', 'txt', 'md', 'html'], true)) {
            return false;
        }

        foreach (($definition['outputs'] ?? []) as $mime) {
            if (in_array(strtolower(trim((string) $mime)), ['application/json', 'text/plain', 'text/markdown', 'text/html'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function encodeBoundedJson(array $payload, int $maximumBytes): ?string
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded) || strlen($encoded) > $maximumBytes) {
            return null;
        }
        return $encoded;
    }

    private static function isTrustedLocalPageoffConverterEndpoint(string $url): bool
    {
        $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? ''));
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }
        if (!in_array($host, ['localhost', '127.0.0.1', '::1'], true) && !str_ends_with($host, '.localhost')) {
            return false;
        }
        $path = str_replace('\\', '/', trim((string) (parse_url($url, PHP_URL_PATH) ?? ''), '/'));
        foreach ([
            'worktypes/templates/converter/convert-pageoff-remote-text/converter.php',
            'worktypes/templates/converter/convert-text-editor/converter.php',
        ] as $trustedPath) {
            if ($path === $trustedPath || str_ends_with($path, '/' . $trustedPath)) {
                return true;
            }
        }
        return false;
    }

    private static function httpGet(string $url): array
    {
        $validation = self::validateRemoteEndpoint($url);
        if ($validation !== null) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => $validation];
        }
        return self::httpRequestPinned(
            'GET',
            $url,
            null,
            ['Accept: */*'],
            30,
            self::MAX_REMOTE_OUTPUT_BYTES,
            getenv('POFF_ALLOW_PRIVATE_CONVERTER_HOSTS') === '1'
        );
    }

    private static function readHttpResponse(string $url, $context, int $maxBytes, float $timeoutSeconds): array
    {
        $deadline = microtime(true) + max(0.001, $timeoutSeconds);
        $stream = @fopen($url, 'rb', false, $context);
        if ($stream === false) {
            return ['body' => false, 'status' => 0, 'tooLarge' => false];
        }

        $metadata = stream_get_meta_data($stream);
        $headers = is_array($metadata['wrapper_data'] ?? null) ? $metadata['wrapper_data'] : [];
        foreach ($headers as $header) {
            if (preg_match('/^Content-Length:\s*(\d+)/i', (string) $header, $matches)
                && (int) $matches[1] > $maxBytes) {
                fclose($stream);
                return ['body' => false, 'status' => self::statusFromHeaders($headers), 'tooLarge' => true];
            }
        }

        $body = '';
        while (!feof($stream)) {
            if (!self::setRemainingStreamTimeout($stream, $deadline)) {
                fclose($stream);
                return ['body' => false, 'status' => self::statusFromHeaders($headers), 'tooLarge' => false];
            }
            $remaining = $maxBytes + 1 - strlen($body);
            $chunk = fread($stream, min(8192, $remaining));
            if ($chunk === false) {
                fclose($stream);
                return ['body' => false, 'status' => self::statusFromHeaders($headers), 'tooLarge' => false];
            }
            $streamMetadata = stream_get_meta_data($stream);
            if (($streamMetadata['timed_out'] ?? false) || microtime(true) >= $deadline) {
                fclose($stream);
                return ['body' => false, 'status' => self::statusFromHeaders($headers), 'tooLarge' => false];
            }
            if ($chunk === '' && !feof($stream)) {
                fclose($stream);
                return ['body' => false, 'status' => self::statusFromHeaders($headers), 'tooLarge' => false];
            }
            $body .= $chunk;
            if (strlen($body) > $maxBytes) {
                fclose($stream);
                return ['body' => false, 'status' => self::statusFromHeaders($headers), 'tooLarge' => true];
            }
        }
        fclose($stream);
        return ['body' => $body, 'status' => self::statusFromHeaders($headers), 'tooLarge' => false];
    }

    private static function setRemainingStreamTimeout(mixed $stream, float $deadline): bool
    {
        $remaining = $deadline - microtime(true);
        if (!is_resource($stream) || $remaining <= 0) {
            return false;
        }
        $seconds = (int) floor($remaining);
        $microseconds = (int) ceil(($remaining - $seconds) * 1000000);
        if ($microseconds >= 1000000) {
            $seconds++;
            $microseconds = 0;
        }
        return @stream_set_timeout($stream, $seconds, $microseconds);
    }

    private static function remoteEndpointOrigin(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }
        $host = strtolower((string) $parts['host']);
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $defaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
        return $scheme . '://' . $host . ($defaultPort ? '' : ':' . $port);
    }

    private static function isPublicIpAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return filter_var(
                $address,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;
        }
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }
        $packed = @inet_pton($address);
        if (!is_string($packed) || strlen($packed) !== 16) {
            return false;
        }
        if (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return self::isPublicIpAddress((string) inet_ntop(substr($packed, 12, 4)));
        }
        if ((ord($packed[0]) & 0xe0) !== 0x20) {
            return false;
        }
        return filter_var(
            $address,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    private static function statusFromHeaders(array $headers): int
    {
        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', (string) $line, $matches)) {
                return (int) $matches[1];
            }
        }
        return 0;
    }
}
