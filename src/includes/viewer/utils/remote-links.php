<?php

function cmsResolveRemoteRenderedHtml(array $item, ?string &$availability = null): string
{
    $availability = null;
    $sourceUrl = trim((string) ($item['linkUrl'] ?? ($item['pageLink'] ?? ($item['pageUrl'] ?? ($item['baseUrl'] ?? '')))));
    $baseUrl = trim((string) ($item['baseUrl'] ?? ''));
    if ($baseUrl === '' && $sourceUrl !== '') {
        $baseUrl = cmsNormalizeRemoteAssetBaseUrl($sourceUrl);
    }

    $snapshotUrl = cmsResolveRemoteRenderedSnapshotSourceUrl($sourceUrl !== '' ? $sourceUrl : $baseUrl, $item);
    $expectedReference = cmsParseRemoteSnapshotReference($snapshotUrl);
    $hasIdentityReference = $expectedReference !== null
        || cmsRemoteSnapshotHasIdentityParameters($sourceUrl)
        || cmsRemoteSnapshotHasIdentityParameters($snapshotUrl);
    $identityConfirmed = !$hasIdentityReference;
    if ($hasIdentityReference) {
        $availability = 'Unknown';
    }
    if ($snapshotUrl !== '' && cmsIsExternalLinkTarget($snapshotUrl)) {
        $response = cmsHttpGetPublic($snapshotUrl, ['Accept: application/json']);
        if (is_array($response) && ($response['ok'] ?? false)) {
            $decoded = json_decode((string) ($response['body'] ?? ''), true);
            if ($expectedReference !== null && is_array($decoded)) {
                $responseNodeId = PoffNodeIdentity::normalizeId($decoded['nodeId'] ?? null);
                $responseWorkId = PoffConfig::normalizeWorkId($decoded['workId'] ?? null);
                if (($decoded['resolved'] ?? null) === false) {
                    $availability = 'Unavailable';
                } elseif (($decoded['resolved'] ?? null) === true && $responseNodeId !== '' && $responseWorkId !== '') {
                    $identityConfirmed = hash_equals($expectedReference['nodeId'], $responseNodeId)
                        && hash_equals($expectedReference['workId'], $responseWorkId);
                    $availability = $identityConfirmed ? 'Available for this reference' : 'Identity conflict';
                }
            }
            if ($identityConfirmed) {
                $renderedSnapshot = cmsRenderRemoteSnapshotHtml(is_array($decoded) ? $decoded : []);
                if ($renderedSnapshot !== '') {
                    return $renderedSnapshot;
                }
            }
        } elseif ($expectedReference !== null) {
            $availability = 'Unavailable';
        }
    }

    $sourceUrl = cmsResolveRemoteRenderedSourceUrl($sourceUrl !== '' ? $sourceUrl : $baseUrl, $item);
    if ($identityConfirmed && $sourceUrl !== '' && cmsIsExternalLinkTarget($sourceUrl)) {
        $response = cmsHttpGetPublic($sourceUrl, ['Accept: text/html']);
        if (is_array($response) && ($response['ok'] ?? false)) {
            $liveHtml = cmsSanitizeRemoteRenderedHtml(cmsNormalizeRenderedHtmlBaseUrl(
                cmsStripRemoteAppChrome(cmsExtractPreferredRemoteRenderedHtml(cmsExtractHtmlBodyFragment((string) ($response['body'] ?? '')))),
                $baseUrl
            ));
            if ($liveHtml !== '') {
                return $liveHtml;
            }
        }
    }

    $renderedHtml = trim((string) ($item['renderedHtml'] ?? ''));
    if ($renderedHtml !== '') {
        return cmsSanitizeRemoteRenderedHtml(cmsNormalizeRenderedHtmlBaseUrl(
            cmsStripRemoteAppChrome(cmsExtractPreferredRemoteRenderedHtml($renderedHtml)),
            $baseUrl
        ));
    }

    return '';
}

