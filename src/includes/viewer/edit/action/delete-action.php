<?php

function cmsHandleEditDeleteAction(array $ctx): void
{
    $unmountOnly = !empty($ctx['data']['unmountOnly']);
    cmsEditRequirePost($unmountOnly ? 'Unmount' : 'Delete');

    $snapshotContext = $ctx;
    $snapshotContext['subjectRelativePath'] = (string) ($ctx['path'] ?? '');
    $isPhysicalTarget = in_array((string) ($ctx['targetType'] ?? ''), ['file', 'folder'], true);
    try {
        $operation = PoffConfig::withNodeMutationLock(
            (string) $ctx['rootDir'],
            static function () use ($ctx, $snapshotContext, $unmountOnly, $isPhysicalTarget): array {
                if (($unmountOnly && !cmsEditReferenceMatchesSnapshot($ctx))
                    || (!$unmountOnly && $isPhysicalTarget && !cmsEditSaveTargetMatchesSnapshot($snapshotContext))) {
                    return ['staleTarget' => true];
                }

                $deleteResult = cmsDeleteTarget($ctx['rootDir'], $ctx['path'], $unmountOnly, true);
                $updatedConfig = null;
                $refreshWarning = false;
                if (($deleteResult['errors'] ?? []) === []) {
                    $refreshDir = (string) ($deleteResult['refreshDir'] ?? $ctx['rootDir']);
                    try {
                        $updatedConfig = PoffConfig::ensure($refreshDir);
                    } catch (RuntimeException) {
                        // Physical Delete already committed; report refresh failure as partial success below.
                        $refreshWarning = true;
                    }
                }
                return [
                    'deleteResult' => $deleteResult,
                    'config' => $updatedConfig,
                    'refreshWarning' => $refreshWarning,
                ];
            }
        );
    } catch (RuntimeException) {
        cmsJsonResponse(['allowed' => true, 'error' => 'Could not complete the requested operation.'], 503);
    }

    if (!empty($operation['staleTarget'])) {
        cmsJsonResponse([
            'allowed' => true,
            'error' => 'This Work moved or changed while the delete dialog was open. Reload before deleting.',
        ], 409);
    }

    $deleteResult = is_array($operation['deleteResult'] ?? null) ? $operation['deleteResult'] : [];
    if (($deleteResult['errors'] ?? []) !== []) {
        cmsJsonResponse(['allowed' => true, 'error' => $deleteResult['errors'][0] ?? 'Delete failed.'], 400);
    }

    $updatedConfig = is_array($operation['config'] ?? null) ? $operation['config'] : [];
    $returnPath = trim((string) ($ctx['data']['return'] ?? $_GET['return'] ?? ''), "/\\");

    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    if (str_contains($accept, 'application/json') || str_contains($accept, 'text/json')) {
        $warnings = is_array($deleteResult['warnings'] ?? null) ? $deleteResult['warnings'] : [];
        if (!empty($operation['refreshWarning'])) {
            $warnings[] = 'Change completed, but Parentfolder metadata refresh failed.';
        }
        cmsJsonResponse([
            'allowed' => true,
            'deleted' => $deleteResult['deleted'],
            'warnings' => $warnings,
            'unmounted' => (bool) ($deleteResult['unmounted'] ?? false),
            'remoteNodeId' => $deleteResult['remoteNodeId'] ?? null,
            'remoteWorkId' => $deleteResult['remoteWorkId'] ?? null,
            'config' => $updatedConfig,
        ]);
    }

    header('Location: ' . ($returnPath !== '' ? '?path=' . urlencode($returnPath) . '&edit=true' : '?edit=true'), true, 303);
    exit;
}
