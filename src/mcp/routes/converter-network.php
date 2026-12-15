<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../../includes/Converter.php';
require_once __DIR__ . '/../../includes/worktypes/templates/converter/peer-auth.php';

function mcpConverterNodeRouteUrl(string $nodeUrl, string $route): string
{
    $trimmed = trim($nodeUrl);
    if ($trimmed === '') {
        return '';
    }

    $parts = parse_url($trimmed);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return '';
    }

    $scheme = strtolower((string) $parts['scheme']);
    $host = (string) $parts['host'];
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    $path = (string) ($parts['path'] ?? '/index.php');
    if ($path === '' || str_ends_with($path, '/')) {
        $path .= 'index.php';
    }

    return $scheme . '://' . $host . $port . $path
        . '?mcp=1&route=' . rawurlencode($route);
}

function mcpConverterSensitiveFieldName(string $name): bool
{
    $normalized = strtolower(preg_replace('/[^a-z0-9]+/i', '', $name) ?? $name);
    return preg_match('/(?:password|passwd|secret|token|apikey|accesskey|privatekey|credential|authorization)/', $normalized) === 1;
}

function mcpConverterPublicMetadata(mixed $value, bool $insideSensitiveField = false): mixed
{
    if (!is_array($value)) {
        return $value;
    }

    $sensitiveField = $insideSensitiveField
        || (is_string($value['name'] ?? null) && mcpConverterSensitiveFieldName($value['name']))
        || (is_string($value['label'] ?? null) && mcpConverterSensitiveFieldName($value['label']));
    $safe = [];
    foreach ($value as $key => $child) {
        $normalizedKey = strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) $key) ?? (string) $key);
        if (mcpConverterSensitiveFieldName((string) $key)) {
            if (is_array($child)) {
                $safe[$key] = mcpConverterPublicMetadata($child, true);
            }
            continue;
        }
        if ($sensitiveField && in_array($normalizedKey, ['value', 'default', 'placeholder'], true)) {
            continue;
        }
        $safe[$key] = mcpConverterPublicMetadata($child, $insideSensitiveField);
    }

    return $safe;
}

function mcpConverterOfferDefinition(array $definition): array
{
    $identity = is_array($definition['workIdentity'] ?? null) ? $definition['workIdentity'] : null;
    if ($identity !== null && (trim((string) ($identity['nodeId'] ?? '')) === '' || trim((string) ($identity['workId'] ?? '')) === '')) {
        $identity = null;
    }
    return [
        'id' => (string) ($definition['id'] ?? ''),
        'type' => 'converter',
        'name' => (string) ($definition['name'] ?? ''),
        'label' => (string) ($definition['label'] ?? ($definition['name'] ?? '')),
        'description' => (string) ($definition['description'] ?? ''),
        'workIdentity' => $identity,
        'accepts' => array_values((array) ($definition['accepts'] ?? [])),
        'outputs' => array_values((array) ($definition['outputs'] ?? [])),
        'formats' => array_values((array) ($definition['formats'] ?? [])),
        'formatMimeTypes' => is_array($definition['formatMimeTypes'] ?? null) ? $definition['formatMimeTypes'] : [],
        'defaults' => mcpConverterPublicMetadata(is_array($definition['defaults'] ?? null) ? $definition['defaults'] : []),
        'ui' => mcpConverterPublicMetadata(is_array($definition['ui'] ?? null) ? $definition['ui'] : []),
    ];
}

function mcpConverterConsumePeerNonce(string $peerId, string $nonce): bool
{
    return PoffConverterPeerAuth::consumeNonce($peerId, $nonce);
}

function mcpConverterAuthenticatePeer(array $payload): bool
{
    return PoffConverterPeerAuth::authenticate($payload);
}

function handleConverterOffers(array $opts): array
{
    $rootDir = (string) ($opts['rootDir'] ?? '');
    $input = is_array($opts['input'] ?? null) ? $opts['input'] : [];
    $nodeUrl = trim((string) ($opts['nodeUrl'] ?? ''));
    if ($nodeUrl === '') {
        return [
            'ok' => false,
            'route' => 'converter-offers',
            'error' => 'Node URL must be provided by the request adapter.',
        ];
    }
    $stableNodeId = null;
    if (class_exists('PoffNodeIdentity')) {
        try {
            $stableNodeId = PoffNodeIdentity::read($rootDir);
        } catch (Throwable $error) {
            $stableNodeId = null;
        }
    }
    $nodeId = trim((string) ($opts['nodeId'] ?? $stableNodeId ?? parse_url($nodeUrl, PHP_URL_HOST) ?? 'poff-node'));

    $available = Converter::offerableFor(
        (string) ($input['mimeType'] ?? ''),
        (string) ($input['kind'] ?? ''),
        (string) ($input['extension'] ?? ''),
        $rootDir
    );

    return [
        'ok' => true,
        'route' => 'converter-offers',
        'protocol' => 'poff-converter/1',
        'node' => [
            'id' => $nodeId !== '' ? $nodeId : 'poff-node',
            'url' => $nodeUrl,
            'endpoint' => mcpConverterNodeRouteUrl($nodeUrl, 'convert-offered'),
        ],
        'converters' => array_map('mcpConverterOfferDefinition', $available),
    ];
}