function cmsParseRemoteSnapshotReference(string $snapshotUrl): ?array
{
    $parts = parse_url(trim($snapshotUrl));
    if (!is_array($parts)) {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])) {
        return null;
    }

    $query = trim((string) ($parts['query'] ?? ''));
    if ($query === '') {
        return null;
    }
    parse_str($query, $params);

    $nodeId = PoffNodeIdentity::normalizeId($params['nodeId'] ?? null);
    $workId = PoffConfig::normalizeWorkId($params['workId'] ?? null);
    if (($params['ajax'] ?? '') !== 'snapshot'
        || $nodeId === ''
        || $workId === '') {
        return null;
    }

    return ['nodeId' => $nodeId, 'workId' => $workId];
}

function cmsRemoteSnapshotHasIdentityParameters(string $url): bool
{
    $parts = parse_url(trim($url));
    if (!is_array($parts)
        || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || empty($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])) {
        return false;
    }

    $query = trim((string) ($parts['query'] ?? ''));
    if ($query === '') {
        return false;
    }
    parse_str($query, $params);

    return in_array((string) ($params['ajax'] ?? ''), ['resolve', 'snapshot'], true)
        && (array_key_exists('nodeId', $params) || array_key_exists('workId', $params));
}

/** Fetch a public Folder export only from an operator-confirmed Node address. */
function cmsResolveRemoteFolderExport(string $rootDir, array $reference): ?array
{
    $nodeId = PoffNodeIdentity::normalizeId($reference['remoteNodeId'] ?? null);
    $workId = PoffConfig::normalizeWorkId($reference['remoteWorkId'] ?? null);
    if ($nodeId === '' || $workId === '') {
        return null;
    }

    $addresses = PoffRemoteNodeAddresses::load($rootDir);
    $address = PoffRemoteNodeAddresses::normalizeUrl($addresses[$nodeId] ?? '');
    if ($address === '') {
        return null;
    }

    $exportUrl = $address . '?' . http_build_query([
        'mcp' => '1',
        'route' => 'export-content',
        'nodeId' => $nodeId,
        'workId' => $workId,
    ], '', '&', PHP_QUERY_RFC3986);
    $response = cmsHttpGetPublic($exportUrl, ['Accept: application/json'], 16777216);
    $body = $response['body'] ?? null;
    if (empty($response['ok']) || !is_string($body) || strlen($body) > 16777216) {
        return null;
    }

    $payload = json_decode($body, true);
    if (!is_array($payload)
        || ($payload['route'] ?? '') !== 'export-content'
        || ($payload['allowed'] ?? false) !== true
        || PoffNodeIdentity::normalizeId($payload['source']['nodeId'] ?? null) !== $nodeId
        || !is_array($payload['root'] ?? null)
        || !hash_equals($workId, trim((string) ($payload['root']['workId'] ?? '')))
        || !is_array($payload['items'] ?? null)
        || count($payload['items']) > 5000) {
        return null;
    }

    return [
        'nodeId' => $nodeId,
        'workId' => $workId,
        'address' => $address,
        'payload' => $payload,
    ];
}

function cmsRemoteFolderUrlIsOnOwner(string $url, string $ownerAddress): bool
{
    $urlParts = parse_url(trim($url));
    $ownerParts = parse_url(trim($ownerAddress));
    if (!is_array($urlParts) || !is_array($ownerParts)
        || strtolower((string) ($urlParts['scheme'] ?? '')) !== 'https'
        || strtolower((string) ($ownerParts['scheme'] ?? '')) !== 'https'
        || isset($urlParts['user']) || isset($urlParts['pass']) || isset($urlParts['fragment'])
        || strtolower((string) ($urlParts['host'] ?? '')) !== strtolower((string) ($ownerParts['host'] ?? ''))
        || (int) ($urlParts['port'] ?? 443) !== (int) ($ownerParts['port'] ?? 443)) {
        return false;
    }

    return true;
}

