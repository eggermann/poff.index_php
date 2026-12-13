<?php

function cmsEditSavePruneLayoutState(array $layout, string $layoutPreset): array
{
    foreach ([
        'storage',
        'directory',
        'inheritedDirectory',
        'baseHref',
        'sectionDirectory',
        'sectionBaseHref',
        'cssHref',
        'jsHref',
        'assets',
        'files',
        'assetCount',
    ] as $runtimeKey) {
        unset($layout[$runtimeKey]);
    }

    if ($layoutPreset !== 'shared') {
        unset($layout['source'], $layout['sharedName']);
    }

    return $layout;
}

function cmsEditSaveLayoutPayload(array $data): ?array
{
    $layout = is_array($data['layout'] ?? null) ? $data['layout'] : null;
    foreach ([
        'layout_mode' => 'mode',
        'layout_preset' => 'preset',
        'layoutPreset' => 'preset',
        'layout_model' => 'model',
        'layout_template' => 'template',
        'layoutTemplate' => 'template',
        'section_template' => 'sectionTemplate',
        'sectionTemplate' => 'sectionTemplate',
        'layout_css' => 'css',
        'layout_js' => 'js',
        'original_layout_target' => 'originalTarget',
        'originalLayoutTarget' => 'originalTarget',
        'original_layout_template' => 'originalTemplate',
        'originalLayoutTemplate' => 'originalTemplate',
        'original_layout_css' => 'originalCss',
        'originalLayoutCss' => 'originalCss',
        'original_layout_js' => 'originalJs',
        'originalLayoutJs' => 'originalJs',
    ] as $key => $field) {
        if (array_key_exists($key, $data)) {
            $layout[$field] = $data[$key];
        }
    }

    if ($layout === null) {
        return null;
    }
    foreach (['css' => 'style', 'js' => 'script', 'originalCss' => 'originalStyle', 'originalJs' => 'originalScript'] as $field => $alias) {
        if (array_key_exists($field, $layout) || array_key_exists($alias, $layout)) {
            $layout[$field] = (string) ($layout[$field] ?? $layout[$alias] ?? '');
        }
    }
    $layout['mode'] = trim((string) ($layout['mode'] ?? $layout['name'] ?? ''));
    $layout['preset'] = trim((string) ($layout['preset'] ?? ''));
    $layout['originalTarget'] = trim((string) ($layout['originalTarget'] ?? ''));

    return $layout;
}

function cmsEditSaveIsSectionOnly(array $layout): bool
{
    return array_key_exists('sectionTemplate', $layout)
        && !array_key_exists('template', $layout)
        && !array_key_exists('css', $layout)
        && !array_key_exists('js', $layout)
        && $layout['mode'] === ''
        && $layout['preset'] === ''
        && (!is_string($layout['model'] ?? null) || trim($layout['model']) === '')
        && $layout['originalTarget'] === ''
        && cmsEditSaveOriginalLayoutFiles($layout) === [];
}