function mcpConverterCatalogRequest(string $url, array $payload): array
{
    $override = $GLOBALS['__poff_converter_catalog_post'] ?? null;
    if (is_callable($override)) {
        $response = $override($url, $payload);
        return is_array($response) ? $response : ['ok' => false, 'status' => 0, 'body' => ''];
    }

    $requestBody = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if (!is_string($requestBody) || strlen($requestBody) > Converter::MAX_REMOTE_REQUEST_BYTES) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Converter catalog request exceeds the allowed size.'];
    }
    return Converter::httpRequestPinned(
        'POST',
        $url,
        $requestBody,
        ['Content-Type: application/json', 'Accept: application/json'],
        20,
        1048576,
        getenv('POFF_ALLOW_PRIVATE_CONVERTER_HOSTS') === '1'
    );
}

function handleRemoteConverters(array $opts): array
{
    $rootDir = (string) ($opts['rootDir'] ?? '');
    $input = is_array($opts['input'] ?? null) ? $opts['input'] : [];
    $path = trim((string) ($input['path'] ?? ''), "/\\");
    $access = mcpEditorAccessState($rootDir, $path);
    if (!$access['allowed']) {
        return array_merge(['route' => 'remote-converters'], $access);
    }

    $nodeUrl = trim((string) ($input['nodeUrl'] ?? ''));
    $catalogUrl = mcpConverterNodeRouteUrl($nodeUrl, 'converter-offers');
    $validation = Converter::validateRemoteEndpoint($catalogUrl);
    if ($validation !== null) {
        return ['ok' => false, 'route' => 'remote-converters', 'error' => $validation];
    }

    $request = [
        'mimeType' => strtolower(trim((string) ($input['mimeType'] ?? ''))),
        'kind' => strtolower(trim((string) ($input['kind'] ?? ''))),
        'extension' => strtolower(trim((string) ($input['extension'] ?? pathinfo($path, PATHINFO_EXTENSION)), '. ')),
    ];
    $response = mcpConverterCatalogRequest($catalogUrl, $request);
    if (($response['ok'] ?? false) !== true) {
        return [
            'ok' => false,
            'route' => 'remote-converters',
            'error' => 'Remote Poff converter catalog unavailable.',
            'status' => (int) ($response['status'] ?? 0),
        ];
    }

    $decoded = json_decode((string) ($response['body'] ?? ''), true);
    if (!is_array($decoded) || ($decoded['protocol'] ?? '') !== 'poff-converter/1') {
        return ['ok' => false, 'route' => 'remote-converters', 'error' => 'Invalid Poff converter catalog.'];
    }

    $node = is_array($decoded['node'] ?? null) ? $decoded['node'] : [];
    $nodeId = trim((string) ($node['id'] ?? parse_url($nodeUrl, PHP_URL_HOST) ?? 'remote'));
    $expectedNodeId = trim((string) ($input['nodeId'] ?? ''));
    if ($expectedNodeId !== '' && $expectedNodeId !== $nodeId) {
        return ['ok' => false, 'route' => 'remote-converters', 'error' => 'Remote converter provider identity does not match the selected Node.'];
    }
    $endpoint = mcpConverterNodeRouteUrl($nodeUrl, 'convert-offered');
    if (Converter::validateRemoteEndpoint($endpoint) !== null) {
        return ['ok' => false, 'route' => 'remote-converters', 'error' => 'Remote Poff converter endpoint is invalid.'];
    }

    $definitions = [];
    foreach ((array) ($decoded['converters'] ?? []) as $offered) {
        if (!is_array($offered)) {
            continue;
        }
        $definition = Converter::remoteDefinition($offered, [
            'id' => $nodeId,
            'baseUrl' => $nodeUrl,
            'catalogUrl' => $catalogUrl,
            'endpoint' => $endpoint,
        ]);
        if ($definition !== null && Converter::matches(
            $definition,
            $request['mimeType'],
            $request['kind'],
            $request['extension']
        )) {
            $identity = $definition['workIdentity'] ?? null;
            $key = is_array($identity) ? 'work:' . json_encode($identity) : 'legacy:' . $definition['id'];
            if (is_array($identity) && isset($definitions[$key])) {
                return ['ok' => false, 'route' => 'remote-converters', 'error' => 'Remote converter Work identity is ambiguous.'];
            }
            $definitions[$key] ??= $definition;
        }
    }

    return [
        'ok' => true,
        'route' => 'remote-converters',
        'protocol' => 'poff-converter/1',
        'node' => [
            'id' => $nodeId,
            'url' => $nodeUrl,
            'endpoint' => $endpoint,
        ],
        'available' => array_values($definitions),
    ];
}

