<?php

function cmsHandleEditConfigAction(array $ctx): void
{
    $config = cmsAnnotateConfigWorktypeCatalog(
        $ctx['config'],
        $ctx['subjectType'],
        $ctx['targetDir'],
        $ctx['targetFile'],
        $ctx['folderViewData'],
        $ctx['rootDir']
    );

    $folderId = $ctx['importFolderId'] ?? null;
    $root = rtrim($ctx['rootDir'], DIRECTORY_SEPARATOR);
    $dir = $ctx['targetDir'];
    $destination = null;
    if (is_string($folderId) && ($dir === $root || str_starts_with($dir, $root . DIRECTORY_SEPARATOR))) {
        $destination = [
            'selectionPath' => str_replace(DIRECTORY_SEPARATOR, '/', trim($ctx['path'], '/')),
            'path' => str_replace(DIRECTORY_SEPARATOR, '/', ltrim(substr($dir, strlen($root)), DIRECTORY_SEPARATOR)),
            'workId' => trim($folderId),
        ];
    }

    cmsJsonResponse([
        'allowed' => true,
        'target' => $ctx['isLayoutTarget'] ? 'layout' : $ctx['subjectType'],
        'subjectTarget' => $ctx['subjectType'],
        'config' => $config,
        'importDestination' => $destination,
        'uploadLimits' => cmsUploadLimits(),
        'auth' => cmsBuildEditorAuthView($ctx['rootDir'], (bool) ($ctx['editModeAllowed'] ?? true)),
    ]);
}
