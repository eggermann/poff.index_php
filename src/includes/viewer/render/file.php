<?php

@require_once __DIR__ . '/../../Converter.php';

function renderFileViewer(string $relativePath, string $fullPath, ?array $fileConfigOverride = null, ?array $treeConfigOverride = null, ?string $nodeRootDir = null): void
{
    $converterTarget = cmsResolveConverterDefinitionViewerTarget($relativePath, $fullPath, $nodeRootDir);
    if (is_array($converterTarget)) {
        renderFolderViewer((string) $converterTarget['relativePath'], (string) $converterTarget['fullPath'], $nodeRootDir);
        return;
    }

    $hasPhysicalFile = is_file($fullPath);
    $fileConfig = $fileConfigOverride;
    if ($fileConfig === null && $hasPhysicalFile && class_exists('PoffConfig')) {
        $fileConfig = PoffConfig::readFileConfig(dirname($fullPath), basename($fullPath), PoffConfig::MAX_FOLDER_CONFIG_BYTES);
    }
    $treeConfig = $treeConfigOverride;
    if ($treeConfig === null && class_exists('PoffConfig')) {
        $treeConfig = cmsResolveConfiguredTreeItem(dirname($fullPath), $relativePath);
    }

    [$type, $mimeType, $work, $treeConfig, $fileConfig] = cmsResolveFileViewerState($relativePath, $fullPath, $fileConfig, $treeConfig);

    $linkState = cmsResolveFileViewerLinkState($fullPath, $type, $treeConfig, $fileConfig);
    $linkUrl = $linkState['linkUrl'];
    $configuredBaseUrl = $linkState['baseUrl'];
    $renderedHtml = $linkState['renderedHtml'];
    $previewUrl = $linkState['previewUrl'];
    $remoteAvailability = $linkState['remoteAvailability'];

    $externalMeta = is_array($fileConfig['external'] ?? null)
        ? $fileConfig['external']
        : (is_array($treeConfig['external'] ?? null) ? $treeConfig['external'] : []);
    if ($externalMeta !== []) {
        $externalMeta['generatedBy'] = $externalMeta['generatedBy'] ?? ($fileConfig['generatedBy'] ?? ($treeConfig['generatedBy'] ?? []));
    }
    if ($type !== 'htaccess' && ($externalMeta !== [] || $remoteAvailability !== null || $renderedHtml !== '' || $previewUrl !== '' || ($type === 'link' && trim((string) ($linkUrl ?? '')) !== ''))) {
        $work['template'] = 'external';
        $work['layout']['section'] = 'work';
        $work['layout']['sectionTemplate'] = '';
    }

    $converterPreview = cmsResolveConverterPreviewState($relativePath, $fullPath, $type, $mimeType, $fileConfig, $treeConfig, $nodeRootDir);
    if (is_array($converterPreview['work'] ?? null)) {
        $work = array_merge($work, $converterPreview['work']);
    }

    if (class_exists('PoffConfig')) {
        $work['layout'] = PoffConfig::prepareLayoutForView($work['layout'] ?? null, $relativePath, true, 'work');
    }

    $rawName = basename($relativePath);
    $context = cmsBuildFileViewerContext(
        $relativePath,
        $fullPath,
        $type,
        $mimeType,
        $work,
        $treeConfig,
        $fileConfig,
        $linkUrl,
        $previewUrl,
        $configuredBaseUrl,
        $renderedHtml,
        $externalMeta,
        $remoteAvailability
    );
    if (is_array($converterPreview['context'] ?? null)) {
        $context = array_merge($context, $converterPreview['context']);
    }

    $bodyContent = Worktype::render($type, $context);

    renderViewerShell([
        'type' => $type,
        'name' => $rawName,
        'title' => cmsResolveFileViewerTitle($rawName, $treeConfig, $fileConfig),
        'path' => $relativePath,
        'layout' => $work['layout'] ?? [],
        'bodyContent' => $bodyContent,
        'openHref' => ($linkUrl !== null && trim($linkUrl) !== '') ? $linkUrl : viewerAssetHref($relativePath),
        'openLabel' => ($linkUrl !== null && trim($linkUrl) !== '') ? 'Open Source' : 'Open Raw',
    ]);
}

