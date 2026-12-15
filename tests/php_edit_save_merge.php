<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/auth.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/context.php';
require_once __DIR__ . '/../src/includes/viewer/edit/delete.php';
require_once __DIR__ . '/../src/includes/viewer/edit/core/config.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/save/layout-tree.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/save/finalize.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/save-action.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/dispatch.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/delete-action.php';
require_once __DIR__ . '/../src/includes/viewer/edit/upload.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/upload-action.php';
require_once __DIR__ . '/../src/includes/Converter.php';

$root = (string) ($argv[1] ?? '');
$mode = (string) ($argv[2] ?? '');
if ($root === '' || !is_dir($root)) {
    fwrite(STDERR, "Usage: php_edit_save_merge.php <root> <mode>\n");
    exit(1);
}

if ($mode === 'prepare') {
    file_put_contents($root . '/note.txt', 'note');
    PoffConfig::ensureFileConfig($root, 'note.txt');
    exit(0);
}

if ($mode === 'delete-with-refresh-failure') {
    file_put_contents($root . '/note.txt', 'note');
    $config = PoffConfig::ensureFileConfig($root, 'note.txt');
    $GLOBALS['__poff_config_json_writer'] = static fn(string $path, string $contents): int => max(0, strlen($contents) - 1);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_ACCEPT'] = 'application/json';
    cmsHandleEditDeleteAction([
        'rootDir' => $root,
        'path' => 'note.txt',
        'targetType' => 'file',
        'subjectType' => 'file',
        'targetDir' => $root,
        'targetFile' => 'note.txt',
        'config' => $config,
        'data' => ['workId' => (string) ($config['id'] ?? '')],
    ]);
    exit(1);
}

if ($mode === 'upload-hidden-folder-refresh-failure') {
    $folder = $root . '/work-folder';
    mkdir($folder);
    file_put_contents(PoffConfig::configPath($root), json_encode([
        'id' => 'poff_parent_folder',
        'tree' => [['name' => 'work-folder', 'path' => 'work-folder', 'type' => 'folder', 'visible' => true]],
    ]));
    $config = PoffConfig::ensure($folder);
    $parentDirectory = realpath($root);
    $GLOBALS['__poff_config_json_writer'] = static function (string $path, string $contents) use ($parentDirectory): int|false {
        if (dirname($path) === $parentDirectory) {
            return max(0, strlen($contents) - 1);
        }
        return file_put_contents($path, $contents, LOCK_EX);
    };
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_ACCEPT'] = 'application/json';
    cmsHandleEditUploadAction([
        'rootDir' => $root,
        'path' => 'work-folder',
        'targetType' => 'folder',
        'subjectType' => 'folder',
        'subjectRelativePath' => 'work-folder',
        'targetDir' => $folder,
        'targetFile' => null,
        'isLayoutTarget' => false,
        'config' => $config,
        'data' => [
            'source' => 'blank',
            'fileName' => 'upload-result.txt',
            'workId' => (string) ($config['id'] ?? ''),
            'hideTargetFolder' => true,
        ],
        'editorAuthenticated' => true,
        'publicExternalLinkSubmission' => false,
        'externalSubmissionSettings' => [],
    ]);
    exit(1);
}

if ($mode === 'initialize-replacement') {
    PoffConfig::ensureFileConfig($root, 'note.txt');
    exit(0);
}

if ($mode === 'prepare-folder') {
    PoffConfig::ensure($root);
    PoffConfig::updateFolderConfig($root, static function (array $config): array {
        $config['tree'] = [[
            'name' => 'Existing item',
            'path' => 'existing-item',
            'type' => 'file',
            'pageLink' => 'https://origin.example/item',
            'visible' => true,
        ]];
        return ['config' => $config, 'error' => null];
    });
    exit(0);
}

if ($mode === 'prepare-move-race') {
    mkdir($root . '/destination');
    file_put_contents($root . '/note.txt', 'note');
    PoffConfig::ensure($root . '/destination');
    PoffConfig::updateFileConfig($root, 'note.txt', static function (array $config): array {
        $config['title'] = 'Before move';
        return ['config' => $config, 'error' => null];
    });
    exit(0);
}

