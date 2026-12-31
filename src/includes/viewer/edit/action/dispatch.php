<?php
/**
 * Edit action dispatcher.
 */

function cmsEditRequestMethod(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

function cmsEditRequirePost(string $actionLabel): void
{
    if (cmsEditRequestMethod() !== 'POST') {
        cmsJsonResponse(['allowed' => true, 'error' => $actionLabel . ' requires POST.'], 405);
    }
}

function cmsHandleEditAction(?string $rootDir = null): void
{
    $action = $_GET['edit'] ?? '';
    if (!in_array($action, ['host', 'markdown-preview', 'auth', 'config', 'save', 'prompt', 'upload', 'delete', 'move', 'reset', 'models'], true)) {
        return;
    }

    $rootDir = cmsEditActionRoot($rootDir);
    if ($action === 'host') {
        cmsHandleHostAction($rootDir);
        return;
    }
    if ($action === 'markdown-preview') {
        cmsHandleMarkdownPreviewAction($rootDir);
        return;
    }

    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if ($action === 'upload'
        && cmsEditRequestMethod() === 'POST'
        && str_starts_with($contentType, 'multipart/form-data')) {
        $postLimit = cmsIniBytes((string) ini_get('post_max_size'));
        $contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? '', FILTER_VALIDATE_INT);
        if ($postLimit > 0 && is_int($contentLength) && $contentLength > $postLimit) {
            cmsJsonResponse([
                'allowed' => true,
                'error' => 'Request body exceeds the server post_max_size limit.',
            ], 413);
        }
    }

    $ctx = cmsBuildEditActionContext($rootDir);
    switch ((string) ($ctx['action'] ?? '')) {
        case 'auth':
            cmsHandleEditAuthAction($ctx);
            return;
        case 'config':
            cmsHandleEditConfigAction($ctx);
            return;
        case 'upload':
            cmsHandleEditUploadAction($ctx);
            return;
        case 'delete':
            cmsHandleEditDeleteAction($ctx);
            return;
        case 'move':
            cmsHandleEditMoveAction($ctx);
            return;
        case 'reset':
            cmsHandleEditResetAction($ctx);
            return;
        case 'save':
            cmsHandleEditSaveAction($ctx);
            return;
        case 'models':
            cmsHandleEditModelsAction($ctx);
            return;
        case 'prompt':
            cmsHandleEditPromptAction($ctx);
            return;
    }
}

// Read-only. Bypass edit context preparation, which can persist Work identities.
function cmsHandleMarkdownPreviewAction(string $root, ?string $raw = null): void
{
    cmsEditRequirePost('Markdown preview');
    if (!cmsRequestOriginIsAllowed()) {
        cmsJsonResponse(['allowed' => false, 'error' => 'Cross-origin request denied.'], 403);
    }
    cmsRequireEditorAccess($root);
    $max = 2 * PoffMarkdown::MAX_BYTES + 4096;
    $raw ??= (string) file_get_contents('php://input', false, null, 0, $max + 1);
    $data = cmsDecodeEditJsonBody($raw, $max);
    if (!empty($data['__poffRequestTooLarge']) || !empty($data['__poffRequestTooComplex'])) {
        cmsJsonResponse(['error' => 'Preview request too large.'], 413);
    }
    $path = $data['path'] ?? null;
    $content = $data['content'] ?? null;
    if (!is_string($content) || !is_string($path) || str_contains($path, "\0") || !PoffMarkdown::matches($path)) {
        cmsJsonResponse(['error' => 'Expected a Markdown file and text.'], 400);
    }
    $target = cmsResolvePhysicalTarget($root, $path);
    if (($target['type'] ?? '') !== 'file' || !PoffMarkdown::matches($target['file'])
        || !cmsEditModeAllowedForDirectory($target['dir'], $root)) {
        cmsJsonResponse(['allowed' => false, 'error' => 'Preview unavailable.'], 403);
    }
    try {
        $html = PoffMarkdown::render($content, $path);
    } catch (LengthException $e) {
        cmsJsonResponse(['error' => $e->getMessage()], 413);
    }
    header('Cache-Control: no-store');
    cmsJsonResponse(['html' => $html]);
}