function buildFileViewerSnapshotPayload(string $relativePath, string $fullPath, ?array $fileConfigOverride = null, ?array $treeConfigOverride = null, ?string $nodeRootDir = null): array
{
    $converterTarget = cmsResolveConverterDefinitionViewerTarget($relativePath, $fullPath, $nodeRootDir);
    if (is_array($converterTarget) && function_exists('cmsBuildFolderViewerSnapshotPayload')) {
        return cmsBuildFolderViewerSnapshotPayload(
            (string) $converterTarget['relativePath'],
            (string) $converterTarget['fullPath'],
            $nodeRootDir
        );
    }

    $hasPhysicalFile = is_file($fullPath);
    $fileConfig = $fileConfigOverride;
    if ($fileConfig === null && $hasPhysicalFile && class_exists('PoffConfig')) {
        $fileConfig = PoffConfig::readFileConfig(dirname($fullPath), basename($fullPath), PoffConfig::MAX_FOLDER_CONFIG_BYTES);
    }
    $treeConfig = $treeConfigOverride;
    if ($treeConfig === null && class_exists('PoffConfig')) {
        $treeConfig = cmsResolveConfiguredTreeItem(dirname($fullPath), $relativePath);
    }

    [$type, $mimeType, $work, $treeConfig, $fileConfig] = cmsResolveFileViewerState($relativePath, $fullPath, $fileConfig, $treeConfig);

    $linkState = cmsResolveFileViewerLinkState($fullPath, $type, $treeConfig, $fileConfig);
    $linkUrl = $linkState['linkUrl'];
    $configuredBaseUrl = $linkState['baseUrl'];
    $renderedHtml = $linkState['renderedHtml'];
    $previewUrl = $linkState['previewUrl'];
    $remoteAvailability = $linkState['remoteAvailability'];

    $externalMeta = is_array($fileConfig['external'] ?? null)
        ? $fileConfig['external']
        : (is_array($treeConfig['external'] ?? null) ? $treeConfig['external'] : []);
    if ($externalMeta !== [] || $remoteAvailability !== null) {
        $externalMeta['generatedBy'] = $externalMeta['generatedBy'] ?? ($fileConfig['generatedBy'] ?? ($treeConfig['generatedBy'] ?? []));
        $work['template'] = 'external';
        $work['layout']['section'] = 'work';
        $work['layout']['sectionTemplate'] = '';
    }

    $converterPreview = cmsResolveConverterPreviewState($relativePath, $fullPath, $type, $mimeType, $fileConfig, $treeConfig, $nodeRootDir);
    if (is_array($converterPreview['work'] ?? null)) {
        $work = array_merge($work, $converterPreview['work']);
    }

    if (class_exists('PoffConfig')) {
        $work['layout'] = PoffConfig::prepareLayoutForView($work['layout'] ?? null, $relativePath, true, 'work');
    }

    $snapshotContext = cmsBuildFileViewerContext(
        $relativePath,
        $fullPath,
        $type,
        $mimeType,
        $work,
        $treeConfig,
        $fileConfig,
        $linkUrl,
        $previewUrl,
        $configuredBaseUrl,
        $renderedHtml,
        $externalMeta,
        $remoteAvailability
    );
    if (is_array($converterPreview['context'] ?? null)) {
        $snapshotContext = array_merge($snapshotContext, $converterPreview['context']);
    }

    $rawName = basename($relativePath);
    $rendered = Worktype::render($type, $snapshotContext);
    return [
        'type' => $type,
        'name' => $rawName,
        'title' => cmsResolveFileViewerTitle($rawName, $treeConfig, $fileConfig),
        'path' => $relativePath,
        'layout' => $work['layout'] ?? [],
        'openHref' => ($linkUrl !== null && trim($linkUrl) !== '') ? $linkUrl : viewerAssetHref($relativePath),
        'openLabel' => ($linkUrl !== null && trim($linkUrl) !== '') ? 'Open Source' : 'Open Raw',
        'snapshotContext' => $snapshotContext,
        'renderedHtml' => $rendered,
    ];
}