if ($mode === 'prepare-legacy-folder-move-race') {
    mkdir($root . '/folder');
    mkdir($root . '/destination');
    PoffConfig::ensure($root . '/destination');
    PoffConfig::updateFolderConfig($root . '/folder', static function (array $config): array {
        $config['title'] = 'Before move';
        return ['config' => $config, 'error' => null];
    });
    exit(0);
}

if ($mode === 'legacy-folder-save-after-move') {
    putenv('POFF_TEST_AUTH_BYPASS=1');
    chdir($root);
    $_GET = ['edit' => 'save', 'path' => 'folder'];
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_HOST'] = 'node.example';
    $_SERVER['SERVER_PORT'] = '80';
    $context = cmsBuildEditActionContext();
    $context['data'] = ['title' => 'Stale legacy save'];
    file_put_contents($root . '/.editor-save-ready', 'ready');
    $deadline = microtime(true) + 10;
    while (!is_file($root . '/.editor-save-start') && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($root . '/.editor-save-start')) {
        fwrite(STDERR, "Legacy folder move-race test barrier timed out.\n");
        exit(1);
    }
    $saved = PoffConfig::withNodeMutationLock($root, static function () use ($root, $context): bool {
        if (!cmsEditSaveTargetMatchesSnapshot($context)) {
            return false;
        }
        $result = PoffConfig::updateFolderConfig($root . '/folder', static function (array $config): array {
            $config['title'] = 'Stale legacy save';
            return ['config' => $config, 'error' => null];
        });
        return ($result['error'] ?? null) === null;
    });
    echo json_encode(['saved' => $saved]);
    exit(0);
}

if ($mode === 'prepare-upload-race') {
    mkdir($root . '/folder');
    mkdir($root . '/destination');
    PoffConfig::ensure($root . '/folder');
    exit(0);
}

if ($mode === 'prepare-folder-identity') {
    PoffConfig::ensure($root . '/folder');
    exit(0);
}

if ($mode === 'prepare-converter-race') {
    mkdir($root . '/folder');
    mkdir($root . '/destination');
    file_put_contents($root . '/folder/source.txt', 'original source');
    PoffConfig::ensure($root . '/folder');
    PoffConfig::ensureFileConfig($root . '/folder', 'source.txt');
    exit(0);
}

