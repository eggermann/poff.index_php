<?php

require_once __DIR__ . '/../../Core/Host.php';

function cmsCompactFolderRenderTree(array $items, int $depthRemaining): array
{
    $compacted = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $next = $item;
        if (isset($next['children']) && is_array($next['children'])) {
            if ($depthRemaining > 0) {
                $next['children'] = cmsCompactFolderRenderTree($next['children'], $depthRemaining - 1);
                $next['childCount'] = count($next['children']);
            } else {
                unset($next['children']);
            }
        }
        $compacted[] = $next;
    }

    return $compacted;
}

function cmsDominikEggermannRootStory(string $relativePath, array $folderConfig): string
{
    $folderName = strtolower(trim((string) ($folderConfig['folderName'] ?? '')));
    $requestHost = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    $requestHost = preg_replace('/:\\d+$/', '', $requestHost) ?? '';
    $isDominikSite = in_array($requestHost, ['dominikeggermann.com', 'www.dominikeggermann.com'], true)
        || $folderName === 'dominikeggermann.com';

    if (trim($relativePath, '/\\') !== '' || !$isDominikSite) {
        return '';
    }

    return '<section class="poff-owner-intro" aria-labelledby="poff-owner-intro-title">'
        . '<p class="poff-owner-intro__eyebrow">Dominik Eggermann</p>'
        . '<h2 id="poff-owner-intro-title">Work moving between image, film, and the in-between.</h2>'
        . '<p>This is a living studio archive: selections, experiments, and projects that keep changing shape. Start with a selection, then follow what catches you.</p>'
        . '<a class="poff-owner-intro__action" href="?view=1&amp;path=HRMueller-2">Open selected work <span aria-hidden="true">→</span></a>'
        . '</section>';
}

function cmsCompactFolderRenderContext(array $context): array
{
    $allItems = is_array($context['allItems'] ?? null) ? $context['allItems'] : [];
    $isRootFolder = trim((string) ($context['path'] ?? ''), '/\\') === '';
    $isLargeFolder = count($allItems) > 250;
    if (!$isRootFolder && !$isLargeFolder) {
        return $context;
    }

    $tree = is_array($context['tree'] ?? null) ? $context['tree'] : [];
    $compactedTree = cmsCompactFolderRenderTree($tree, 1);
    $context['tree'] = $compactedTree;
    $context['items'] = $compactedTree;

    if (is_array($context['workTree'] ?? null)) {
        unset($context['workTree']['children']);
    }

    foreach (['allItems', 'allFiles', 'allFolders', 'allImages', 'allVideos', 'allAudio', 'allPdfs', 'allTexts', 'allLinks', 'allOther'] as $key) {
        if (is_array($context[$key] ?? null)) {
            $context[$key] = array_slice($context[$key], 0, 250);
        }
    }

    return $context;
}

function cmsUseConfirmedWorkLinks(array $items, array $addresses): array
{
    foreach ($items as &$item) {
        if (!empty($item['isVirtual'])) {
            $nodeUrl = !empty($item['isParentLink'])
                ? PoffRemoteNodeAddresses::parentLinkUrl($addresses, $item)
                : PoffRemoteNodeAddresses::confirmedNodeUrl($addresses, $item);
            $url = $nodeUrl !== '' ? $nodeUrl : PoffRemoteNodeAddresses::workUrl($addresses, $item);
            if ($url !== '') {
                $viewerHref = $nodeUrl !== '' ? $url : cmsBuildViewerHrefFromRelativePath($item['relativePath'], $item['isFile']);
                foreach (['viewerHref', 'viewUrl', 'workUrl', 'pageLink', 'pageUrl'] as $field) {
                    $item[$field] = $viewerHref;
                }
                if ($nodeUrl !== '') {
                    foreach (['rawHref', 'assetUrl', 'assetLink', 'srcUrl', 'sourceUrl'] as $field) {
                        $item[$field] = $nodeUrl;
                    }
                }
                $item['linkUrl'] = $url;
            }
        }
        if (!empty($item['children'])) {
            $item['children'] = cmsUseConfirmedWorkLinks($item['children'], $addresses);
        }
    }
    return $items;
}

