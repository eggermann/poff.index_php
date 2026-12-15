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

function cmsHandleEditAction(): void
{
    $action = $_GET['edit'] ?? '';
    if (!in_array($action, ['auth', 'config', 'save', 'prompt', 'upload', 'delete', 'move', 'reset', 'models'], true)) {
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

    $ctx = cmsBuildEditActionContext();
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
