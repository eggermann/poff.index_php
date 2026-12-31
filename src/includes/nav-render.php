<?php

function cmsNavSlug(string $value): string
{
    if (class_exists('PoffConfig')) {
        return PoffConfig::slugify($value);
    }

    $slug = preg_replace('/[^a-z0-9]+/i', '-', strtolower($value));
    return trim((string) $slug, '-') ?: 'untitled';
}

function cmsNavEntry(string $name, string $path, string $type, string $icon, array $source = [], ?string $dataSrc = null, string $editQuery = ''): array
{
    $title = (string) ($source['title'] ?? $name);
    $slug = (string) ($source['slug'] ?? cmsNavSlug($title));
    $directViewUrl = '';
    if ($type !== 'folder') {
        $directViewUrl = cmsConfiguredTreeDirectLinkTarget($source);
        if ($directViewUrl === '' && strtolower(trim((string) ($source['type'] ?? ''))) === 'link') {
            $directViewUrl = cmsConfiguredTreeLinkTarget($source);
        }
    }
    $entry = [
        'name' => $name,
        'title' => $title,
        'path' => $path,
        'slug' => $slug,
        'icon' => $icon,
        'copyText' => (string) ($source['name'] ?? $name),
        'view_url' => $directViewUrl,
    ];

    if ($type === 'folder') {
        $entry['link'] = '?path=' . urlencode($path) . $editQuery;
    } else {
        $entry['data_src'] = $dataSrc ?? $path;
    }

    return $entry;
}

function cmsNavExternalFolderUrl(array $item, array $addresses): string
{
    $resolvedUrl = class_exists('PoffRemoteNodeAddresses')
        ? (PoffRemoteNodeAddresses::confirmedNodeUrl($addresses, $item)
            ?: PoffRemoteNodeAddresses::workUrl($addresses, $item))
        : '';
    if ($resolvedUrl === '') {
        $resolvedUrl = cmsConfiguredTreeLinkTarget($item);
    }

    $parts = parse_url(trim($resolvedUrl));
    if (!is_array($parts)
        || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || trim((string) ($parts['host'] ?? '')) === '') {
        return '';
    }

    return $resolvedUrl;
}

function cmsNavFolderOpenUrl(array $item, array $addresses): string
{
    if (class_exists('PoffRemoteNodeAddresses')
        && PoffRemoteNodeAddresses::workUrl($addresses, $item) !== '') {
        return '';
    }

    return cmsNavExternalFolderUrl($item, $addresses);
}

function cmsNavCopyPasteAttr(string $text): string
{
    $escaped = htmlspecialchars($text);
    $js = "event.preventDefault();event.stopPropagation();var t=" . json_encode($text) . ";var input=document.getElementById('prompt-input');if(input){var start=typeof input.selectionStart==='number'?input.selectionStart:input.value.length;var end=typeof input.selectionEnd==='number'?input.selectionEnd:input.value.length;var before=input.value.slice(0,start);var after=input.value.slice(end);var sep=before&&!/\\s$/.test(before)?' ':'';input.value=before+sep+t+after;if(typeof input.setSelectionRange==='function'){var caret=(before+sep+t).length;input.setSelectionRange(caret,caret);}input.focus({preventScroll:true});input.dispatchEvent(new Event('input',{bubbles:true}));}if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).catch(function(){});}return false;";
    return ' data-copy-text="' . $escaped . '" onclick="' . htmlspecialchars($js, ENT_QUOTES) . '"';
}

function cmsNavActionButton(string $label, string $title, string $class, string $icon, string $extraAttrs = ''): string
{
    return '<button type="button" class="nav-row-action ' . htmlspecialchars($class) . '" title="' . htmlspecialchars($title) . '" aria-label="' . htmlspecialchars($title) . '"' . $extraAttrs . '>'
        . '<span class="nav-row-action__icon" aria-hidden="true">' . $icon . '</span>'
        . '<span class="nav-row-action__label">' . htmlspecialchars($label) . '</span>'
        . '</button>';
}