function cmsBuildFolderViewerSnapshotPayload(string $relativePath, string $fullPath, ?string $rootDir = null): array
{
    $folderConfig = null;
    if (class_exists('PoffConfig')) {
        $folderConfig = PoffConfig::read($fullPath, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES);
    }

    $workData = (isset($folderConfig['work']) && is_array($folderConfig['work'])) ? $folderConfig['work'] : [];
    $workTemplateKey = trim((string) ($workData['template'] ?? 'folder'));
    $workDefaults = Worktype::definition($workTemplateKey !== '' ? $workTemplateKey : 'folder');
    $work = array_merge($workDefaults, $workData);
    if (class_exists('PoffConfig')) {
        $resolvedWorkState = PoffConfig::resolveWorkTemplateState($fullPath, $work, 'folder');
        if (is_array($resolvedWorkState['work'] ?? null)) {
            $work = $resolvedWorkState['work'];
        }
    }
    if (!isset($work['template']) || trim((string) $work['template']) === '') {
        $work['template'] = $workTemplateKey !== '' ? $workTemplateKey : 'folder';
    }
    $work['type'] = $work['type'] ?? 'folder';
    $isConverterWork = strtolower(trim((string) ($work['type'] ?? ''))) === 'converter'
        || strtolower(trim((string) ($work['template'] ?? ''))) === 'converter';
    if (class_exists('PoffConfig')) {
        $work['layout'] = PoffConfig::prepareLayoutForView($work['layout'] ?? null, $relativePath, false, $isConverterWork ? 'work' : 'works');
    }

    $rawName = $folderConfig['folderName'] ?? basename($fullPath);
    if ($rawName === '') {
        $rawName = basename(rtrim($fullPath, DIRECTORY_SEPARATOR));
    }
    $rawSlug = $folderConfig['slug'] ?? preg_replace('/[^a-z0-9\-]+/i', '-', $rawName);
    $rawSlug = trim((string) $rawSlug, '-');
    $folderConfigPath = class_exists('PoffConfig') ? PoffConfig::configPath($fullPath) : '';
    $folderConfigBytes = $folderConfigPath !== '' && is_file($folderConfigPath)
        ? (int) (@filesize($folderConfigPath) ?: 0)
        : 0;
    $folderViewData = buildFolderViewerData($relativePath, $fullPath, $folderConfig, [
        'name' => $rawName,
        'title' => $folderConfig['title'] ?? $rawName,
        'slug' => $rawSlug === '' ? 'item' : $rawSlug,
    ], cmsFolderViewerResourceOptions($relativePath, $folderConfigBytes));
    $addresses = $rootDir === null ? [] : PoffRemoteNodeAddresses::load($rootDir);
    if ($addresses !== []) {
        foreach ($folderViewData as $key => $items) {
            if ($key === 'tree' || str_starts_with($key, 'all')) {
                $folderViewData[$key] = cmsUseConfirmedWorkLinks($items, $addresses);
            }
        }
        $folderViewData['workTree']['children'] = $folderViewData['tree'];
    }
    $tree = $folderViewData['tree'];
    $descriptionHtml = '';
    if (!empty($folderConfig['description'])) {
        $descriptionHtml = '<div class="work-description">' . nl2br(htmlspecialchars($folderConfig['description'], ENT_QUOTES, 'UTF-8')) . '</div>';
    }

    $viewerHref = '?view=1&path=' . rawurlencode($relativePath);
    $browseHref = '?path=';
    if ($relativePath !== '') {
        $browseHref .= rawurlencode($relativePath);
    }

    $converterDefinition = null;
    if ($isConverterWork && class_exists('Converter')) {
        $converterRootDir = is_string($rootDir) && trim($rootDir) !== ''
            ? $rootDir
            : (function_exists('cmsProjectRootDir') ? cmsProjectRootDir($fullPath) : dirname($fullPath));
        $converterDefinition = Converter::definitionFromFolder($converterRootDir, $relativePath);
    }

    $context = [
        'host' => $rootDir !== null ? PoffHost::publicInfo($folderConfig ?? [], $rootDir) : [],
        'path' => $relativePath,
        'viewerHref' => $viewerHref,
        'viewUrl' => $viewerHref,
        'workUrl' => $viewerHref,
        'rawHref' => $browseHref,
        'assetUrl' => $browseHref,
        'displayPath' => $relativePath === '' ? '.' : $relativePath,
        'name' => $rawName,
        'title' => $folderConfig['title'] ?? $rawName,
        'description' => $folderConfig['description'] ?? '',
        'descriptionHtml' => $descriptionHtml,
        'linkUrl' => $folderConfig['link'] ?? $folderConfig['url'] ?? '',
        'slug' => $rawSlug === '' ? 'item' : $rawSlug,
        'folderName' => $folderConfig['folderName'] ?? $rawName,
        'tree' => $tree,
        'workTree' => $folderViewData['workTree'],
        'allItems' => $folderViewData['allItems'],
        'allFiles' => $folderViewData['allFiles'],
        'allFolders' => $folderViewData['allFolders'],
        'allImages' => $folderViewData['allImages'],
        'allVideos' => $folderViewData['allVideos'],
        'allAudio' => $folderViewData['allAudio'],
        'allPdfs' => $folderViewData['allPdfs'],
        'allTexts' => $folderViewData['allTexts'],
        'allLinks' => $folderViewData['allLinks'],
        'allOther' => $folderViewData['allOther'],
        'hasItems' => $tree !== [],
        'itemCount' => count($tree),
        'allItemCount' => count($folderViewData['allItems']),
        'work' => $work,
    ];
    $context = cmsCompactFolderRenderContext($context);
    if ($isConverterWork) {
        $context['converter'] = [
            'id' => (string) ($converterDefinition['id'] ?? ''),
            'name' => (string) ($converterDefinition['name'] ?? basename($relativePath)),
            'label' => (string) ($converterDefinition['label'] ?? ($folderConfig['title'] ?? $rawName)),
            'accepts' => $converterDefinition['accepts'] ?? [],
            'outputs' => $converterDefinition['outputs'] ?? [],
            'formats' => $converterDefinition['formats'] ?? [],
            'engine' => (string) ($converterDefinition['engine'] ?? ''),
            'path' => (string) ($converterDefinition['path'] ?? $relativePath),
            'folder' => (string) ($converterDefinition['folder'] ?? $relativePath),
            'viewerHref' => (string) ($converterDefinition['viewerHref'] ?? $viewerHref),
            'url' => (string) ($converterDefinition['url'] ?? $viewerHref),
            'format' => (string) (($converterDefinition['defaults']['format'] ?? '')),
            'quality' => (string) (($converterDefinition['defaults']['quality'] ?? '')),
        ];
        $context['source'] = [
            'name' => '',
            'path' => '',
            'mimeType' => '',
        ];
        $context['target'] = [
            'saveAs' => '',
            'mode' => (string) (($converterDefinition['defaults']['saveMode'] ?? 'new-hidden-work')),
        ];
        $context['status'] = [
            'state' => 'ready',
        ];
    }

    $viewerType = $isConverterWork ? 'converter' : 'folder';
    $context['ownerStory'] = cmsDominikEggermannRootStory($relativePath, $folderConfig);
    $bodyContent = Worktype::render($viewerType, $context);

    return [
        'type' => $viewerType,
        'name' => $rawName,
        'title' => $folderConfig['title'] ?? $rawName,
        'path' => $relativePath,
        'layout' => $work['layout'] ?? [],
        'bodyContent' => $bodyContent,
        'openHref' => $browseHref,
        'openLabel' => 'Open Folder',
        'snapshotContext' => $context,
        'renderedHtml' => $bodyContent,
    ];
}

