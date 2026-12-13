<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/../../includes/Converter.php';

function handleCreateConverter(array $opts): array
{
    $rootDir = (string) ($opts['rootDir'] ?? '');
    $payload = is_array($opts['payload'] ?? null) ? $opts['payload'] : [];
    $path = trim((string) ($payload['path'] ?? $opts['path'] ?? ''), "/\\");
    $name = trim((string) ($payload['name'] ?? ''));

    // Converter apps are created under the Node-level converters directory;
    // the optional path is source context, not the destination permission scope.
    $access = mcpEditorAccessState($rootDir);
    if (!$access['allowed']) {
        return array_merge(['route' => 'create-converter'], $access);
    }

    if ($name === '') {
        return [
            'route' => 'create-converter',
            'ok' => false,
            'error' => 'Missing converter name.',
        ];
    }

    try {
        $writeState = PoffConfig::withNodeMutationLock($rootDir, static function () use ($rootDir, $name): array {
            $lockedAccess = mcpEditorAccessState($rootDir);
            if (!$lockedAccess['allowed']) {
                return ['access' => $lockedAccess];
            }
            return ['result' => Converter::ensureVisibleConverterFolderLocked($rootDir, $name)];
        });
    } catch (RuntimeException) {
        return [
            'route' => 'create-converter',
            'ok' => false,
            'error' => 'Could not lock Node converter creation.',
        ];
    }
    if (isset($writeState['access'])) {
        return array_merge(['route' => 'create-converter'], $writeState['access']);
    }
    $result = is_array($writeState['result'] ?? null) ? $writeState['result'] : [];
    if (($result['ok'] ?? false) !== true) {
        return [
            'route' => 'create-converter',
            'ok' => false,
            'error' => (string) ($result['error'] ?? 'Failed to create converter.'),
        ];
    }

    return [
        'route' => 'create-converter',
        'ok' => true,
        'folder' => (string) ($result['folder'] ?? ''),
        'definition' => $result['definition'] ?? null,
        'targetType' => 'converter',
        'promptPath' => (string) ($result['folder'] ?? ''),
    ];
}
