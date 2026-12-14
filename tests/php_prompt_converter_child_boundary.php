<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/Converter.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/mcp/helpers.php';
require_once __DIR__ . '/../src/mcp/routes/prompt-template.php';
require_once __DIR__ . '/../src/mcp/routes/converter-network.php';

putenv('POFF_TEST_AUTH_BYPASS=1');

$baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-child-boundary-' . bin2hex(random_bytes(6));
$rootDir = $baseDir . DIRECTORY_SEPARATOR . 'parent';
$childDir = $rootDir . DIRECTORY_SEPARATOR . 'child';
mkdir($childDir, 0700, true);
file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'parent.txt', 'parent');
file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'poff.config.json', json_encode([
    'folderName' => 'Parent',
    'privateParent' => 'parent-secret',
], JSON_THROW_ON_ERROR));
file_put_contents($childDir . DIRECTORY_SEPARATOR . 'poff.node.json', '{"privateMarker":"child-node"}');
file_put_contents($childDir . DIRECTORY_SEPARATOR . 'poff.config.json', json_encode([
    'folderName' => 'Child',
    'privateChild' => 'child-secret',
], JSON_THROW_ON_ERROR));
file_put_contents($childDir . DIRECTORY_SEPARATOR . 'private.txt', 'child');

$snapshot = static function (string $directory): array {
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $entry) {
        if ($entry->isFile()) {
            $relative = substr($entry->getPathname(), strlen($directory) + 1);
            $files[$relative] = file_get_contents($entry->getPathname());
        }
    }
    ksort($files);
    return $files;
};

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$runViewerPrompt = static function (string $root, string $path, string $capturePath): array {
    $process = proc_open(
        [
            PHP_BINARY,
            __DIR__ . '/php_viewer_prompt.php',
            $root,
            $path,
            json_encode([
                'prompt' => 'viewer prompt',
                'provider' => 'local',
                'model' => 'test-model',
                'endpoint' => 'https://provider.example/v1',
            ], JSON_THROW_ON_ERROR),
            json_encode([
                'ok' => true,
                'status' => 200,
                'statusLine' => 'HTTP/1.1 200 OK',
                'body' => '{"template":"<p>viewer generated</p>"}',
            ], JSON_THROW_ON_ERROR),
            $capturePath,
        ],
        [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        $root,
        ['POFF_TEST_AUTH_BYPASS' => '1'] + $_ENV
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start viewer prompt adapter.');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0) {
        throw new RuntimeException('Viewer prompt adapter failed: ' . $stderr);
    }
    $decoded = json_decode((string) $stdout, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Viewer prompt adapter returned invalid JSON.');
    }
    return $decoded;
};

$before = $snapshot($rootDir);
$promptCalls = 0;
$GLOBALS['__poff_mcp_prompt_http_post'] = static function () use (&$promptCalls): array {
    $promptCalls++;
    return [
        'ok' => true,
        'status' => 200,
        'statusLine' => 'HTTP/1.1 200 OK',
        'body' => '{"template":"<p>generated</p>"}',
    ];
};
$converterCalls = 0;
$GLOBALS['__poff_converter_catalog_post'] = static function () use (&$converterCalls): array {
    $converterCalls++;
    return [
        'ok' => true,
        'status' => 200,
        'body' => json_encode([
            'protocol' => 'poff-converter/1',
            'node' => ['id' => 'provider'],
            'converters' => [],
        ], JSON_THROW_ON_ERROR),
    ];
};
$_SERVER = [
    'REQUEST_METHOD' => 'POST',
    'HTTPS' => 'on',
    'HTTP_HOST' => 'node.example',
    'HTTP_ORIGIN' => 'https://node.example',
];

try {
    $viewerParentCapture = $baseDir . DIRECTORY_SEPARATOR . 'viewer-parent.json';
    $viewerChildCapture = $baseDir . DIRECTORY_SEPARATOR . 'viewer-child.json';
    $viewerChildRootCapture = $baseDir . DIRECTORY_SEPARATOR . 'viewer-child-root.json';
    $viewerParent = $runViewerPrompt($rootDir, '', $viewerParentCapture);
    $assert(($viewerParent['allowed'] ?? false) === true, 'Viewer parent-owned prompt control was denied.');
    $assert(is_file($viewerParentCapture), 'Viewer parent-owned prompt did not call its provider.');

    $viewerChild = $runViewerPrompt($rootDir, 'child', $viewerChildCapture);
    $assert(($viewerChild['error'] ?? '') === 'Invalid folder path.', 'Viewer prompt did not reject the marked child target.');
    $assert(!is_file($viewerChildCapture), 'Denied viewer prompt called its provider.');
    $assert(!str_contains(json_encode($viewerChild, JSON_THROW_ON_ERROR), 'privateMarker'), 'Viewer response disclosed a private marker.');

    $viewerChildRoot = $runViewerPrompt($childDir, '', $viewerChildRootCapture);
    $assert(($viewerChildRoot['allowed'] ?? false) === true, 'Viewer child Node did not work as its own root.');
    $assert(is_file($viewerChildRootCapture), 'Viewer child-root prompt did not call its provider.');

    $parentPrompt = handlePromptTemplate([
        'rootDir' => $rootDir,
        'path' => '',
        'input' => ['prompt' => 'parent control', 'model' => 'test-model', 'endpoint' => 'https://provider.example/v1'],
    ]);
    $assert(($parentPrompt['allowed'] ?? false) === true, 'Parent-owned prompt control was denied.');
    $assert($promptCalls === 1, 'Parent-owned prompt did not call its provider exactly once: ' . json_encode($parentPrompt, JSON_THROW_ON_ERROR));

    $childPrompt = handlePromptTemplate([
        'rootDir' => $rootDir,
        'path' => 'child',
        'input' => ['prompt' => 'child denial', 'model' => 'test-model', 'endpoint' => 'https://provider.example/v1'],
    ]);
    $assert(($childPrompt['allowed'] ?? true) === false, 'Standalone prompt-template crossed into a marked child: ' . json_encode($childPrompt, JSON_THROW_ON_ERROR));
    $assert($promptCalls === 1, 'Denied standalone prompt-template called its provider.');
    $assert(!str_contains(json_encode($childPrompt, JSON_THROW_ON_ERROR), 'privateMarker'), 'Prompt response disclosed a private marker.');

    $childRootPrompt = handlePromptTemplate([
        'rootDir' => $childDir,
        'path' => '',
        'input' => ['prompt' => 'child root', 'model' => 'test-model', 'endpoint' => 'https://provider.example/v1'],
    ]);
    $assert(($childRootPrompt['allowed'] ?? false) === true, 'Child Node did not work as its own root.');
    $assert($promptCalls === 2, 'Child-root prompt did not call its provider exactly once.');

    $parentRemote = handleRemoteConverters([
        'rootDir' => $rootDir,
        'input' => ['path' => 'parent.txt', 'nodeUrl' => 'https://provider.example/index.php'],
    ]);
    $assert(($parentRemote['ok'] ?? false) === true, 'Parent-owned remote converter control was denied.');
    $assert($converterCalls === 1, 'Parent-owned remote converter did not call its provider exactly once.');

    $childRemote = handleRemoteConverters([
        'rootDir' => $rootDir,
        'input' => ['path' => 'child/private.txt', 'nodeUrl' => 'https://provider.example/index.php'],
    ]);
    $assert(($childRemote['allowed'] ?? true) === false, 'Standalone remote-converters crossed into a marked child: ' . json_encode($childRemote, JSON_THROW_ON_ERROR));
    $assert($converterCalls === 1, 'Denied remote-converters called its provider.');
    $assert(!str_contains(json_encode($childRemote, JSON_THROW_ON_ERROR), 'privateMarker'), 'Remote converter response disclosed a private marker.');

    $childRootRemote = handleRemoteConverters([
        'rootDir' => $childDir,
        'input' => ['path' => 'private.txt', 'nodeUrl' => 'https://provider.example/index.php'],
    ]);
    $assert(($childRootRemote['ok'] ?? false) === true, 'Child-root remote-converters was denied.');
    $assert($converterCalls === 2, 'Child-root remote-converters did not call its provider exactly once.');
    $assert($snapshot($rootDir) === $before, 'Prompt/converter requests changed parent or child tree/config bytes.');

    echo json_encode([
        'viewerPromptBoundary' => 'covered by php_viewer_prompt.php',
        'standalonePromptBoundary' => true,
        'standaloneRemoteConverterBoundary' => true,
        'parentControls' => true,
        'childRootControls' => true,
        'providerCalls' => ['prompt' => $promptCalls, 'converter' => $converterCalls],
        'treeAndConfigUnchanged' => true,
    ], JSON_THROW_ON_ERROR);
} finally {
    unset($GLOBALS['__poff_mcp_prompt_http_post'], $GLOBALS['__poff_converter_catalog_post']);
    $removeTree = static function (string $path) use (&$removeTree): void {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $entry) {
            $removeTree($entry->getPathname());
        }
        rmdir($path);
    };
    $removeTree($baseDir);
}
