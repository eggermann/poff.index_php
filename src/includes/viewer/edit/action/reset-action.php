<?php

function cmsHandleEditResetAction(array $ctx): void
{
    cmsEditRequirePost('Reset');

    $snapshotContext = $ctx;
    $snapshotContext['subjectRelativePath'] = (string) ($ctx['subjectRelativePath'] ?? $ctx['path'] ?? '');
    try {
        $operation = PoffConfig::withNodeMutationLock(
            (string) $ctx['rootDir'],
            static function () use ($ctx, $snapshotContext): array {
                if (!cmsEditSaveTargetMatchesSnapshot($snapshotContext)) {
                    return ['staleTarget' => true];
                }
                return ['resetResult' => cmsResetFolderTarget($ctx['rootDir'], $ctx['path'])];
            }
        );
    } catch (RuntimeException) {
        cmsJsonResponse(['allowed' => true, 'error' => 'Could not acquire the Node mutation lock.'], 503);
    }

    if (!empty($operation['staleTarget'])) {
        cmsJsonResponse([
            'allowed' => true,
            'error' => 'This Work moved or changed while the editor was open. Reload before resetting it.',
        ], 409);
    }

    $resetResult = is_array($operation['resetResult'] ?? null) ? $operation['resetResult'] : [];
    if (($resetResult['errors'] ?? []) !== []) {
        cmsJsonResponse(['allowed' => true, 'error' => $resetResult['errors'][0] ?? 'Reset failed.'], 400);
    }

    cmsJsonResponse([
        'allowed' => true,
        'reset' => $resetResult['reset'],
        'warnings' => is_array($resetResult['warnings'] ?? null) ? $resetResult['warnings'] : [],
        'config' => $resetResult['config'],
    ]);
}