function cmsRemoteFolderChildHref(
    string $nodeId,
    string $workId,
    string $mountNodeId,
    string $mountWorkId,
    string $mountPath,
    string $name
): string
{
    return '?' . http_build_query([
        'view' => '1',
        'remoteNodeId' => $nodeId,
        'remoteWorkId' => $workId,
        'remoteKind' => 'folder',
        'remoteMountNodeId' => $mountNodeId,
        'remoteMountWorkId' => $mountWorkId,
        'remoteMountPath' => $mountPath,
        'remoteName' => $name,
    ], '', '&', PHP_QUERY_RFC3986);
}

/** Convert remote export records to a small allowlisted local Worktype context. */
function cmsNormalizeRemoteFolderItems(
    array $items,
    string $nodeId,
    string $mountPath,
    string $ownerAddress,
    string $mountNodeId,
    string $mountWorkId,
    int $depth = 0,
    ?int &$itemCount = null
): array {
    if ($depth > 24) {
        throw new LengthException('Remote Folder export exceeds the viewer depth limit.');
    }
    $itemCount ??= 0;
    $normalized = [];
    foreach ($items as $item) {
        if (!is_array($item) || ++$itemCount > 5000) {
            throw new LengthException('Remote Folder export exceeds the viewer item limit.');
        }
        $name = trim((string) ($item['name'] ?? ''));
        if ($name === '' || strlen($name) > 255 || str_starts_with($name, '.')
            || str_contains($name, '/') || str_contains($name, '\\')
            || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            continue;
        }

        $type = strtolower(trim((string) ($item['type'] ?? 'file')));
        $isFolder = $type === 'folder' || ($item['isFolder'] ?? false) === true;
        $kind = strtolower(trim((string) ($item['kind'] ?? '')));
        $workId = PoffConfig::normalizeWorkId($item['workId'] ?? ($item['reference']['workId'] ?? null));
        $pageLink = trim((string) ($item['pageLink'] ?? ''));
        if (!cmsRemoteFolderUrlIsOnOwner($pageLink, $ownerAddress)) {
            $pageLink = '';
        }
        $srcUrl = trim((string) ($item['srcUrl'] ?? ''));
        if (!cmsRemoteFolderUrlIsOnOwner($srcUrl, $ownerAddress)) {
            $srcUrl = '';
        }
        if ($isFolder && $workId !== '') {
            $pageLink = cmsRemoteFolderChildHref($nodeId, $workId, $mountNodeId, $mountWorkId, $mountPath, $name);
        }

        $extension = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        $children = !empty($item['children']) && is_array($item['children'])
            ? cmsNormalizeRemoteFolderItems($item['children'], $nodeId, $mountPath, $ownerAddress, $mountNodeId, $mountWorkId, $depth + 1, $itemCount)
            : [];
        $normalized[] = [
            'name' => $name,
            'title' => substr(trim((string) ($item['title'] ?? $name)), 0, 1000),
            'type' => $isFolder ? 'folder' : 'file',
            'kind' => $kind,
            'path' => substr(trim((string) ($item['path'] ?? $name)), 0, 2048),
            'relativePath' => substr(trim((string) ($item['relativePath'] ?? $item['path'] ?? $name)), 0, 2048),
            'slug' => substr(trim((string) ($item['slug'] ?? '')), 0, 255),
            'isFolder' => $isFolder,
            'isFile' => !$isFolder,
            'isImage' => !$isFolder && ($kind === 'image' || in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'], true)),
            'isVideo' => !$isFolder && ($kind === 'video' || in_array($extension, ['mp4', 'webm', 'mov', 'm4v'], true)),
            'isAudio' => !$isFolder && ($kind === 'audio' || in_array($extension, ['mp3', 'wav', 'ogg', 'm4a', 'aac'], true)),
            'isPdf' => !$isFolder && ($kind === 'pdf' || $extension === 'pdf'),
            'isText' => !$isFolder && ($kind === 'text' || in_array($extension, ['txt', 'md', 'csv'], true)),
            'extension' => $extension,
            'size' => is_numeric($item['size'] ?? null) ? max(0, (int) $item['size']) : 0,
            'mimeType' => substr(trim((string) ($item['mimeType'] ?? '')), 0, 255),
            'pageLink' => $pageLink,
            'srcUrl' => $srcUrl,
            'children' => $children,
            'childCount' => count($children),
        ];
    }

    return $normalized;
}

function cmsNormalizeRemoteAssetBaseUrl(string $url): string
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return '';
    }

    $parts = parse_url($trimmed);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return rtrim($trimmed, '/');
    }

    $normalized = $parts['scheme'] . '://' . $parts['host'];
    if (isset($parts['port'])) {
        $normalized .= ':' . $parts['port'];
    }

    return $normalized;
}

