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
require_once __DIR__ . '/../src/mcp/routes/workprompt.php';
require_once __DIR__ . '/../src/mcp/routes/create.php';
require_once __DIR__ . '/../src/mcp/routes/edit-config.php';
require_once __DIR__ . '/../src/mcp/routes/prompt-template.php';
require_once __DIR__ . '/../src/mcp/routes/remote-content.php';
require_once __DIR__ . '/../src/mcp/routes/reconnect-node.php';
require_once __DIR__ . '/../src/mcp/routes/remote-presentation.php';
require_once __DIR__ . '/../src/mcp/routes/converters.php';
require_once __DIR__ . '/../src/mcp/routes/convert.php';
require_once __DIR__ . '/../src/mcp/routes/converter-network.php';
require_once __DIR__ . '/../src/mcp/routes/create-converter.php';
require_once __DIR__ . '/../src/mcp/routes/converter-prompt.php';

$baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-unauthorized-mcp-' . bin2hex(random_bytes(8));
$rootDir = $baseDir . DIRECTORY_SEPARATOR . 'node';
$sessionDir = $baseDir . DIRECTORY_SEPARATOR . 'sessions';
mkdir($rootDir, 0700, true);
mkdir($sessionDir, 0700, true);
file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'source.txt', 'unchanged-source');
session_save_path($sessionDir);
putenv('POFF_TEST_AUTH_BYPASS=0');
unset($_COOKIE['poff_editor_auth']);
$_SERVER = [
    'REQUEST_METHOD' => 'POST',
    'HTTPS' => 'on',
    'HTTP_HOST' => 'node.example',
    'HTTP_ORIGIN' => 'https://node.example',
];

try {
    $results = [
        'workprompt' => handleWorkPrompt(['rootDir' => $rootDir, 'file' => 'source.txt']),
        'create' => handleCreate(['rootDir' => $rootDir, 'dest' => 'created-by-guest']),
        'edit-config' => handleEditConfig(['rootDir' => $rootDir, 'path' => '']),
        'prompt-template' => handlePromptTemplate(['rootDir' => $rootDir, 'path' => '']),
        'import-remote' => handleImportRemote(['rootDir' => $rootDir, 'path' => '', 'url' => 'https://example.com/feed.json']),
        'reconnect-node' => handleReconnectNode($rootDir, [], 'POST', static fn(): ?string => null),
        'remote-work-presentation' => handleRemoteWorkPresentation(['rootDir' => $rootDir, 'input' => ['action' => 'inspect', 'path' => 'source.txt']]),
        'converters' => handleConverters(['rootDir' => $rootDir, 'input' => []]),
        'convert' => handleConvert(['rootDir' => $rootDir, 'payload' => ['source' => ['path' => 'source.txt']]]),
        'save-converted-work' => handleSaveConvertedWork(['rootDir' => $rootDir, 'payload' => ['sourcePath' => 'source.txt']]),
        'bulk-convert' => handleBulkConvert(['rootDir' => $rootDir, 'payload' => ['path' => '']]),
        'remote-converters' => handleRemoteConverters(['rootDir' => $rootDir, 'input' => ['nodeUrl' => 'https://example.com']]),
        'register-node' => handleRegisterPoffNode(['rootDir' => $rootDir, 'input' => []]),
        'create-converter' => handleCreateConverter(['rootDir' => $rootDir, 'path' => '', 'payload' => ['name' => 'guest-converter']]),
        'converter-prompt' => handleConverterPrompt(['rootDir' => $rootDir, 'path' => '']),
    ];

    $denied = [];
    foreach ($results as $name => $result) {
        $denied[$name] = is_array($result) && array_key_exists('allowed', $result) && $result['allowed'] === false;
    }

    echo json_encode([
        'denied' => $denied,
        'noFilesystemWrites' => file_get_contents($rootDir . DIRECTORY_SEPARATOR . 'source.txt') === 'unchanged-source'
            && !is_dir($rootDir . DIRECTORY_SEPARATOR . 'poff')
            && !is_file($rootDir . DIRECTORY_SEPARATOR . 'poff.config.json')
            && !is_file($rootDir . DIRECTORY_SEPARATOR . 'poff.node.json'),
    ], JSON_UNESCAPED_SLASHES);
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($baseDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isLink() || !$entry->isDir()) {
            @unlink($entry->getPathname());
        } else {
            @rmdir($entry->getPathname());
        }
    }
    @rmdir($baseDir);
}