function cmsNavActionGroup(string ...$buttons): string
{
    $buttons = array_values(array_filter($buttons, static fn($button) => trim((string) $button) !== ''));
    if ($buttons === []) {
        return '';
    }

    return '<div class="nav-row-actions">' . implode('', $buttons) . '</div>';
}

function cmsNavRowClass(bool $muted = false): string
{
    return 'nav-row' . ($muted ? ' nav-row-muted' : '');
}

function cmsNavIcon(string $name): string
{
    return match ($name) {
        'copy' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M7 2a2 2 0 00-2 2v8h2V4h6V2H7zm3 4a2 2 0 00-2 2v8a2 2 0 002 2h6a2 2 0 002-2V8a2 2 0 00-2-2h-6zm0 2h6v8h-6V8z"/></svg>',
        'move' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M10 3v14M3 10h14M10 3 7.5 5.5M10 3l2.5 2.5M17 10l-2.5-2.5M17 10l-2.5 2.5M10 17l-2.5-2.5M10 17l2.5-2.5M3 10l2.5-2.5M3 10l2.5 2.5"/></svg>',
        'delete' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M8.5 2a1.5 1.5 0 00-1.5 1.5V4H4.75a.75.75 0 000 1.5h.51l.62 8.19A2 2 0 007.87 16h4.26a2 2 0 001.99-1.81l.62-8.19h.51a.75.75 0 000-1.5H13V3.5A1.5 1.5 0 0011.5 2h-3zm3 2V3.5a.5.5 0 00-.5-.5h-3a.5.5 0 00-.5.5V4h4zm-3 3.25a.75.75 0 01.75.75v4.5a.75.75 0 01-1.5 0V6a.75.75 0 01.75-.75zm3.25.75a.75.75 0 10-1.5 0v4.5a.75.75 0 001.5 0V6z" clip-rule="evenodd"/></svg>',
        'hide' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M10 4c-4.5 0-8 3.5-8 6 0 1.1.5 2.4 1.4 3.5l1.5-1.5C4.4 11 4 10.2 4 10c0-1.2 2.7-4 6-4 .7 0 1.4.1 2 .3l1.6-1.6C12.5 4.2 11.3 4 10 4zm7.2 2.2-1.5 1.5C16.5 8.8 16 9.6 16 10c0 1.2-2.7 4-6 4-.7 0-1.4-.1-2-.3l-1.6 1.6c1.1.5 2.3.7 3.6.7 4.5 0 8-3.5 8-6 0-1.1-.5-2.4-1.4-3.5zM6.7 8.3l4.9 4.9c.6-.3 1.1-.8 1.4-1.4L8.1 6.9c-.6.3-1.1.8-1.4 1.4z"/></svg>',
        'show' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M10 4c-4.5 0-8 3.5-8 6s3.5 6 8 6 8-3.5 8-6-3.5-6-8-6zm0 10c-3 0-5.8-2.2-6.9-4 1.1-1.8 3.9-4 6.9-4s5.8 2.2 6.9 4c-1.1 1.8-3.9 4-6.9 4zm0-6a2 2 0 100 4 2 2 0 000-4z"/></svg>',
        'pending' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M10 2a8 8 0 100 16 8 8 0 000-16zm.75 4.25a.75.75 0 00-1.5 0v4.19c0 .2.08.39.22.53l2.5 2.5a.75.75 0 101.06-1.06l-2.28-2.28V6.25z"/></svg>',
        default => '',
    };
}

function cmsNavPathLooksLikeConverter(string $path): bool
{
    $normalized = trim(str_replace('\\', '/', $path), '/');
    if ($normalized === '') {
        return false;
    }

    return (bool) preg_match('~^converters/[^/]+(?:/.*)?$~', $normalized);
}