function cmsRenderRemoteSnapshotHtml(array $snapshot): string
{
    $renderedHtml = trim((string) ($snapshot['renderedHtml'] ?? ($snapshot['render']['html'] ?? '')));
    if ($renderedHtml === '') {
        return '';
    }

    $baseUrl = trim((string) ($snapshot['assetsBaseUrl'] ?? ($snapshot['render']['assetsBaseUrl'] ?? ($snapshot['baseUrl'] ?? ''))));
    if ($baseUrl !== '') {
        $renderedHtml = cmsNormalizeRenderedHtmlBaseUrl($renderedHtml, $baseUrl);
    }

    return cmsSanitizeRemoteRenderedHtml(cmsStripRemoteAppChrome($renderedHtml));
}

function cmsParseExternalCmsViewerUrl(string $url): ?array
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return null;
    }

    $parts = parse_url($trimmed);
    if (!is_array($parts)) {
        return null;
    }

    $query = trim((string) ($parts['query'] ?? ''));
    if ($query === '') {
        return null;
    }

    parse_str($query, $params);
    $isFile = array_key_exists('file', $params);
    $path = $isFile ? ($params['file'] ?? '') : ($params['path'] ?? '');
    if (!is_scalar($path)) {
        $path = '';
    }
    $path = trim((string) $path, "/\\");
    if ($path === '' || (!array_key_exists('view', $params) && !$isFile)) {
        return null;
    }

    return ['path' => $path, 'isFile' => $isFile];
}

function cmsResolveRemoteRenderedSnapshotSourceUrl(string $sourceUrl, array $item): string
{
    $trimmed = trim($sourceUrl);
    if ($trimmed === '') {
        return '';
    }

    $parts = parse_url($trimmed);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return '';
    }

    $scheme = (string) $parts['scheme'];
    $host = (string) $parts['host'];
    $port = isset($parts['port']) ? ':' . $parts['port'] : '';
    $basePath = trim((string) ($parts['path'] ?? '/'));
    if ($basePath === '') {
        $basePath = '/';
    }
    $basePath = preg_replace('~/index\.php$~i', '/', $basePath);
    if (!is_string($basePath) || $basePath === '') {
        $basePath = '/';
    }

    $query = trim((string) ($parts['query'] ?? ''));
    if ($query !== '') {
        parse_str($query, $params);
        $nodeId = PoffNodeIdentity::normalizeId($params['nodeId'] ?? null);
        $workId = PoffConfig::normalizeWorkId($params['workId'] ?? null);
        if (($params['ajax'] ?? '') === 'resolve'
            && $nodeId !== ''
            && $workId !== '') {
            return $scheme . '://' . $host . $port . $basePath . '?' . http_build_query([
                'ajax' => 'snapshot',
                'nodeId' => $nodeId,
                'workId' => $workId,
            ], '', '&', PHP_QUERY_RFC3986);
        }
    }

    $fragment = trim((string) ($parts['fragment'] ?? ''));
    if ($fragment !== '' && str_starts_with($fragment, '/')) {
        $slug = trim(ltrim($fragment, '/'), "/\\");
        if ($slug !== '') {
            $origin = $scheme . '://' . $host . $port;
            $resolveUrl = $origin . $basePath . '?ajax=resolve&slug=' . rawurlencode($slug);
            $response = cmsHttpGetPublic($resolveUrl, ['Accept: application/json']);
            if (is_array($response) && ($response['ok'] ?? false)) {
                $payload = json_decode((string) ($response['body'] ?? ''), true);
                if (is_array($payload) && ($payload['resolved'] ?? false)) {
                    $resolvedPath = trim((string) ($payload['path'] ?? ''), "/\\");
                    if ($resolvedPath !== '') {
                        $isFile = array_key_exists('isFile', $payload)
                            ? (bool) $payload['isFile']
                            : trim((string) ($payload['type'] ?? 'file')) !== 'folder';
                        $query = $isFile ? '?ajax=snapshot&file=' : '?ajax=snapshot&path=';
                        return $origin . $basePath . $query . rawurlencode($resolvedPath);
                    }
                }
            }
        }
    }

    $cmsQuery = cmsParseExternalCmsViewerUrl($trimmed);
    if (is_array($cmsQuery)) {
        $query = '?ajax=snapshot' . ($cmsQuery['isFile'] ? '&file=' : '&path=') . rawurlencode((string) $cmsQuery['path']);
        return $scheme . '://' . $host . $port . $basePath . $query;
    }

    return '';
}

