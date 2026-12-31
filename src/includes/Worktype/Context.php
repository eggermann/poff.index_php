<?php

trait WorktypeContextTrait
{
    use WorktypeDefinitionsTrait;
    use WorktypeStateTrait;

    private static function hasDefaultProfile(array $layout): bool
    {
        if (!empty($layout['files']['poff.profile.jpg'])) {
            return true;
        }
        // A standalone Node may have only a root profile, without layout metadata.
        if (($layout['baseHref'] ?? '') !== '.layout') {
            return false;
        }
        $root = defined('POFF_RUNTIME_NODE_ROOT') ? POFF_RUNTIME_NODE_ROOT : __DIR__;
        if (!defined('POFF_RUNTIME_NODE_ROOT') && defined('POFF_BASE_DIR') && is_string(POFF_BASE_DIR) && trim(POFF_BASE_DIR) !== '') {
            $root = realpath(trim(POFF_BASE_DIR));
        }
        return is_string($root) && !is_link($root . '/.layout')
            && !is_link($root . '/.layout/poff.profile.jpg') && is_file($root . '/.layout/poff.profile.jpg');
    }

    private static function buildRenderContext(string $kind, array $ctx, array $work, array $layout): array
    {
        $path = (string) ($ctx['path'] ?? '');
        $viewerHref = (string) ($ctx['viewerHref'] ?? self::defaultViewerHref($kind, $path));
        $rawHref = (string) ($ctx['rawHref'] ?? self::defaultAssetHref($kind, $path));
        $directoryPath = $kind === 'folder'
            ? trim($path, '/')
            : (str_contains($path, '/') ? trim(dirname($path), '/') : '');
        $parentPath = '';
        if ($directoryPath !== '') {
            $parentPath = trim(dirname($directoryPath), '/.');
        }
        $directoryPageLink = self::defaultViewerHref('folder', $directoryPath);
        $parentPageLink = $directoryPath !== '' ? self::defaultViewerHref('folder', $parentPath) : '';

        $context = [
            'kind' => $kind,
            'path' => $path,
            'directoryPath' => $directoryPath,
            'directoryPageLink' => $directoryPageLink,
            'showDirectoryPageLink' => $directoryPath !== '',
            'parentPath' => $parentPath,
            'parentPageLink' => $parentPageLink,
            'mimeType' => (string) ($ctx['mimeType'] ?? ''),
            'name' => (string) ($ctx['name'] ?? ''),
            'title' => (string) ($ctx['title'] ?? ($ctx['name'] ?? '')),
            'description' => (string) ($ctx['description'] ?? ''),
            'descriptionHtml' => (string) ($ctx['descriptionHtml'] ?? ''),
            'linkUrl' => (string) ($ctx['linkUrl'] ?? ''),
            'slug' => (string) ($ctx['slug'] ?? ''),
            'viewerHref' => $viewerHref,
            'viewUrl' => (string) ($ctx['viewUrl'] ?? $viewerHref),
            'workUrl' => (string) ($ctx['workUrl'] ?? $viewerHref),
            'pageLink' => (string) ($ctx['pageLink'] ?? ($ctx['workUrl'] ?? $viewerHref)),
            'pageUrl' => (string) ($ctx['pageUrl'] ?? ($ctx['viewUrl'] ?? $viewerHref)),
            'rawHref' => $rawHref,
            'assetUrl' => (string) ($ctx['assetUrl'] ?? $rawHref),
            'assetLink' => (string) ($ctx['assetLink'] ?? ($ctx['assetUrl'] ?? $rawHref)),
            'srcUrl' => (string) ($ctx['srcUrl'] ?? ($ctx['assetUrl'] ?? $rawHref)),
            'sourceUrl' => (string) ($ctx['sourceUrl'] ?? ($ctx['srcUrl'] ?? ($ctx['assetUrl'] ?? $rawHref))),
            'layout' => $layout,
            'hideDefaultProfile' => !self::hasDefaultProfile($layout),
            'work' => $work,
            'isFolder' => $kind === 'folder',
            'isImage' => $kind === 'image',
            'isVideo' => $kind === 'video',
            'isAudio' => $kind === 'audio',
            'isPdf' => $kind === 'pdf',
            'isText' => in_array($kind, ['text', 'htaccess'], true),
            'isLink' => $kind === 'link',
            'isOther' => $kind === 'other',
        ];

        $categories = self::normalizeCategories($work['categories'] ?? ($work['category'] ?? null), $kind);
        $context['categories'] = $categories;
        $context['category'] = $categories;
        $context['work']['categories'] = $categories;
        $context['work']['category'] = $categories;

        foreach ($ctx as $key => $value) {
            if ($key === 'work') {
                continue;
            }
            $context[$key] = $value;
        }

        foreach ($work as $key => $value) {
            if ($key === 'fields' && is_array($value)) {
                $context['fields'] = $value;
                $context['work']['fields'] = $value;
                continue;
            }
            if ($key === 'categories' || $key === 'category') {
                continue;
            }
            if (is_bool($value)) {
                $context[$key] = $value;
                $context[$key . 'Attr'] = $value ? $key : '';
                $context['work'][$key . 'Attr'] = $value ? $key : '';
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $context[$key] = $value;
                $context['work'][$key] = $value;
            }
        }

        // Only the renderer may populate the unescaped Markdown slot.
        $context['markdownHtml'] = '';
        $context['markdownSource'] = '';
        if (($work['template'] ?? $kind) === 'markdown') {
            $context['markdownLimited'] = !empty($ctx['textPreviewTruncated']);
            if (!$context['markdownLimited']) {
                try {
                    $context['markdownHtml'] = PoffMarkdown::render(
                        (string) ($ctx['textContent'] ?? ''), (string) ($ctx['path'] ?? '')
                    );
                    // Preserve quotes, leading newlines and URLs through the navigation HTML rewriter.
                    $context['markdownSource'] = base64_encode((string) ($ctx['textContent'] ?? ''));
                    $context['markdownFile'] = basename($path);
                } catch (LengthException) {
                    $context['markdownLimited'] = true;
                }
            }
        }

        $context = self::hydrateRenderCollections($context);
        if ($kind === 'folder') {
            // The default folder shows parent links separately. Keep the full
            // tree and items available to inherited and custom layouts.
            $items = is_array($context['items'] ?? null) ? $context['items'] : [];
            $parents = array_filter($items, static fn($item) => !empty($item['isParentLink']));
            $context['host'] = $ctx['host'] ?? [];
            $context['parentLinks'] = array_values($parents);
            $context['folderEntries'] = $parents ? array_values(array_diff_key($items, $parents)) : $items;
            $context['folderEntryCount'] = count($context['folderEntries']);
            $context['singleFolderEntry'] = $context['folderEntryCount'] === 1;
        }
        return $context;
    }