function cmsRemoteFolderPresentationLayout(string $rootDir, string $mountPath): array
{
    $parentRelativePath = trim(str_replace('\\', '/', dirname($mountPath)), '/.');
    if ($parentRelativePath === '.') {
        $parentRelativePath = '';
    }
    $parentTarget = cmsResolvePhysicalTarget($rootDir, $parentRelativePath);
    if (!is_array($parentTarget) || ($parentTarget['type'] ?? '') !== 'folder') {
        return PoffConfig::prepareLayoutForView(null, $parentRelativePath, false, 'works');
    }

    $parentDir = (string) ($parentTarget['dir'] ?? '');
    $parentConfig = PoffConfig::read($parentDir, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES);
    $parentConfig = PoffConfig::hydrateConfigLayout($parentConfig, $parentDir);
    $parentWork = is_array($parentConfig['work'] ?? null) ? $parentConfig['work'] : [];
    return PoffConfig::prepareLayoutForView(
        $parentWork['layout'] ?? null,
        $parentRelativePath,
        false,
        'works'
    );
}

function cmsFlattenRemoteFolderItems(array $items): array
{
    $flat = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $children = is_array($item['children'] ?? null) ? $item['children'] : [];
        unset($item['children']);
        $flat[] = $item;
        if ($children !== []) {
            array_push($flat, ...cmsFlattenRemoteFolderItems($children));
        }
    }
    return $flat;
}