function cmsResolveRemoteRenderedSourceUrl(string $sourceUrl, array $item): string
{
    $trimmed = trim($sourceUrl);
    if ($trimmed === '') {
        return '';
    }

    $parts = parse_url($trimmed);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return $trimmed;
    }

    $fragment = trim((string) ($parts['fragment'] ?? ''));
    if ($fragment === '' || !str_starts_with($fragment, '/')) {
        return $trimmed;
    }

    $resolvedHashRoute = cmsResolveRemoteHashRouteSourceUrl($parts, $fragment);
    if ($resolvedHashRoute !== '') {
        return $resolvedHashRoute;
    }

    $targetPath = trim(ltrim($fragment, '/'), "/\\");
    if ($targetPath === '') {
        return $trimmed;
    }

    $isFolder = (($item['isFolder'] ?? false) === true) || trim((string) ($item['type'] ?? '')) === 'folder';
    $viewerQuery = $isFolder ? '?view=1&path=' : '?view=1&file=';

    return $parts['scheme'] . '://' . $parts['host']
        . (isset($parts['port']) ? ':' . $parts['port'] : '')
        . ($parts['path'] ?? '/')
        . $viewerQuery . rawurlencode($targetPath);
}

function cmsResolveRemoteHashRouteSourceUrl(array $parts, string $fragment): string
{
    $slug = trim(ltrim($fragment, '/'), "/\\");
    $scheme = trim((string) ($parts['scheme'] ?? ''));
    $host = trim((string) ($parts['host'] ?? ''));
    if ($slug === '' || $scheme === '' || $host === '') {
        return '';
    }

    $basePath = trim((string) ($parts['path'] ?? '/'));
    if ($basePath === '') {
        $basePath = '/';
    }
    $basePath = preg_replace('~/index\.php$~i', '/', $basePath);
    if (!is_string($basePath) || $basePath === '') {
        $basePath = '/';
    }

    $origin = $scheme . '://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $response = cmsHttpGetPublic(
        $origin . $basePath . '?ajax=resolve&slug=' . rawurlencode($slug),
        ['Accept: application/json']
    );
    if (!is_array($response) || !($response['ok'] ?? false)) {
        return '';
    }

    $payload = json_decode((string) ($response['body'] ?? ''), true);
    if (!is_array($payload) || !($payload['resolved'] ?? false)) {
        return '';
    }

    $resolvedPath = trim((string) ($payload['path'] ?? ''), "/\\");
    if ($resolvedPath === '') {
        return '';
    }

    $isFile = array_key_exists('isFile', $payload)
        ? (bool) $payload['isFile']
        : trim((string) ($payload['type'] ?? 'file')) !== 'folder';
    $query = $isFile ? '?view=1&file=' : '?view=1&path=';

    return $origin . $basePath . $query . rawurlencode($resolvedPath);
}