if ($mode === 'save-generated-concurrently') {
    $outputName = (string) ($argv[3] ?? '');
    if (!preg_match('/^generated-[a-z0-9-]+\.txt$/iD', $outputName)) {
        fwrite(STDERR, "Invalid generated output name.\n");
        exit(2);
    }
    $readyPath = $root . DIRECTORY_SEPARATOR . '.generated-save-' . $outputName . '.ready';
    file_put_contents($readyPath, 'ready');
    $deadline = microtime(true) + 10;
    while (count(glob($root . DIRECTORY_SEPARATOR . '.generated-save-*.ready') ?: []) < 2
        && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (count(glob($root . DIRECTORY_SEPARATOR . '.generated-save-*.ready') ?: []) < 2) {
        fwrite(STDERR, "Concurrent Generated Work save barrier timed out.\n");
        exit(1);
    }
    $GLOBALS['__poff_config_json_writer'] = static function (string $path, string $contents): int|false {
        usleep(25000);
        return file_put_contents($path, $contents, LOCK_EX);
    };
    $sourcePath = 'folder/source.txt';
    $sourceConfig = PoffConfig::readFileConfig($root . '/folder', 'source.txt');
    $body = 'generated by ' . $outputName;
    $conversion = [
        'ok' => true,
        'source' => [
            'path' => $sourcePath,
            'mimeType' => 'text/plain',
            'workId' => (string) ($sourceConfig['id'] ?? ''),
        ],
        'output' => [
            'name' => $outputName,
            'mimeType' => 'text/plain',
            'kind' => 'text',
            'size' => strlen($body),
            'bodyBase64' => base64_encode($body),
        ],
        'target' => ['mode' => 'new-hidden-work'],
    ];
    echo json_encode(Converter::saveGeneratedWork($conversion, $root, $sourcePath));
    exit(0);
}

if ($mode === 'prepare-converter-replacement') {
    PoffConfig::ensure($root . '/folder');
    PoffConfig::ensureFileConfig($root . '/folder', 'source.txt');
    exit(0);
}

if ($mode === 'save-generated-after-move') {
    $sourcePath = 'folder/source.txt';
    $sourceConfig = PoffConfig::readFileConfig($root . '/folder', 'source.txt');
    $conversion = [
        'ok' => true,
        'source' => [
            'path' => $sourcePath,
            'mimeType' => 'text/plain',
            'workId' => (string) ($sourceConfig['id'] ?? ''),
        ],
        'output' => [
            'name' => 'converted.txt',
            'mimeType' => 'text/plain',
            'kind' => 'text',
            'size' => strlen('generated output'),
            'bodyBase64' => base64_encode('generated output'),
        ],
        'target' => ['mode' => 'new-hidden-work'],
    ];
    file_put_contents($root . '/.editor-save-ready', 'ready');
    $deadline = microtime(true) + 10;
    while (!is_file($root . '/.editor-save-start') && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($root . '/.editor-save-start')) {
        fwrite(STDERR, "Move-race Converter save test barrier timed out.\n");
        exit(1);
    }
    echo json_encode(Converter::saveGeneratedWork($conversion, $root, $sourcePath));
    exit(0);
}

if ($mode === 'delayed-title-save') {
    $before = PoffConfig::readFileConfig($root, 'note.txt');
    file_put_contents($root . '/.editor-save-ready', 'ready');
    $deadline = microtime(true) + 10;
    while (!is_file($root . '/.editor-save-start') && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($root . '/.editor-save-start')) {
        fwrite(STDERR, "Editor save test barrier timed out.\n");
        exit(1);
    }
    $config = $before;
    $config['title'] = 'Editor title';
    $config['work'] = is_array($config['work'] ?? null) ? $config['work'] : [];
    $config['work']['editorField'] = 'editor value';
    cmsEditSaveFinalize($config, $root, 'file', 'note.txt', $before, ['title' => 'Editor title']);
    echo json_encode(['saved' => true]);
    exit(0);
}

if ($mode === 'update-description') {
    $result = PoffConfig::updateFileConfig($root, 'note.txt', static function (array $config): array {
        $config['description'] = 'Concurrent description';
        $config['work'] = is_array($config['work'] ?? null) ? $config['work'] : [];
        $config['work']['concurrentField'] = 'concurrent value';
        return ['config' => $config, 'error' => null];
    });
    echo json_encode(['saved' => ($result['error'] ?? null) === null]);
    exit(0);
}

if ($mode === 'delayed-folder-visibility-save') {
    $before = PoffConfig::read($root);
    file_put_contents($root . '/.editor-save-ready', 'ready');
    $deadline = microtime(true) + 10;
    while (!is_file($root . '/.editor-save-start') && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($root . '/.editor-save-start')) {
        fwrite(STDERR, "Folder editor save test barrier timed out.\n");
        exit(1);
    }
    $config = $before;
    cmsEditSaveApplyLayoutTreeVisibility($config, ['treeVisible' => []], 'folder');
    cmsEditSaveFinalize($config, $root, 'folder', null, $before, ['treeVisible' => []]);
    echo json_encode(['saved' => true]);
    exit(0);
}

if ($mode === 'save-after-move') {
    $before = PoffConfig::readFileConfig($root, 'note.txt');
    $context = [
        'rootDir' => $root,
        'subjectRelativePath' => 'note.txt',
        'subjectType' => 'file',
        'targetDir' => $root,
        'targetFile' => 'note.txt',
        'config' => $before,
        'data' => ['workId' => (string) ($before['id'] ?? '')],
    ];
    file_put_contents($root . '/.editor-save-ready', 'ready');
    $deadline = microtime(true) + 10;
    while (!is_file($root . '/.editor-save-start') && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($root . '/.editor-save-start')) {
        fwrite(STDERR, "Move-race editor save test barrier timed out.\n");
        exit(1);
    }
    $saved = PoffConfig::withNodeMutationLock($root, static function () use ($root, $context): bool {
        if (!cmsEditSaveTargetMatchesSnapshot($context)) {
            return false;
        }
        $before = $context['config'];
        $config = $before;
        $config['title'] = 'Stale editor title';
        cmsEditSaveFinalize($config, $root, 'file', 'note.txt', $before, ['title' => 'Stale editor title']);
        return true;
    });
    echo json_encode(['saved' => $saved]);
    exit(0);
}

if ($mode === 'delete-after-move') {
    $before = PoffConfig::readFileConfig($root, 'note.txt');
    $context = [
        'rootDir' => $root,
        'path' => 'note.txt',
        'targetType' => 'file',
        'subjectType' => 'file',
        'targetDir' => $root,
        'targetFile' => 'note.txt',
        'config' => $before,
        'data' => ['workId' => (string) ($before['id'] ?? '')],
    ];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    register_shutdown_function(static function () use ($root): void {
        file_put_contents($root . '/.delete-status', (string) http_response_code());
    });
    file_put_contents($root . '/.editor-save-ready', 'ready');
    $deadline = microtime(true) + 10;
    while (!is_file($root . '/.editor-save-start') && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($root . '/.editor-save-start')) {
        fwrite(STDERR, "Move-race delete test barrier timed out.\n");
        exit(1);
    }
    cmsHandleEditDeleteAction($context);
    exit(1);
}

if ($mode === 'upload-after-move') {
    $folder = $root . '/folder';
    $before = PoffConfig::ensure($folder);
    $context = [
        'rootDir' => $root,
        'path' => 'folder',
        'targetType' => 'folder',
        'subjectType' => 'folder',
        'subjectRelativePath' => 'folder',
        'targetDir' => $folder,
        'targetFile' => null,
        'isLayoutTarget' => false,
        'config' => $before,
        'data' => [
            'source' => 'blank',
            'fileName' => 'stale-upload.txt',
            'workId' => (string) ($before['id'] ?? ''),
        ],
        'editorAuthenticated' => true,
        'publicExternalLinkSubmission' => false,
        'externalSubmissionSettings' => [],
    ];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['HTTP_ACCEPT'] = 'application/json';
    register_shutdown_function(static function () use ($root): void {
        file_put_contents($root . '/.upload-status', (string) http_response_code());
    });
    file_put_contents($root . '/.editor-save-ready', 'ready');
    $deadline = microtime(true) + 10;
    while (!is_file($root . '/.editor-save-start') && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($root . '/.editor-save-start')) {
        fwrite(STDERR, "Move-race upload test barrier timed out.\n");
        exit(1);
    }
    cmsHandleEditUploadAction($context);
    exit(1);
}

if ($mode === 'append-folder-entry') {
    $result = PoffConfig::updateFolderConfig($root, static function (array $config): array {
        $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
        $tree[] = [
            'name' => 'New concurrent item',
            'path' => 'new-concurrent-item',
            'type' => 'file',
            'pageLink' => 'https://origin.example/new',
            'visible' => true,
        ];
        $config['tree'] = $tree;
        return ['config' => $config, 'error' => null];
    });
    echo json_encode(['saved' => ($result['error'] ?? null) === null]);
    exit(0);
}

if ($mode === 'inspect') {
    echo json_encode(PoffConfig::readFileConfig($root, 'note.txt'));
    exit(0);
}

if ($mode === 'inspect-folder') {
    echo json_encode(PoffConfig::read($root)['tree'] ?? []);
    exit(0);
}

fwrite(STDERR, "Unknown editor save test mode.\n");
exit(1);