function cmsResolveFileViewerTitle(string $rawName, array $treeConfig, array $fileConfig): string
{
    foreach ([$treeConfig['title'] ?? null, $fileConfig['title'] ?? null, $rawName] as $candidate) {
        $title = trim((string) $candidate);
        if ($title !== '') {
            return $title;
        }
    }

    return $rawName;
}

function cmsResolveConverterDefinitionViewerTarget(string $relativePath, string $fullPath, ?string $nodeRootDir = null): ?array
{
    if (!class_exists('Converter')) {
        return null;
    }

    if (strtolower(basename($relativePath)) !== 'converter.json') {
        return null;
    }

    $parentFullPath = dirname($fullPath);
    if (!is_dir($parentFullPath)) {
        return null;
    }

    $parentRelativePath = trim(str_replace('\\', '/', dirname($relativePath)), '.');
    if ($parentRelativePath === '') {
        return null;
    }

    $rootCandidates = is_string($nodeRootDir) && trim($nodeRootDir) !== ''
        ? [$nodeRootDir]
        : [];
    if ($rootCandidates === [] && function_exists('cmsProjectRootDir')) {
        $rootCandidates[] = cmsProjectRootDir($parentFullPath);
    }
    if ($rootCandidates === []) {
        $currentRoot = $parentFullPath;
        while ($currentRoot !== '' && $currentRoot !== DIRECTORY_SEPARATOR) {
            $rootCandidates[] = $currentRoot;
            $parentRoot = dirname($currentRoot);
            if ($parentRoot === $currentRoot) {
                break;
            }
            $currentRoot = $parentRoot;
        }
    }
    $seen = [];
    foreach ($rootCandidates as $candidateRoot) {
        $candidateRoot = is_string($candidateRoot) ? trim($candidateRoot) : '';
        if ($candidateRoot === '' || isset($seen[$candidateRoot])) {
            continue;
        }
        $seen[$candidateRoot] = true;
        if (Converter::definitionFromFolder($candidateRoot, $parentRelativePath) !== null) {
            return [
                'relativePath' => $parentRelativePath,
                'fullPath' => $parentFullPath,
            ];
        }
    }

    return null;
}

function cmsResolveFileViewerState(string $relativePath, string $fullPath, ?array $fileConfig, ?array $treeConfig): array
{
    $hasPhysicalFile = is_file($fullPath);
    $detectedType = detectFileType($fullPath);
    $configuredType = strtolower(trim((string) ($treeConfig['kind'] ?? ($treeConfig['type'] ?? ($fileConfig['kind'] ?? ($fileConfig['type'] ?? ''))))));
    $type = $configuredType === 'link' ? 'link' : $detectedType;
    $mimeType = $hasPhysicalFile ? MediaType::detectMimeType($fullPath, basename($fullPath)) : null;
    $workData = (isset($fileConfig['work']) && is_array($fileConfig['work'])) ? $fileConfig['work'] : [];
    if ($workData === [] && isset($treeConfig['work']) && is_array($treeConfig['work'])) {
        $workData = $treeConfig['work'];
    }

    $workTemplateKey = trim((string) ($workData['template'] ?? ''));
    $workDefinitionKey = $workTemplateKey !== '' ? $workTemplateKey : $type;
    $workDefaults = Worktype::definition($workDefinitionKey, $mimeType);
    $work = array_merge($workDefaults, $workData);
    if (class_exists('PoffConfig')) {
        $resolvedWorkState = PoffConfig::resolveWorkTemplateState(dirname($fullPath), $work, $type, $mimeType, basename($fullPath));
        if (is_array($resolvedWorkState['work'] ?? null)) {
            $work = $resolvedWorkState['work'];
        }
    }

    if ((!isset($work['template']) || trim((string) $work['template']) === '') && isset($workDefaults['template']) && is_string($workDefaults['template'])) {
        $work['template'] = $workDefaults['template'];
    }
    $work['type'] = $work['type'] ?? $type;

    return [$type, $mimeType, $work, $treeConfig ?? [], $fileConfig ?? []];
}

