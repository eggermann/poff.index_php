<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/edit-mode.php';
require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/edit-config/payload.php';
require_once __DIR__ . '/edit-config/apply.php';

function handleEditConfig(array $opts): array
{
    $rootDir = $opts['rootDir'];
    $path = $opts['path'] ?? '';
    $access = mcpEditorAccessState($rootDir, (string) $path);

    if (!class_exists('PoffConfig')) {
        return [
            'route' => 'edit-config',
            'allowed' => true,
            'error' => 'PoffConfig unavailable.',
        ];
    }

    $targetDir = mcpResolveDirectoryInsideRoot($rootDir, (string) $path);
    if ($targetDir === null) {
        return [
            'route' => 'edit-config',
            'allowed' => true,
            'error' => 'Invalid folder path.',
        ];
    }

    $allowed = cmsEditModeAllowedForDirectory($targetDir, $rootDir);
    if (!$allowed) {
        return [
            'route' => 'edit-config',
            'allowed' => false,
            'error' => 'Edit mode not enabled.',
            'auth' => cmsBuildEditorAuthView($rootDir, false),
        ];
    }
    if (!$access['allowed']) {
        return array_merge(['route' => 'edit-config'], $access);
    }

    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    if ($method === 'POST') {
        $data = mcpReadRequestData();
        $payload = mcpParseEditConfigPayload($data);
        $result = PoffConfig::updateFolderConfig(
            $targetDir,
            static fn(array $config): array => mcpApplyEditConfigPayload($config, $payload, $targetDir)
        );

        if ($result['error'] !== null) {
            return [
                'route' => 'edit-config',
                'allowed' => true,
                'error' => $result['error'],
            ];
        }

        $config = $result['config'];
        return [
            'route' => 'edit-config',
            'allowed' => true,
            'saved' => true,
            'config' => $config,
        ];
    }

    $config = PoffConfig::read($targetDir, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES);
    return [
        'route' => 'edit-config',
        'allowed' => true,
        'config' => $config,
        'auth' => cmsBuildEditorAuthView($rootDir, true),
    ];
}