    private static function defaultViewerHref(string $kind, string $path): string
    {
        if ($kind === 'folder') {
            return '?view=1&path=' . rawurlencode($path);
        }

        if ($path === '') {
            return '';
        }

        return '?view=1&file=' . rawurlencode($path);
    }

    private static function defaultAssetHref(string $kind, string $path): string
    {
        if ($kind === 'folder') {
            return '?path=' . rawurlencode($path);
        }

        if ($path === '') {
            return '';
        }

        $parts = explode('/', $path);
        $encoded = array_map(static fn(string $part): string => rawurlencode($part), $parts);

        return implode('/', $encoded);
    }

    private static function hydrateRenderCollections(array $context): array
    {
        if (isset($context['tree']) && is_array($context['tree'])) {
            $context['tree'] = self::hydrateRenderItems($context['tree']);
            if (!isset($context['items'])) {
                $context['items'] = $context['tree'];
            }
        }

        foreach ([
            'items',
            'allItems',
            'allFiles',
            'allFolders',
            'allImages',
            'allVideos',
            'allAudio',
            'allPdfs',
            'allTexts',
            'allLinks',
            'allOther',
        ] as $key) {
            if (!isset($context[$key]) || !is_array($context[$key])) {
                continue;
            }
            if ($key === 'items' && isset($context['tree']) && $context['items'] === $context['tree']) {
                continue;
            }
            $context[$key] = self::hydrateRenderItems($context[$key]);
        }

        if (isset($context['workTree']) && is_array($context['workTree'])) {
            $context['workTree'] = self::hydrateRenderItem($context['workTree']);
        }

        return $context;
    }

    private static function hydrateRenderItems(array $items): array
    {
        $hydrated = [];
        foreach ($items as $index => $item) {
            $hydrated[$index] = is_array($item) ? self::hydrateRenderItem($item) : $item;
        }

        return $hydrated;
    }

    private static function hydrateRenderItem(array $item): array
    {
        $path = (string) ($item['path'] ?? $item['relativePath'] ?? '');
        $isFolder = array_key_exists('isFolder', $item)
            ? (bool) $item['isFolder']
            : (($item['type'] ?? $item['kind'] ?? '') === 'folder');
        $kind = $isFolder ? 'folder' : 'file';
        $viewerHref = (string) ($item['viewerHref'] ?? self::defaultViewerHref($kind, $path));
        $rawHref = (string) ($item['rawHref'] ?? self::defaultAssetHref($kind, $path));

        $item['viewerHref'] = $viewerHref;
        $item['viewUrl'] = (string) ($item['viewUrl'] ?? $viewerHref);
        $item['workUrl'] = (string) ($item['workUrl'] ?? $viewerHref);
        $item['pageLink'] = (string) ($item['pageLink'] ?? ($item['workUrl'] ?? $viewerHref));
        $item['pageUrl'] = (string) ($item['pageUrl'] ?? ($item['viewUrl'] ?? $viewerHref));
        $item['rawHref'] = $rawHref;
        $item['assetUrl'] = (string) ($item['assetUrl'] ?? $rawHref);
        $item['assetLink'] = (string) ($item['assetLink'] ?? ($item['assetUrl'] ?? $rawHref));
        $item['srcUrl'] = (string) ($item['srcUrl'] ?? ($item['assetUrl'] ?? $rawHref));
        $item['sourceUrl'] = (string) ($item['sourceUrl'] ?? ($item['srcUrl'] ?? ($item['assetUrl'] ?? $rawHref)));

        if (isset($item['children']) && is_array($item['children'])) {
            $item['children'] = self::hydrateRenderItems($item['children']);
        }

        return $item;
    }
}