function cmsBuildRemoteFolderViewerPayload(
    string $rootDir,
    array $reference,
    string $mountPath,
    ?array $mountReference = null
): ?array
{
    $mountReference ??= $reference;
    $mountPath = trim(sanitizeRelativePath($mountPath), "/\\");
    if ($mountPath === '' || cmsIsHiddenSystemPath($mountPath) || cmsPathHasSymlinkComponent($rootDir, $mountPath)) {
        return null;
    }
    // A moved mount belongs to its physical Parentfolder. Cached descendants in
    // the root tree cannot authorize navigation once the direct edge is gone.
    $edge = cmsResolveConfiguredRemoteTreeReference($rootDir, $mountPath);
    if (empty($edge['directEdge']) || ($edge['configured']['visible'] ?? true) === false
        || cmsIsHiddenSystemEntry((string) ($edge['configured']['name'] ?? ''))) {
        return null;
    }
    $mountedReference = $edge['configured'];
    $mountNodeId = PoffNodeIdentity::normalizeId($mountReference['remoteNodeId'] ?? null);
    $mountWorkId = PoffConfig::normalizeWorkId($mountReference['remoteWorkId'] ?? null);
    if (!is_array($mountedReference)
        || strtolower(trim((string) ($mountedReference['type'] ?? $mountedReference['kind'] ?? ''))) !== 'folder'
        || $mountNodeId === '' || $mountWorkId === ''
        || PoffNodeIdentity::normalizeId($mountedReference['remoteNodeId'] ?? null) !== $mountNodeId
        || !hash_equals(PoffConfig::normalizeWorkId($mountedReference['remoteWorkId'] ?? null), $mountWorkId)
        || PoffNodeIdentity::normalizeId($reference['remoteNodeId'] ?? null) !== PoffNodeIdentity::normalizeId($mountReference['remoteNodeId'] ?? null)) {
        return null;
    }

    $remoteExport = cmsResolveRemoteFolderExport($rootDir, $reference);
    if (!is_array($remoteExport)) {
        return null;
    }
    $export = $remoteExport['payload'];
    $nodeId = $remoteExport['nodeId'];
    $workId = $remoteExport['workId'];
    $root = is_array($export['root'] ?? null) ? $export['root'] : [];
    $itemCount = 0;
    $tree = cmsNormalizeRemoteFolderItems(
        $export['items'],
        $nodeId,
        $mountPath,
        $remoteExport['address'],
        $mountNodeId,
        $mountWorkId,
        0,
        $itemCount
    );
    $flatItems = cmsFlattenRemoteFolderItems($tree);
    $name = trim((string) ($root['name'] ?? $mountedReference['name'] ?? 'Remote Folder'));
    $title = trim((string) ($root['title'] ?? $mountedReference['title'] ?? $name));
    $parentLayout = cmsRemoteFolderPresentationLayout($rootDir, $mountPath);
    $work = Worktype::definition('folder');
    $work['type'] = 'folder';
    $work['template'] = 'folder';
    $work['layout'] = $parentLayout;

    $folderTree = [
        'name' => substr($name, 0, 255),
        'title' => substr($title, 0, 1000),
        'slug' => substr(trim((string) ($root['slug'] ?? '')), 0, 255),
        'type' => 'folder',
        'kind' => 'folder',
        'path' => $mountPath,
        'displayPath' => $mountPath,
        'viewerHref' => '?view=1&path=' . rawurlencode($mountPath),
        'viewUrl' => '?view=1&path=' . rawurlencode($mountPath),
        'workUrl' => '?view=1&path=' . rawurlencode($mountPath),
        'isFolder' => true,
        'isFile' => false,
        'childCount' => count($tree),
        'children' => $tree,
    ];
    $context = [
        'name' => substr($name, 0, 255),
        'title' => substr($title, 0, 1000),
        'folderName' => substr($name, 0, 255),
        'slug' => substr(trim((string) ($root['slug'] ?? '')), 0, 255),
        'path' => $mountPath,
        'displayPath' => $mountPath,
        'viewerHref' => '?view=1&path=' . rawurlencode($mountPath),
        'viewUrl' => '?view=1&path=' . rawurlencode($mountPath),
        'workUrl' => '?view=1&path=' . rawurlencode($mountPath),
        'rawHref' => '',
        'assetUrl' => '',
        'description' => substr(trim((string) ($root['description'] ?? '')), 0, 4000),
        'tree' => $tree,
        'items' => $tree,
        'workTree' => $folderTree,
        'allItems' => $flatItems,
        'allFiles' => array_values(array_filter($flatItems, static fn(array $item): bool => !empty($item['isFile']))),
        'allFolders' => array_values(array_filter($flatItems, static fn(array $item): bool => !empty($item['isFolder']))),
        'allImages' => array_values(array_filter($flatItems, static fn(array $item): bool => !empty($item['isImage']))),
        'allVideos' => array_values(array_filter($flatItems, static fn(array $item): bool => !empty($item['isVideo']))),
        'allAudio' => array_values(array_filter($flatItems, static fn(array $item): bool => !empty($item['isAudio']))),
        'allPdfs' => array_values(array_filter($flatItems, static fn(array $item): bool => !empty($item['isPdf']))),
        'allTexts' => array_values(array_filter($flatItems, static fn(array $item): bool => !empty($item['isText']))),
        'allLinks' => [],
        'allOther' => [],
        'hasItems' => $tree !== [],
        'itemCount' => count($tree),
        'allItemCount' => count($flatItems),
        'work' => $work,
        'remoteReference' => [
            'nodeId' => $nodeId,
            'workId' => $workId,
        ],
    ];
    $bodyContent = Worktype::render('folder', $context);

    return [
        'type' => 'folder',
        'name' => $context['name'],
        'title' => $context['title'],
        'path' => $mountPath,
        'layout' => $parentLayout,
        'bodyContent' => $bodyContent,
    ];
}

function renderRemoteFolderViewer(string $rootDir, array $reference, string $mountPath, ?array $mountReference = null): void
{
    $payload = cmsBuildRemoteFolderViewerPayload($rootDir, $reference, $mountPath, $mountReference);
    if (!is_array($payload)) {
        http_response_code(502);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<main><h1>Remote Folder unavailable</h1><p>The owner Node did not return this Folder Work identity.</p></main>';
        return;
    }

    renderViewerShell($payload);
}

function renderFolderViewer(string $relativePath, string $fullPath, ?string $rootDir = null): void
{
    $payload = cmsBuildFolderViewerSnapshotPayload($relativePath, $fullPath, $rootDir);
    renderViewerShell([
        'type' => $payload['type'],
        'name' => $payload['name'],
        'title' => $payload['title'],
        'path' => $payload['path'],
        'layout' => $payload['layout'],
        'bodyContent' => $payload['bodyContent'],
        'openHref' => $payload['openHref'],
        'openLabel' => $payload['openLabel'],
    ]);
}