function cmsResolveFileViewerLinkState(string $fullPath, string $type, array $treeConfig, array $fileConfig): array
{
    $hasPhysicalFile = is_file($fullPath);
    $linkUrl = null;
    $configuredLinkUrl = trim((string) ($treeConfig['linkUrl'] ?? ($treeConfig['pageLink'] ?? ($treeConfig['pageUrl'] ?? ''))));
    $configuredBaseUrl = trim((string) ($treeConfig['baseUrl'] ?? ''));
    $configuredRenderedHtml = trim((string) ($treeConfig['renderedHtml'] ?? ''));
    if ($type === 'link' && $hasPhysicalFile) {
        $linkUrl = extractLinkFileUrl($fullPath);
    }
    if ($linkUrl === null && $configuredLinkUrl !== '') {
        $linkUrl = $configuredLinkUrl;
    }
    if ($type === 'htaccess') {
        $linkUrl = null;
    }

    $previewUrl = '';
    if ($linkUrl !== null) {
        $trimmedLinkUrl = trim($linkUrl);
        if ($trimmedLinkUrl !== '' && (cmsIsExternalLinkTarget($trimmedLinkUrl) || cmsIsCmsQueryLinkTarget($trimmedLinkUrl))) {
            $previewUrl = $trimmedLinkUrl;
        }
    }

    $renderedHtml = '';
    $remoteAvailability = null;
    $shouldInlineRemoteHtml = $previewUrl === '' || cmsIsRemoteCmsViewerLink($previewUrl);
    if ($shouldInlineRemoteHtml) {
        $renderedHtml = cmsResolveRemoteRenderedHtml([
            'linkUrl' => $linkUrl ?? '',
            'pageLink' => $fileConfig['pageLink'] ?? '',
            'pageUrl' => $fileConfig['pageUrl'] ?? '',
            'baseUrl' => $configuredBaseUrl !== '' ? $configuredBaseUrl : ($fileConfig['baseUrl'] ?? ($linkUrl ?? '')),
            'renderedHtml' => $configuredRenderedHtml !== '' ? $configuredRenderedHtml : trim((string) ($fileConfig['renderedHtml'] ?? '')),
        ], $remoteAvailability);
    }

    return [
        'linkUrl' => $linkUrl,
        'baseUrl' => $configuredBaseUrl !== '' ? $configuredBaseUrl : ($fileConfig['baseUrl'] ?? ($linkUrl ?? '')),
        'renderedHtml' => $renderedHtml,
        'previewUrl' => $previewUrl,
        'remoteAvailability' => $remoteAvailability,
    ];
}

function cmsIsRemoteCmsViewerLink(string $url): bool
{
    if (cmsParseExternalCmsViewerUrl($url) !== null) {
        return true;
    }

    $parts = parse_url(trim($url));
    if (is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https') {
        parse_str((string) ($parts['query'] ?? ''), $params);
        $nodeId = PoffNodeIdentity::normalizeId($params['nodeId'] ?? null);
        $workId = PoffConfig::normalizeWorkId($params['workId'] ?? null);
        if (($params['ajax'] ?? '') === 'resolve'
            && $nodeId !== ''
            && $workId !== '') {
            return true;
        }
    }
    $fragment = is_array($parts) ? trim((string) ($parts['fragment'] ?? '')) : '';
    return str_starts_with($fragment, '/');
}

