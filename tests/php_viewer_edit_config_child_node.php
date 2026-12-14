<?php
declare(strict_types=1);

// Disposable-root probe: edit=config must not read or mutate paths owned by a nested child Node.

$helper = __DIR__ . '/php_viewer_edit_config.php';
$root = sys_get_temp_dir() . '/poff-config-child-node-' . bin2hex(random_bytes(4));
$failures = [];

function childNodeProbeRemove(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    foreach (is_dir($path) ? scandir($path) : [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            childNodeProbeRemove($path . '/' . $entry);
        }
    }
    is_dir($path) && rmdir($path);
}

function childNodeProbeSnapshot(string $dir): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $item) {
        if ($item->isFile()) {
            $files[substr($item->getPathname(), strlen($dir))] = hash('sha256', (string) file_get_contents($item->getPathname()));
        }
    }
    ksort($files);
    return $files;
}

function childNodeProbeRequest(string $helper, string $root, string $path): array
{
    $command = [PHP_BINARY, $helper, $root, $path];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['POFF_TEST_AUTH_BYPASS' => '1'] + getenv());
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    $status = proc_close($process);
    return ['status' => $status, 'stdout' => $stdout, 'stderr' => $stderr, 'json' => json_decode($stdout, true)];
}

mkdir($root . '/child/folder', 0777, true);
mkdir($root . '/parent');
file_put_contents($root . '/child/poff.node.json', '{"id":"poff_node_child"}');
file_put_contents($root . '/child/poff.config.json', '{"id":"poff_child_folder","type":"folder","title":"Child","tree":[]}');
file_put_contents($root . '/child/file.txt', 'child file');
file_put_contents($root . '/child/folder/inner.txt', 'inner');
file_put_contents($root . '/parent/file.txt', 'parent file');
file_put_contents($root . '/poff.config.json', '{"type":"folder","tree":[]}');

$childBefore = childNodeProbeSnapshot($root . '/child');
$denied = [];
foreach (['child', 'child/file.txt', 'child/folder'] as $target) {
    $result = childNodeProbeRequest($helper, $root, $target);
    $payload = is_array($result['json']) ? $result['json'] : [];
    $denied[$target] = [
        'exposedConfig' => isset($payload['config']),
        'staleTarget' => $payload['staleTarget'] ?? null,
        'error' => $payload['error'] ?? null,
        'stderr' => $result['stderr'],
    ];
}
$childAfter = childNodeProbeSnapshot($root . '/child');

$controls = [];
foreach (['parent', 'parent/file.txt'] as $target) {
    $result = childNodeProbeRequest($helper, $root, $target);
    $payload = is_array($result['json']) ? $result['json'] : [];
    $controls[$target] = [
        'allowed' => $payload['allowed'] ?? null,
        'configId' => is_string($payload['config']['id'] ?? null) && str_starts_with($payload['config']['id'], 'poff_'),
        'subject' => $payload['subjectTarget'] ?? null,
    ];
}
$parentConfig = json_decode((string) file_get_contents($root . '/parent/poff.config.json'), true);

echo json_encode([
    'childUnchanged' => $childBefore === $childAfter,
    'childFiles' => array_keys($childAfter),
    'denied' => $denied,
    'controls' => $controls,
    'parentFolderIdPersisted' => is_string($parentConfig['id'] ?? null),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

childNodeProbeRemove($root);