function mcpPoffRegistryEndpoint(string $registryUrl, string $registryPath = ''): string
{
    $parts = parse_url(trim($registryUrl));
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return '';
    }

    $scheme = strtolower((string) $parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return '';
    }

    $host = (string) $parts['host'];
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    $path = (string) ($parts['path'] ?? '');
    if ($path === '' || str_ends_with($path, '/')) {
        $path = rtrim($path, '/') . '/index.php';
    }

    parse_str((string) ($parts['query'] ?? ''), $query);
    unset($query['mcp'], $query['route'], $query['authToken']);
    $query['edit'] = 'upload';
    if (trim($registryPath) !== '') {
        $query['path'] = trim($registryPath, "/\\");
    }

    return $scheme . '://' . $host . $port . $path . '?' . http_build_query($query);
}

function mcpPoffRegistryCategories(mixed $value): array
{
    $source = is_array($value)
        ? $value
        : (is_string($value) ? (preg_split('/\r?\n|,/', $value) ?: []) : []);
    $categories = [];
    foreach ($source as $candidate) {
        if (!is_scalar($candidate)) {
            continue;
        }
        $normalized = strtolower(trim((string) $candidate));
        $normalized = substr($normalized, 0, 24);
        if ($normalized === '' || in_array($normalized, $categories, true)) {
            continue;
        }
        $categories[] = $normalized;
        if (count($categories) >= 12) {
            break;
        }
    }
    return $categories;
}

function mcpPoffNodeCatalogUrls(string $pageUrl, string $path): array
{
    $parts = parse_url($pageUrl);
    if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
        return [];
    }

    $base = strtolower((string) $parts['scheme']) . '://' . (string) $parts['host'];
    if (isset($parts['port'])) {
        $base .= ':' . (int) $parts['port'];
    }
    $base .= (string) ($parts['path'] ?? '/index.php');

    return [
        'protocol' => 'poff-node/1',
        'baseUrl' => $base,
        'workCatalogUrl' => $base . '?' . http_build_query([
            'mcp' => '1',
            'route' => 'export-content',
            'path' => trim($path, "/\\"),
        ]),
        'converterCatalogUrl' => $base . '?' . http_build_query([
            'mcp' => '1',
            'route' => 'converter-offers',
        ]),
    ];
}

function mcpPoffRegistryRequest(string $url, array $payload): array
{
    $override = $GLOBALS['__poff_registry_post'] ?? null;
    if (is_callable($override)) {
        $response = $override($url, $payload);
        return is_array($response) ? $response : ['ok' => false, 'status' => 0, 'body' => ''];
    }
    return mcpConverterCatalogRequest($url, $payload);
}