function cmsNavFolderWorkType(string $baseDir, string $relativePath): string
{
    $normalized = trim(str_replace('\\', '/', $relativePath), '/');
    if ($normalized === '') {
        return '';
    }

    if (cmsPathHasSymlinkComponent($baseDir, $normalized)) {
        return '';
    }

    $folderTarget = cmsResolvePhysicalTarget($baseDir, $normalized);
    if (!is_array($folderTarget) || ($folderTarget['type'] ?? '') !== 'folder') {
        return '';
    }

    $configPath = rtrim((string) $folderTarget['dir'], DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'poff.config.json';
    if (is_link($configPath) || !is_file($configPath)) {
        return '';
    }

    $configSize = @filesize($configPath);
    if ($configSize !== false && $configSize > PoffConfig::MAX_FOLDER_CONFIG_BYTES) {
        throw new LengthException('Folder configuration exceeds the navigation read limit.');
    }

    $decoded = PoffConfig::readStoredConfigFile($configPath, PoffConfig::MAX_FOLDER_CONFIG_BYTES);
    if (!is_array($decoded)) {
        return '';
    }

    return trim((string) (($decoded['work']['type'] ?? $decoded['type'] ?? '')));
}

function cmsNavIsConverterItem(array $item, bool $isFile, string $baseDir): bool
{
    if (!empty($item['isConverter'])) {
        return true;
    }

    if ($isFile) {
        return false;
    }

    $workType = trim((string) (($item['work']['type'] ?? $item['type'] ?? '')));
    if ($workType === 'converter') {
        return true;
    }

    $relativePath = trim((string) ($item['path'] ?? ''), "/\\");
    if ($relativePath === '') {
        return false;
    }

    if (cmsNavPathLooksLikeConverter($relativePath)) {
        return cmsNavFolderWorkType($baseDir, $relativePath) === 'converter' || !str_contains($relativePath, '/');
    }

    return cmsNavFolderWorkType($baseDir, $relativePath) === 'converter';
}

function cmsNavBadgeForItem(bool $isHidden, bool $isPendingApproval, bool $isApprovedExternal, bool $isConverter): string
{
    if ($isPendingApproval) {
        return '<span class="nav-link-badge nav-link-badge-pending">new</span>';
    }
    if ($isHidden) {
        return '<span class="nav-link-badge">hidden</span>';
    }
    if ($isApprovedExternal) {
        return '<span class="nav-link-badge nav-link-badge-approved">external</span>';
    }
    if ($isConverter) {
        return '<span class="nav-link-badge nav-link-badge-converter">converter</span>';
    }

    return '';
}

function cmsNavRenderItem(array $item, bool $editMode, bool $isFile, string $baseDir): string
{
    $isHidden = !empty($item['hidden']);
    $isPendingApproval = !empty($item['pendingApproval']);
    $isApprovedExternal = !empty($item['approvedExternal']) || !empty($item['externalWork']) || !empty($item['externalNode']);
    $isRemoteReference = (!empty($item['externalWork']) || !empty($item['externalNode']))
        && cmsResolvePhysicalTarget($baseDir, (string) ($item['path'] ?? '')) === null;
    $isDirectLocalTreeEntry = ($item['_directLocalTreeEntry'] ?? false) === true;
    $resolvedRemoteReference = $isRemoteReference && !$isDirectLocalTreeEntry && function_exists('cmsResolveConfiguredRemoteTreeReference')
        ? cmsResolveConfiguredRemoteTreeReference($baseDir, (string) ($item['path'] ?? ''))
        : null;
    $canChangeRemoteReference = !$isRemoteReference
        || $isDirectLocalTreeEntry
        || (is_array($resolvedRemoteReference) && ($resolvedRemoteReference['directEdge'] ?? false) === true);
    $remoteNodeId = (string) ($item['remoteNodeId'] ?? '');
    $remoteWorkId = trim((string) ($item['remoteWorkId'] ?? ''));
    $canCheckRemoteReference = $remoteNodeId !== ''
        && (($item['externalNode'] ?? false) === true
            || (class_exists('PoffConfig')
                ? PoffConfig::normalizeWorkId($remoteWorkId) !== ''
                : preg_match('/^poff_[a-z0-9._-]{1,120}$/iD', $remoteWorkId) === 1));
    $isConverter = cmsNavIsConverterItem($item, $isFile, $baseDir);
    $displayName = (string) ($item['title'] ?? $item['name']);
    $hiddenAttrs = $isHidden
        ? ' data-hidden="true" style="opacity:.48;filter:grayscale(1);"'
        : '';
    $navLinkClasses = 'nav-link'
        . ($isHidden ? ' nav-link-hidden' : '')
        . ($isPendingApproval ? ' nav-link-pending-approval' : '')
        . ($isApprovedExternal ? ' nav-link-approved-external' : '')
        . ($isConverter ? ' nav-link-converter' : '');
    $href = $isFile ? '#' : ($isHidden ? '#' : $item['link']);
    $dataAttrs = ' data-tree-item="1" data-path="' . htmlspecialchars($item['path']) . '" data-slug="' . htmlspecialchars($item['slug']) . '" data-is-file="' . ($isFile ? '1' : '0') . '"';

    if ($isRemoteReference && $editMode) {
        $dataAttrs .= ' data-reference-node="' . htmlspecialchars($remoteNodeId) . '"'
            . ' data-reference-work="' . htmlspecialchars($remoteWorkId) . '"';
    }
    if ($isFile) {
        $dataAttrs .= ' data-src="' . htmlspecialchars($item['data_src']) . '" data-file="' . htmlspecialchars($item['name']) . '"';
        if (trim((string) ($item['view_url'] ?? '')) !== '') {
            $dataAttrs .= ' data-view-url="' . htmlspecialchars((string) $item['view_url']) . '"';
        }
    }
    if (trim((string) ($item['externalFolderUrl'] ?? '')) !== '') {
        $dataAttrs .= ' data-external-folder-url="' . htmlspecialchars((string) $item['externalFolderUrl']) . '"';
    }

    $showSource = $editMode && $isRemoteReference && !$isPendingApproval && $remoteNodeId !== '';
    $source = '';
    if ($showSource) {
        $kind = $remoteWorkId === '' ? 'Node' : ($isFile ? 'File' : 'Folder');
        $address = (string) ($item['confirmedAddress'] ?? '');
        $origin = $address === '' ? 'No confirmed address' : (string) parse_url($address, PHP_URL_HOST);
        $source = '<span class="nav-reference-source" title="' . htmlspecialchars($remoteNodeId) . '">'
            . htmlspecialchars($kind . ' · ' . $origin) . '</span>';
    }

    return '<li class="' . cmsNavRowClass($isHidden && !$isPendingApproval) . ($showSource ? ' nav-row-remote' : '') . '">'
        . '<a class="' . $navLinkClasses . '" href="' . htmlspecialchars($href) . '"' . $dataAttrs . ' title="' . htmlspecialchars((string) ($item['name'] ?? $displayName)) . '"' . $hiddenAttrs . '>'
        . $item['icon'] . '<span class="nav-link__label">' . htmlspecialchars($displayName) . '</span>' . cmsNavBadgeForItem($isHidden, $isPendingApproval, $isApprovedExternal, $isConverter) . '</a>'
        . $source
        . cmsNavActionGroup(
            $isPendingApproval ? cmsNavActionButton('Review', 'Review external link submission', 'nav-row-action-review', cmsNavIcon('pending'), ' data-nav-action="review-external" data-nav-path="' . htmlspecialchars($item['path']) . '"') : '',
            $showSource ? cmsNavActionButton('Reconnect', 'Update the source node address', 'nav-row-action-reconnect', cmsNavIcon('move'), ' data-nav-action="reconnect-node" data-node-id="' . htmlspecialchars($remoteNodeId) . '"') : '',
            $showSource && $canCheckRemoteReference ? cmsNavActionButton('Check', $remoteWorkId === '' ? 'Check source Node identity now' : 'Check source Node and Work identity now', 'nav-row-action-check-reference', cmsNavIcon('show'), ' aria-live="polite" data-nav-action="check-reference" data-nav-path="' . htmlspecialchars((string) ($item['path'] ?? '')) . '"') : '',
            $editMode ? cmsNavActionButton('Copy', 'Copy + paste', 'nav-row-action-copy', cmsNavIcon('copy'), cmsNavCopyPasteAttr((string) ($item['copyText'] ?? $item['name']))) : '',
            $editMode && !$isPendingApproval && $canChangeRemoteReference ? cmsNavActionButton('Move', 'Move or rename this work', 'nav-row-action-move', cmsNavIcon('move'), ' data-nav-action="move-target" data-nav-path="' . htmlspecialchars($item['path']) . '"') : '',
            $editMode && !$isPendingApproval ? cmsNavActionButton($isHidden ? 'Unhide' : 'Hide', $isHidden ? 'Unhide in sidebar' : 'Hide from sidebar', 'nav-row-action-toggle', $isHidden ? cmsNavIcon('show') : cmsNavIcon('hide'), ' data-nav-action="toggle-visibility" data-nav-path="' . htmlspecialchars($item['path']) . '" data-nav-hidden="' . ($isHidden ? '1' : '0') . '"') : '',
            $editMode && !$isPendingApproval && $canChangeRemoteReference ? cmsNavActionButton(
                $isRemoteReference ? 'Unmount' : 'Delete',
                $isRemoteReference ? 'Remove this local reference; the source Work stays unchanged' : 'Delete item',
                'nav-row-action-delete',
                cmsNavIcon('delete'),
                ' data-nav-action="delete-target" data-nav-path="' . htmlspecialchars($item['path']) . '"'
                    . ($isRemoteReference ? ' data-nav-unmount="1"' : '')
            ) : ''
        )
        . '</li>';
}

// The browser also resolves routes from the embedded tree. Give guests the
// same visible entries there as in the initial and asynchronously loaded menu.
function cmsPublicNavigationTree(array $items): array
{
    $public = [];
    foreach ($items as $item) {
        if (!is_array($item) || ($item['visible'] ?? true) === false
            || trim((string) ($item['approvalStatus'] ?? '')) === 'pending'
            || in_array($item['name'] ?? '', ['.htaccess', '.layout'], true)) {
            continue;
        }
        if (is_array($item['children'] ?? null)) {
            $item['children'] = cmsPublicNavigationTree($item['children']);
        }
        $public[] = $item;
    }
    return $public;
}

function cmsRenderNavListMarkup(array $context): string
{
    $baseDir = (string) ($context['baseDir'] ?? '');
    $currentRelativePath = (string) ($context['currentRelativePath'] ?? '');
    $currentAbsolutePath = (string) ($context['currentAbsolutePath'] ?? '');
    $currentScript = (string) ($context['currentScript'] ?? '');
    $folderPoffConfig = $context['folderPoffConfig'] ?? null;
    $editQuery = (isset($_GET['edit']) && $_GET['edit'] === 'true') ? '&edit=true' : '';
    $scopeDir = is_dir($currentAbsolutePath) ? $currentAbsolutePath : dirname($currentAbsolutePath);
    $navEditorAuthenticated = cmsIsEditorAuthenticated($baseDir)
        && cmsEditModeAllowedForDirectory($scopeDir, $baseDir);
    $editMode = $editQuery !== '' && $navEditorAuthenticated;
    $navFolder = $currentRelativePath;
    $folderIcon = '<svg class="item-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M2 6a2 2 0 012-2h5l2 2h5a2 2 0 012 2v6a2 2 0 01-2 2H4a2 2 0 01-2-2V6z"/></svg>';
    $homeIcon = '<svg class="item-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path d="M10 3.2 2.5 9v8.5h5.5V12h4v5.5h5.5V9L10 3.2zm0 2.5 5 4v5.8h-2.5V10.5h-5V15.5H5V9.7l5-4z"/></svg>';
    $fileIcon = '<svg class="item-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M4 2a2 2 0 00-2 2v12a2 2 0 002 2h12a2 2 0 002-2V7.414A2 2 0 0017.414 6L12 1.586A2 2 0 0010.586 1H4zm6 10a2 2 0 100-4 2 2 0 000 4z" clip-rule="evenodd"/></svg>';

    ob_start();
    if ($navFolder !== '') {
        $homeNavConfig = is_dir($baseDir) ? PoffConfig::read($baseDir, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES) : [];
        $homeNavName = trim((string) ($homeNavConfig['title'] ?? $homeNavConfig['folderName'] ?? 'Home'));
        if ($homeNavName === '') {
            $homeNavName = 'Home';
        }
        $homeNavSlug = trim((string) ($homeNavConfig['slug'] ?? cmsNavSlug($homeNavName)), '-') ?: 'home';
        $homeLink = '?path=' . urlencode('') . $editQuery;
        echo '<li class="' . cmsNavRowClass() . '">'
            . '<a class="nav-link nav-link-home" href="' . htmlspecialchars($homeLink) . '" data-path="" data-slug="' . htmlspecialchars($homeNavSlug) . '" title="' . htmlspecialchars($homeNavName) . '">' . $homeIcon . htmlspecialchars($homeNavName) . '</a>'
            . '</li>';

        $parentRelativePath = dirname($navFolder);
        if ($parentRelativePath === '.') {
            $parentRelativePath = '';
        }
        $upLink = '?path=' . urlencode($parentRelativePath) . $editQuery;
        echo '<li class="' . cmsNavRowClass() . '">'
            . '<a class="nav-link nav-link-up" href="' . htmlspecialchars($upLink) . '"><svg class="item-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm.75-11.25a.75.75 0 00-1.5 0v4.59L7.3 9.7a.75.75 0 00-1.1 1.02l3.25 3.5a.75.75 0 001.1 0l3.25-3.5a.75.75 0 10-1.1-1.02l-1.95 2.1V6.75z" clip-rule="evenodd" transform="rotate(180 10 10)"/></svg> Go Up</a>'
            . cmsNavActionGroup(
                $editMode ? cmsNavActionButton('Copy', 'Copy + paste', 'nav-row-action-copy', cmsNavIcon('copy'), cmsNavCopyPasteAttr($parentRelativePath !== '' ? $parentRelativePath : '..')) : ''
            )
            . '</li>';
    }

    $currentNavConfig = is_array($folderPoffConfig ?? null) ? $folderPoffConfig : [];
    $currentNavName = (string) ($currentNavConfig['title'] ?? $currentNavConfig['folderName'] ?? basename($navFolder));
    $currentNavSlug = (string) ($currentNavConfig['slug'] ?? cmsNavSlug((string) ($currentNavConfig['title'] ?? $currentNavConfig['folderName'] ?? $currentNavName)));
    echo '<li class="' . cmsNavRowClass() . '">'
        . '<a class="nav-link nav-link-up" href="' . htmlspecialchars('?path=' . urlencode($navFolder) . $editQuery) . '" data-path="' . htmlspecialchars($navFolder) . '" data-slug="' . htmlspecialchars($currentNavSlug) . '" title="' . htmlspecialchars((string) ($currentNavConfig['folderName'] ?? $currentNavName)) . '">./ ' . htmlspecialchars($currentNavName) . '</a>'
        . cmsNavActionGroup(
            $editMode ? cmsNavActionButton('Copy', 'Copy + paste', 'nav-row-action-copy', cmsNavIcon('copy'), cmsNavCopyPasteAttr($currentNavName)) : ''
        )
        . '</li>';

    $navAbsolutePath = $currentAbsolutePath !== '' ? $currentAbsolutePath : $baseDir . ($navFolder ? DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $navFolder) : '');
    $navKind = file_exists($navAbsolutePath) ? (is_dir($navAbsolutePath) ? 'dir' : 'file') : 'missing';
    if ($navKind === 'file') {
        $navFolder = dirname($navFolder);
        if ($navFolder === '.') {
            $navFolder = '';
        }
        $navAbsolutePath = $baseDir . ($navFolder ? DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $navFolder) : '');
    }

    $directories = [];
    $files = [];
    $tree = $currentNavConfig['tree'] ?? null;

    if (is_array($tree)) {
        $addresses = PoffRemoteNodeAddresses::load($baseDir);
        foreach ($navEditorAuthenticated ? $tree : cmsPublicNavigationTree($tree) as $item) {
            $isHidden = isset($item['visible']) && $item['visible'] === false;
            $approvalStatus = trim((string) ($item['approvalStatus'] ?? ''));
            $isPendingApproval = $approvalStatus === 'pending';
            $isApprovedExternal = !empty($item['externalWork'])
                || (!empty($item['externalSubmission']) && $approvalStatus === 'approved');
            if ($isHidden && !$editMode && !$isPendingApproval) {
                continue;
            }

            $itemName = $item['name'] ?? '';
            if ($itemName === '' || ($currentRelativePath === '' && $itemName === $currentScript)) {
                continue;
            }
            $itemType = $item['type'] ?? 'file';
            $itemStoredPath = trim((string) ($item['path'] ?? $itemName), "/\\");
            $relativePath = $navFolder
                ? rtrim($navFolder, "/\\") . '/' . ($itemStoredPath !== '' ? $itemStoredPath : $itemName)
                : ($itemStoredPath !== '' ? $itemStoredPath : $itemName);

            $nodeId = $navEditorAuthenticated ? PoffNodeIdentity::normalizeId($item['remoteNodeId'] ?? null) : '';
            $entry = [
                '_directLocalTreeEntry' => true,
                'externalNode' => ($item['externalNode'] ?? false) === true,
                'externalWork' => ($item['externalWork'] ?? false) === true,
                'hidden' => $isHidden,
                'pendingApproval' => $isPendingApproval,
                'approvedExternal' => $isApprovedExternal,
                'remoteNodeId' => $nodeId,
                'confirmedAddress' => $nodeId === '' ? '' : PoffRemoteNodeAddresses::normalizeUrl($addresses[$nodeId] ?? null),
                'remoteWorkId' => $navEditorAuthenticated ? trim((string) ($item['remoteWorkId'] ?? '')) : '',
            ];

            if ($itemType === 'folder') {
                $folderEntry = cmsNavEntry($itemName, $relativePath, 'folder', $folderIcon, $item, null, $editQuery);
                if (!empty($item['externalWork']) || !empty($item['externalNode'])) {
                    $folderEntry['externalFolderUrl'] = cmsNavFolderOpenUrl($item, $addresses);
                }
                $directories[] = $folderEntry + $entry;
            } else {
                $fileEntry = cmsNavEntry($itemName, $relativePath, 'file', $fileIcon, $item, $relativePath, $editQuery);
                if ($itemType === 'parentlink') {
                    $fileEntry['externalFolderUrl'] = PoffRemoteNodeAddresses::parentLinkUrl($addresses, $item);
                    $fileEntry['view_url'] = '';
                } elseif (PoffRemoteNodeAddresses::workUrl($addresses, $item) !== '') {
                    $fileEntry['view_url'] = '';
                }
                $files[] = $fileEntry + $entry;
            }
        }
    } else {
        try {
            $directory = is_dir($navAbsolutePath) ? new FilesystemIterator($navAbsolutePath, FilesystemIterator::SKIP_DOTS) : false;
        } catch (Throwable) {
            $directory = false;
        }
        if ($directory !== false) {
            $entryLimit = class_exists('PoffConfig') ? PoffConfig::MAX_FOLDER_TREE_ITEMS : 5000;
            $entriesSeen = 0;
            $tooManyEntries = false;
            try {
                foreach ($directory as $fileInfo) {
                    $entriesSeen++;
                    if ($entriesSeen > $entryLimit) {
                        $tooManyEntries = true;
                        break;
                    }
                    $item = $fileInfo->getFilename();
                    if (cmsIsHiddenSystemEntry($item) || (!$editMode && $item === '.htaccess') || ($currentRelativePath === '' && $item === $currentScript)) {
                        continue;
                    }

                    $itemRelativePath = $navFolder ? rtrim($navFolder, "/\\") . '/' . $item : $item;
                    if ($fileInfo->isDir()) {
                        $directories[] = cmsNavEntry($item, $itemRelativePath, 'folder', $folderIcon, [], null, $editQuery);
                    } else {
                        $files[] = cmsNavEntry($item, $itemRelativePath, 'file', $fileIcon, [], $itemRelativePath, $editQuery);
                    }
                }
            } catch (Throwable) {
                $directories = [];
                $files = [];
                echo '<li>Error reading directory.</li>';
            }
            if ($tooManyEntries) {
                $directories = [];
                $files = [];
                echo '<li>Directory exceeds the navigation entry limit.</li>';
            }
        } else {
            echo '<li>Error reading directory.</li>';
        }
    }

    usort($directories, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    usort($files, fn($a, $b) => strcasecmp($a['name'], $b['name']));

    foreach ($directories as $dir) {
        echo cmsNavRenderItem($dir, $editMode, false, $baseDir);
    }

    if ($editMode) {
        $layoutVirtualPath = $navFolder !== '' ? rtrim($navFolder, "/\\") . '/.layout' : '.layout';
        $layoutHash = '#/' . str_replace('%2F', '/', rawurlencode($layoutVirtualPath));
        echo '<li class="' . cmsNavRowClass() . '">'
            . '<a class="nav-link nav-link-layout" href="' . htmlspecialchars($layoutHash) . '" data-layout-path="' . htmlspecialchars($layoutVirtualPath) . '">'
            . '<svg class="item-icon" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M3 4.75A1.75 1.75 0 014.75 3h10.5A1.75 1.75 0 0117 4.75v10.5A1.75 1.75 0 0115.25 17H4.75A1.75 1.75 0 013 15.25V4.75zm2 1a.75.75 0 000 1.5h10a.75.75 0 000-1.5H5zm0 3.5a.75.75 0 000 1.5h4.5a.75.75 0 000-1.5H5zm0 3.5a.75.75 0 000 1.5h7a.75.75 0 000-1.5H5z" clip-rule="evenodd"/></svg>'
            . '.layout</a>'
            . cmsNavActionGroup(
                cmsNavActionButton('Copy', 'Copy + paste', 'nav-row-action-copy', cmsNavIcon('copy'), cmsNavCopyPasteAttr($layoutVirtualPath))
            )
            . '</li>';
    }

    foreach ($files as $file) {
        echo cmsNavRenderItem($file, $editMode, true, $baseDir);
    }

    return (string) ob_get_clean();
}