function cmsBuildFileViewerContext(
    string $relativePath,
    string $fullPath,
    string $type,
    ?string $mimeType,
    array $work,
    array $treeConfig,
    array $fileConfig,
    ?string $linkUrl,
    string $previewUrl,
    string $configuredBaseUrl,
    string $renderedHtml,
    array $externalMeta,
    ?string $remoteAvailability = null
): array {
    $showInlineTextPreview = false;
    $textContent = '';
    $textPreviewTruncated = false;
    if (in_array($type, ['text', 'htaccess'], true) && is_file($fullPath)) {
        $markdown = ($work['template'] ?? '') === 'markdown';
        $showInlineTextPreview = $markdown || MediaType::shouldUseInlineTextPreview(basename($fullPath), $mimeType);
        if ($showInlineTextPreview) {
            $maxPreviewBytes = class_exists('PoffConfig') ? PoffConfig::MAX_LAYOUT_TEXT_FILE_BYTES : 2097152;
            if ($markdown) {
                $maxPreviewBytes = PoffMarkdown::MAX_BYTES;
            }
            $contents = cmsReadFilePrefix($fullPath, $maxPreviewBytes);
            if (is_string($contents)) {
                $textPreviewTruncated = strlen($contents) > $maxPreviewBytes;
                $textContent = $textPreviewTruncated ? substr($contents, 0, $maxPreviewBytes) : $contents;
            }
        }
    }

    $rawName = basename($relativePath);
    $rawSlug = $fileConfig['slug'] ?? preg_replace('/[^a-z0-9\-]+/i', '-', $rawName);
    $rawSlug = trim((string) $rawSlug, '-');
    $descriptionHtml = '';
    if (!empty($fileConfig['description'])) {
        $descriptionHtml = '<div class="work-description">' . nl2br(htmlspecialchars($fileConfig['description'], ENT_QUOTES, 'UTF-8')) . '</div>';
    }

    return [
        'path' => $relativePath,
        'viewerHref' => '?view=1&file=' . rawurlencode($relativePath),
        'viewUrl' => '?view=1&file=' . rawurlencode($relativePath),
        'workUrl' => '?view=1&file=' . rawurlencode($relativePath),
        'rawHref' => viewerAssetHref($relativePath),
        'assetUrl' => viewerAssetHref($relativePath),
        'mimeType' => $mimeType ?? '',
        'name' => $rawName,
        'title' => cmsResolveFileViewerTitle($rawName, $treeConfig, $fileConfig),
        'description' => $treeConfig['description'] ?? ($fileConfig['description'] ?? ''),
        'descriptionHtml' => $descriptionHtml,
        'linkUrl' => $linkUrl ?? '',
        'previewUrl' => $previewUrl,
        'baseUrl' => $configuredBaseUrl,
        'slug' => $rawSlug === '' ? 'item' : $rawSlug,
        'showInlineTextPreview' => $showInlineTextPreview,
        'textContent' => $textContent,
        'textPreviewTruncated' => $textPreviewTruncated,
        'renderedHtml' => $renderedHtml,
        'remoteAvailability' => $remoteAvailability,
        'external' => $externalMeta,
        'work' => $work,
    ];
}