function cmsEditSaveApplyLayoutFields(
    array &$config,
    array $data,
    string $subjectType,
    string $targetDir,
    ?string $targetFile,
    ?array $layoutPayload,
    ?array $originalLayout
): void {
    $hasLayoutUpdate = $layoutPayload !== null;
    $layoutPayload ??= [];
    $layoutMode = $layoutPayload['mode'] ?? '';
    $layoutPreset = $layoutPayload['preset'] ?? '';
    $layoutModel = $layoutPayload['model'] ?? null;
    $layoutTemplateProvided = array_key_exists('template', $layoutPayload);
    $layoutSectionTemplateProvided = array_key_exists('sectionTemplate', $layoutPayload);
    $layoutCssProvided = array_key_exists('css', $layoutPayload);
    $layoutJsProvided = array_key_exists('js', $layoutPayload);
    $layoutTemplate = (string) ($layoutPayload['template'] ?? '');
    $layoutSectionTemplate = (string) ($layoutPayload['sectionTemplate'] ?? '');
    $layoutCss = (string) ($layoutPayload['css'] ?? '');
    $layoutJs = (string) ($layoutPayload['js'] ?? '');
    $workLayout = trim((string) ($data['work_layout'] ?? ''));
    $layoutSection = $subjectType === 'folder' ? 'works' : 'work';
    $sectionOnlyLayoutUpdate = $hasLayoutUpdate && cmsEditSaveIsSectionOnly($layoutPayload);

    if ($hasLayoutUpdate) {
        $layoutValue = $config['work']['layout'] ?? null;
        $layout = is_array($layoutValue) ? $layoutValue : [];
        if (is_string($layoutValue) && $layoutValue !== '') {
            $layout['mode'] = $layoutValue;
        }
        if ($layoutMode !== '') {
            $layout['mode'] = $layoutMode;
            $layout['name'] = $layoutMode;
            if ($layoutMode === 'none') {
                $layout['preset'] = 'none';
            }
        }
        if ($layoutPreset === 'inherit') {
            $layoutPreset = 'actual';
        }
        if (in_array($layoutPreset, ['actual', 'none', 'custom', 'shared'], true)) {
            $layout['preset'] = $layoutPreset;
        }
        if (array_key_exists('source', $layoutPayload)) {
            $layout['source'] = trim((string) $layoutPayload['source']);
        }
        if (array_key_exists('sharedName', $layoutPayload)) {
            $layout['sharedName'] = trim((string) $layoutPayload['sharedName']);
        }
        if ($layoutTemplateProvided) {
            $layout['template'] = $layoutTemplate;
        }
        if ($layoutSectionTemplateProvided) {
            $layout['sectionTemplate'] = $layoutSectionTemplate;
        }
        foreach (['workTemplate', 'worksTemplate'] as $siblingSectionKey) {
            if (array_key_exists($siblingSectionKey, $layoutPayload)) {
                $layout[$siblingSectionKey] = (string) $layoutPayload[$siblingSectionKey];
            }
        }
        if ($layoutCssProvided) {
            $layout['css'] = $layoutCss;
        }
        if ($layoutJsProvided) {
            $layout['js'] = $layoutJs;
        }
        if (is_string($layoutModel) && $layoutModel !== '') {
            $layout['model'] = $layoutModel;
        }
        foreach (['template', 'sectionTemplate', 'workTemplate', 'worksTemplate', 'css', 'js'] as $layoutFileKey) {
            $wasProvided = match ($layoutFileKey) {
                'template' => $layoutTemplateProvided,
                'sectionTemplate' => $layoutSectionTemplateProvided,
                'workTemplate' => array_key_exists('workTemplate', $layoutPayload),
                'worksTemplate' => array_key_exists('worksTemplate', $layoutPayload),
                'css' => $layoutCssProvided,
                'js' => $layoutJsProvided,
            };
            if (!$wasProvided && array_key_exists($layoutFileKey, $layout) && trim((string) $layout[$layoutFileKey]) === '') {
                unset($layout[$layoutFileKey]);
            }
        }
        $layout = cmsEditSavePruneLayoutState($layout, (string) ($layout['preset'] ?? ''));
        $config['work']['layout'] = Worktype::normalizeLayout($layout, $layoutSection);
    } elseif ($workLayout !== '') {
        $config['work']['layout'] = Worktype::normalizeLayout($workLayout, $layoutSection);
    }
    cmsEditSaveApplySectionOnlyLayoutTemplate(
        $config,
        $sectionOnlyLayoutUpdate,
        $targetDir,
        $targetFile,
        $layoutSectionTemplate,
        $layoutSection,
        $subjectType
    );

    if ($originalLayout !== null) {
        PoffConfig::persistOriginalLayoutAtDirectory($originalLayout['directory'], $originalLayout['files']);
    }
    cmsEditSaveApplyLayoutTreeVisibility($config, $data, $subjectType);
    $config['updatedAt'] = date('c');
    if ($subjectType === 'folder') {
        $config['treeHash'] = hash('sha256', json_encode($config['tree'] ?? []));
    }
}