/** Keep source and single-file navigation on the same bounded, read-only path. */
function cmsServeViewerNavigation(string $baseDir, string $currentRelativePath): void
{
    header('Cache-Control: private, no-store');
    $navTarget = cmsResolveViewerNavDirectory($baseDir, $currentRelativePath);
    if ($navTarget === null) {
        http_response_code(404);
        echo 'Path not found.';
        return;
    }
    $currentRelativePath = $navTarget['relativePath'];
    $currentAbsolutePath = $navTarget['dir'];
    $currentScript = basename($_SERVER['SCRIPT_NAME']);
    $outputBufferLevel = ob_get_level();
    try {
        $folderPoffConfig = class_exists('PoffConfig')
            ? PoffConfig::read($currentAbsolutePath, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES)
            : null;
        $navMarkup = cmsRenderNavListMarkup([
            'baseDir' => $baseDir,
            'currentRelativePath' => $currentRelativePath,
            'currentAbsolutePath' => $currentAbsolutePath,
            'currentScript' => $currentScript,
            'folderPoffConfig' => $folderPoffConfig,
        ]);
    } catch (LengthException) {
        while (ob_get_level() > $outputBufferLevel) {
            ob_end_clean();
        }
        http_response_code(413);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Folder exceeds the safe tree limits.';
        return;
    }

    header('Content-Type: text/html; charset=UTF-8');
    echo '<ul id="navList" class="nav-list">' . $navMarkup . '</ul>';
}