function handleRegisterPoffNode(array $opts): array
{
    $rootDir = (string) ($opts['rootDir'] ?? '');
    $input = is_array($opts['input'] ?? null) ? $opts['input'] : [];
    $path = trim((string) ($input['path'] ?? ''), "/\\");
    $access = mcpEditorAccessState($rootDir, $path);
    if (!$access['allowed']) {
        return array_merge(['route' => 'register-node'], $access);
    }

    $target = mcpResolvePathInsideRoot($rootDir, $path);
    if ($target === null) {
        return ['ok' => false, 'route' => 'register-node', 'error' => 'Current work is unavailable.'];
    }
    $targetStat = @lstat($target);
    if (!is_array($targetStat)) {
        return ['ok' => false, 'route' => 'register-node', 'error' => 'Current work is unavailable.'];
    }
    try {
        $config = PoffConfig::withNodeMutationLock($rootDir, static function () use (
            $rootDir,
            $path,
            $target,
            $targetStat
        ): ?array {
            $currentTarget = mcpResolvePathInsideRoot($rootDir, $path);
            $currentStat = is_string($currentTarget) ? @lstat($currentTarget) : false;
            if ($currentTarget !== $target || !is_array($currentStat)
                || (int) ($currentStat['dev'] ?? -1) !== (int) ($targetStat['dev'] ?? -2)
                || (int) ($currentStat['ino'] ?? -1) !== (int) ($targetStat['ino'] ?? -2)) {
                return null;
            }
            return is_file($currentTarget)
                ? PoffConfig::ensureFileConfig(dirname($currentTarget), basename($currentTarget))
                : PoffConfig::read($currentTarget);
        });
    } catch (RuntimeException) {
        return ['ok' => false, 'route' => 'register-node', 'error' => 'Node is recovering an interrupted operation.'];
    }
    if (!is_array($config)) {
        return ['ok' => false, 'route' => 'register-node', 'error' => 'Current work moved or changed.'];
    }
    $work = is_array($config['work'] ?? null) ? $config['work'] : [];
    $categories = mcpPoffRegistryCategories($work['categories'] ?? ($work['category'] ?? []));
    $title = trim((string) ($config['title'] ?? $config['name'] ?? basename($target)));
    if ($title === '') {
        $title = $path !== '' ? basename($path) : 'Poff node';
    }

    $pageUrl = trim((string) ($input['pageUrl'] ?? ''));
    $pageValidation = Converter::validateRemoteEndpoint($pageUrl);
    if ($pageValidation !== null) {
        return ['ok' => false, 'route' => 'register-node', 'error' => 'Current page needs a public http or https URL.'];
    }

    $registryUrl = trim((string) ($input['registryUrl'] ?? 'https://pageoff.de/index.php'));
    $registryEndpoint = mcpPoffRegistryEndpoint(
        $registryUrl,
        (string) ($input['registryPath'] ?? '')
    );
    if ($registryEndpoint === '' || Converter::validateRemoteEndpoint($registryEndpoint) !== null) {
        return ['ok' => false, 'route' => 'register-node', 'error' => 'Poff registry URL is invalid.'];
    }

    $node = mcpPoffNodeCatalogUrls($pageUrl, $path);
    $response = mcpPoffRegistryRequest($registryEndpoint, [
        'source' => 'url',
        'linkName' => $title,
        'linkUrl' => $pageUrl,
        'categories' => $categories,
        'poffNode' => $node,
    ]);
    $decoded = json_decode((string) ($response['body'] ?? ''), true);
    if (!is_array($decoded)) {
        $decoded = [];
    }
    if (($response['ok'] ?? false) !== true || !empty($decoded['error'])) {
        return [
            'ok' => false,
            'route' => 'register-node',
            'error' => (string) ($decoded['error'] ?? 'Poff registry unavailable.'),
            'status' => (int) ($response['status'] ?? 0),
        ];
    }

    $uploaded = is_array($decoded['uploaded'][0] ?? null) ? $decoded['uploaded'][0] : [];
    return [
        'ok' => true,
        'route' => 'register-node',
        'registry' => $registryUrl,
        'pageUrl' => $pageUrl,
        'categories' => $categories,
        'node' => $node,
        'pendingApproval' => !empty($decoded['pendingApproval']) || !empty($uploaded['pendingApproval']),
        'updatedRegistration' => !empty($uploaded['updatedRegistration']),
    ];
}

function handleConvertOffered(array $opts): array
{
    $rootDir = (string) ($opts['rootDir'] ?? '');
    $payload = is_array($opts['payload'] ?? null) ? $opts['payload'] : [];
    if (($payload['__poffRequestTooLarge'] ?? false) === true) {
        return ['ok' => false, 'route' => 'convert-offered', 'error' => 'Converter request exceeds the allowed size.'];
    }
    if (!mcpConverterAuthenticatePeer($payload)) {
        return ['ok' => false, 'route' => 'convert-offered', 'error' => 'Authenticated converter peer request required.'];
    }
    $executionSlots = PoffConverterPeerAuth::acquireExecutionSlots(PoffConverterPeerAuth::requestPeerId());
    if ($executionSlots === false) {
        return [
            'ok' => false,
            'route' => 'convert-offered',
            'error' => 'Converter capacity is temporarily full.',
            'retryAfterSeconds' => 5,
        ];
    }
    try {
        $result = Converter::convertOffered($payload, $rootDir);
    } finally {
        PoffConverterPeerAuth::releaseExecutionSlots($executionSlots);
    }
    $result['route'] = 'convert-offered';
    return $result;
}