function cmsResolveConverterPreviewState(string $relativePath, string $fullPath, string $type, ?string $mimeType, array $fileConfig, array $treeConfig, ?string $nodeRootDir = null): array
{
    if (!class_exists('Converter')) {
        return [];
    }

    $enabled = trim((string) ($_GET['converter_preview'] ?? ''));
    $converterId = trim((string) ($_GET['converter_id'] ?? ''));
    if ($enabled !== '1' || $converterId === '') {
        return [];
    }

    $rootDir = realpath($nodeRootDir ?? (function_exists('cmsProjectRootDir') ? cmsProjectRootDir() : ''));
    if (!is_string($rootDir)
        || $rootDir === ''
        || !is_dir($rootDir)
        || !function_exists('cmsIsEditorAuthenticated')
        || !cmsIsEditorAuthenticated($rootDir)
        || !function_exists('cmsEditModeAllowedForDirectory')
        || !cmsEditModeAllowedForDirectory(dirname($fullPath), $rootDir)) {
        return [];
    }

    $selected = Converter::normalizeSelectedConverter([
        'id' => $converterId,
        'path' => (string) ($_GET['converter_path'] ?? ''),
        'url' => (string) ($_GET['converter_url'] ?? ''),
        'format' => (string) ($_GET['converter_format'] ?? ''),
        'quality' => (string) ($_GET['converter_quality'] ?? ''),
        'saveMode' => (string) ($_GET['converter_save_mode'] ?? ''),
    ]);

    if (($_GET['converter_remote'] ?? '') === '1') return [];
    if (($_GET['converter_has_identity'] ?? '') === '1' || trim((string) ($_GET['converter_node_id'] ?? '')) !== '' || trim((string) ($_GET['converter_work_id'] ?? '')) !== '') {
        $selected['workIdentity'] = [
            'nodeId' => trim((string) ($_GET['converter_node_id'] ?? '')),
            'workId' => trim((string) ($_GET['converter_work_id'] ?? '')),
        ];
    }

    $rootCandidates = array_key_exists('workIdentity', $selected) ? [$rootDir] : array_unique([dirname($fullPath), $rootDir]);
    $definition = null;
    $resolvedRootDir = dirname($fullPath);
    foreach ($rootCandidates as $candidateRoot) {
        $candidateDefinition = null;
        if (array_key_exists('workIdentity', $selected)) {
            $candidateDefinition = Converter::definitionForSelection($selected, (string) $candidateRoot);
            if ($candidateDefinition !== null) {
                $definition = $candidateDefinition;
                $resolvedRootDir = (string) $candidateRoot;
                break;
            }
            continue;
        }
        if (trim((string) ($selected['path'] ?? '')) !== '') {
            $candidateDefinition = Converter::definitionFromFolder((string) $candidateRoot, (string) $selected['path']);
        }
        if ($candidateDefinition === null) {
            $candidateDefinition = Converter::definition((string) ($selected['id'] ?? ''), (string) $candidateRoot);
        }
        if ($candidateDefinition !== null) {
            $definition = $candidateDefinition;
            $resolvedRootDir = (string) $candidateRoot;
            break;
        }
    }
    if ($definition === null) {
        return [];
    }

    $extension = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION));
    $kind = strtolower(trim((string) ($treeConfig['kind'] ?? $type)));
    $mime = strtolower(trim((string) ($mimeType ?? ($fileConfig['mimeType'] ?? ''))));
    if (!Converter::matches($definition, $mime, $kind, $extension)) {
        return [];
    }

    $package = Converter::templatePackage($definition, $resolvedRootDir);
    if (!is_array($package)) {
        return [];
    }

    $format = strtolower(trim((string) ($selected['format'] ?? ($definition['defaults']['format'] ?? 'webp'))));
    $quality = strtolower(trim((string) ($selected['quality'] ?? ($definition['defaults']['quality'] ?? 'default'))));
    $saveMode = trim((string) ($selected['saveMode'] ?? ($definition['defaults']['saveMode'] ?? 'new-hidden-work')));
    $sourceName = basename($relativePath);
    $sourceDir = trim(dirname($relativePath), '.');
    $saveAs = ($format === 'source' || $format === '')
        ? $sourceName
        : (pathinfo($sourceName, PATHINFO_FILENAME) . '.' . $format);
    $selected['name'] = (string) ($definition['name'] ?? ($selected['name'] ?? 'converter'));
    $selected['folder'] = (string) ($definition['folder'] ?? '');
    $selected['templateFolder'] = (string) ($definition['templateFolder'] ?? '');
    $selected['label'] = (string) ($definition['label'] ?? ($selected['name'] ?? 'Converter'));
    $selected['accepts'] = is_array($definition['accepts'] ?? null) ? $definition['accepts'] : [];
    $selected['outputs'] = is_array($definition['outputs'] ?? null) ? $definition['outputs'] : [];
    $selected['formats'] = is_array($definition['formats'] ?? null) ? $definition['formats'] : [];
    $selected['engine'] = (string) ($definition['engine'] ?? '');
    $selected['ui'] = is_array($definition['ui'] ?? null) ? $definition['ui'] : [];
    $selected['format'] = $format;
    $selected['quality'] = $quality;
    $selected['saveMode'] = $saveMode;
    $sourceTextContent = cmsReadConverterPreviewSourceText($relativePath, $fullPath, $mime);
    if (PoffMarkdown::matches($relativePath) && $sourceTextContent === '' && @filesize($fullPath) !== 0) {
        // Never present an unreadable or over-limit document as an empty draft.
        return [];
    }

    return [
        'work' => [
            'type' => $type,
            'template' => '',
            'layout' => [
                'mode' => 'converter-preview',
                'name' => (string) ($definition['id'] ?? 'converter-preview'),
                'engine' => 'lightncandy',
                'storage' => 'filesystem',
                'directory' => (string) ($package['directory'] ?? ''),
                'localDirectory' => (string) ($package['directory'] ?? ''),
                'inheritedDirectory' => (string) ($package['directory'] ?? ''),
                'sectionDirectory' => (string) ($package['directory'] ?? ''),
                'section' => 'work',
                'template' => (string) ($package['template'] ?? ''),
                'sectionTemplate' => (string) ($package['workTemplate'] ?? ''),
                'css' => (string) ($package['css'] ?? ''),
                'js' => (string) ($package['js'] ?? ''),
            ],
        ],
        'context' => [
            'converterPreview' => true,
            'converter' => $selected,
            'source' => [
                'name' => $sourceName,
                'path' => $relativePath,
                'mimeType' => $mime,
                'extension' => $extension,
                'size' => is_file($fullPath) ? filesize($fullPath) : 0,
                'srcUrl' => viewerAssetHref($relativePath),
                'content' => $sourceTextContent,
            ],
            'textContent' => $sourceTextContent,
            'target' => [
                'folder' => $sourceDir === '' ? '' : $sourceDir,
                'saveAs' => $saveAs,
                'mode' => $saveMode,
            ],
            'status' => [
                'state' => 'ready',
            ],
        ],
    ];
}

function cmsReadConverterPreviewSourceText(string $relativePath, string $fullPath, string $mime): string
{
    if (!is_file($fullPath) || !is_readable($fullPath)) {
        return '';
    }

    $size = @filesize($fullPath);
    if ($size === false || $size > 1024 * 1024) {
        return '';
    }

    $fileName = basename($relativePath);
    $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
    $textExtensions = ['txt', 'md', 'markdown', 'csv', 'json', 'log', 'ini', 'yml', 'yaml', 'xml', 'html', 'htm', 'css', 'js', 'rtf', 'hbs', 'tpl', 'mustache', 'htaccess'];
    $textMimes = ['application/json', 'application/xml', 'application/javascript', 'application/x-javascript', 'application/rtf', 'text/rtf'];
    $isTextLike = str_starts_with($mime, 'text/')
        || in_array($mime, $textMimes, true)
        || in_array($extension, $textExtensions, true)
        || $fileName === '.htaccess';

    if (!$isTextLike) {
        return '';
    }

    $contents = cmsReadFilePrefix($fullPath, 1024 * 1024);
    return is_string($contents) && strlen($contents) <= 1024 * 1024 ? $contents : '';
}
