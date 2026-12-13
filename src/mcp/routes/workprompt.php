<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';

function handleWorkPrompt(array $opts): array
{
    $rootDir = $opts['rootDir'];
    $targetFile = $opts['file'] ?? '';
    $stylePrompt = $opts['style'] ?? '';
    $access = mcpEditorAccessState($rootDir, (string) $targetFile);
    if (!$access['allowed']) {
        return array_merge(['route' => 'workprompt', 'file' => $targetFile], $access);
    }

    if ($targetFile === '') {
        throw new McpRouteFailure('Missing file parameter (?file=relative/path)', ['route' => 'workprompt']);
    }
    $absPath = mcpResolveFileInsideRoot($rootDir, $targetFile);
    if ($absPath === null) {
        throw new McpRouteFailure('File not found or outside workspace', ['route' => 'workprompt', 'file' => $targetFile]);
    }
    $targetSnapshot = mcpFileMutationTargetSnapshot($rootDir, (string) $targetFile);
    if (!is_array($targetSnapshot)) {
        throw new McpRouteFailure('File target changed or could not be verified.', ['route' => 'workprompt', 'file' => $targetFile], 409);
    }

    $kind = class_exists('MediaType') ? MediaType::classifyExtension($absPath) : 'other';
    $mime = class_exists('MediaType') ? MediaType::detectMimeType($absPath, basename($absPath)) : null;
    $model = class_exists('Worktype') ? Worktype::definition($kind, $mime) : ['type' => $kind];

    $template = class_exists('Worktype') ? Worktype::layoutTemplate($kind, $model) : '';
    $partials = class_exists('Worktype') ? Worktype::templates() : [];

    $configPath = class_exists('PoffConfig')
        ? PoffConfig::fileConfigPath(dirname($absPath), basename($absPath))
        : null;
    $fileConfig = null;
    if ($configPath) {
        try {
            $writeState = PoffConfig::withNodeMutationLock($rootDir, static function () use (
                $rootDir,
                $targetFile,
                $targetSnapshot,
                $model,
                $template,
                $stylePrompt
            ): array {
                $currentAccess = mcpEditorAccessState($rootDir, (string) $targetFile);
                if (!$currentAccess['allowed']) {
                    return ['access' => $currentAccess];
                }
                if (!mcpFileMutationTargetMatchesSnapshot($rootDir, (string) $targetFile, $targetSnapshot)) {
                    return ['error' => 'File Work moved or changed before its layout could be saved.', 'status' => 409];
                }

                $currentPath = mcpResolveFileInsideRoot($rootDir, (string) $targetFile);
                if (!is_string($currentPath)) {
                    return ['error' => 'File not found or outside workspace.', 'status' => 409];
                }
                $targetDir = dirname($currentPath);
                $fileName = basename($currentPath);
                $workId = trim((string) ($targetSnapshot['workId'] ?? ''));
                if ($workId === '') {
                    $currentConfig = PoffConfig::ensureFileConfig($targetDir, $fileName);
                    $workId = trim((string) ($currentConfig['id'] ?? ''));
                }
                if ($workId === '') {
                    return ['error' => 'Could not establish a stable File Work identity before saving.', 'status' => 503];
                }
                $layoutDir = PoffConfig::fileLayoutDir($targetDir, $fileName);
                $layoutSnapshot = PoffConfig::snapshotManagedLayoutDirectories([$layoutDir]);
                if ($layoutSnapshot === false) {
                    return ['error' => 'Could not safely snapshot the current layout before saving.', 'status' => 500];
                }
                $transactionId = PoffLayoutMutationRecovery::begin(
                    $rootDir,
                    $layoutSnapshot,
                    PoffConfig::fileConfigPath($targetDir, $fileName),
                    $workId
                );
                if ($transactionId === '') {
                    return ['error' => 'Could not safely prepare layout recovery before saving.', 'status' => 500];
                }
                try {
                    $layout = PoffConfig::persistLayoutFiles(
                        $targetDir,
                        $fileName,
                        [
                            'name' => 'filesystem-layout',
                            'engine' => 'lightncandy',
                            'section' => 'work',
                            'model' => $model,
                            'template' => $template,
                            'stylePrompt' => $stylePrompt,
                        ],
                        'work'
                    );
                    $update = PoffConfig::updateFileConfig(
                        $targetDir,
                        $fileName,
                        static function (array $currentConfig) use ($model, $layout): array {
                            $existingWork = is_array($currentConfig['work'] ?? null) ? $currentConfig['work'] : [];
                            $mergedWork = array_merge($model, $existingWork);
                            $mergedWork['layout'] = $layout;
                            $currentConfig['work'] = $mergedWork;
                            $currentConfig['updatedAt'] = date('c');
                            return ['config' => $currentConfig];
                        },
                        $transactionId === null
                            ? null
                            : static fn(string $configPath, array $updatedConfig): bool => PoffLayoutMutationRecovery::markCommitting(
                                $rootDir,
                                $transactionId,
                                $configPath,
                                $updatedConfig
                            )
                    );
                } catch (Throwable $error) {
                    $restored = $transactionId === null
                        ? PoffConfig::restoreManagedLayoutDirectories($layoutSnapshot)
                        : PoffLayoutMutationRecovery::recover($rootDir);
                    return [
                        'error' => $restored
                            ? $error->getMessage()
                            : $error->getMessage() . ' Layout rollback was incomplete.',
                        'status' => 500,
                    ];
                }
                if (is_string($update['error'] ?? null)) {
                    $restored = $transactionId === null
                        ? PoffConfig::restoreManagedLayoutDirectories($layoutSnapshot)
                        : PoffLayoutMutationRecovery::recover($rootDir);
                    return [
                        'error' => $restored
                            ? (string) $update['error']
                            : (string) $update['error'] . ' Layout rollback was incomplete.',
                        'status' => 500,
                    ];
                }
                if (is_string($transactionId)
                    && !PoffLayoutMutationRecovery::complete($rootDir, $transactionId)
                    && !PoffLayoutMutationRecovery::recover($rootDir)) {
                    return [
                        'error' => 'Layout and Work were saved, but recovery journal cleanup failed. Retry after inspecting Node recovery status.',
                        'status' => 500,
                        'saved' => true,
                    ];
                }

                return ['config' => $update['config'] ?? null];
            });
        } catch (Throwable) {
            throw new McpRouteFailure('Could not lock or save the file Work layout.', ['route' => 'workprompt', 'file' => $targetFile], 500);
        }
        if (is_array($writeState['access'] ?? null) && !$writeState['access']['allowed']) {
            return array_merge(['route' => 'workprompt', 'file' => $targetFile], $writeState['access']);
        }
        if (is_string($writeState['error'] ?? null)) {
            throw new McpRouteFailure((string) $writeState['error'], ['route' => 'workprompt', 'file' => $targetFile], (int) ($writeState['status'] ?? 500));
        }
        $fileConfig = is_array($writeState['config'] ?? null) ? $writeState['config'] : null;
    }

    return [
        'route' => 'workprompt',
        'file' => $targetFile,
        'kind' => $kind,
        'stylePrompt' => $stylePrompt,
        'model' => $model,
        'template' => $template,
        'partials' => $partials,
        'config' => $fileConfig,
        'configPath' => $configPath,
        'instruction' => 'Use the filesystem-layout HBS template and partials as a base. The section includes works for folders and work for files. The bundled poff-layout remains available as a fallback. Save updates into the item layout filesystem as source templates in .layout and .works. Use semantic HTML and stable readable class names. Put styling in scoped style.css under a unique root class, without global selectors, inline style attributes, or Tailwind utility classes. script.js is for behavior only; guard DOM readiness, avoid network calls, and degrade gracefully.',
    ];
}
