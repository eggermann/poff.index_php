<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';

function removeFixtureTree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($directory);
}

$mode = (string) ($argv[1] ?? '');
$root = (string) ($argv[2] ?? '');
$barrier = (string) ($argv[3] ?? '');

if ($mode === 'worker' || $mode === 'update-worker') {
    $workerKey = (string) ($argv[4] ?? '');
    file_put_contents($barrier . '.ready.' . getmypid(), 'ready');
    $deadline = microtime(true) + 10;
    while (!is_file($barrier . '.start') && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($barrier . '.start')) {
        fwrite(STDERR, "Concurrent config test barrier timed out.\n");
        exit(1);
    }

    if ($mode === 'worker') {
        $folder = PoffConfig::ensure($root);
        $file = PoffConfig::ensureFileConfig($root, 'note.txt');
        echo json_encode([
            'folderId' => (string) ($folder['id'] ?? ''),
            'fileId' => (string) ($file['id'] ?? ''),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    $result = PoffConfig::updateFolderConfig($root, static function (array $config) use ($workerKey): array {
        usleep(100000);
        $updates = is_array($config['concurrentUpdates'] ?? null) ? $config['concurrentUpdates'] : [];
        $updates[$workerKey] = true;
        $config['concurrentUpdates'] = $updates;
        return ['config' => $config, 'error' => null];
    });
    echo json_encode([
        'updated' => ($result['error'] ?? null) === null,
        'keyStored' => !empty($result['config']['concurrentUpdates'][$workerKey]),
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-config-concurrent-' . bin2hex(random_bytes(8));
$barrier = $root . '.barrier';
mkdir($root, 0755, true);
file_put_contents($root . DIRECTORY_SEPARATOR . 'note.txt', 'stable file identity');
for ($index = 0; $index < 1200; $index++) {
    file_put_contents($root . DIRECTORY_SEPARATOR . 'item-' . $index . '.txt', 'x');
}

$processes = [];
$updateProcesses = [];
$updateBarrier = $root . '.update-barrier';
$workerCount = 4;
try {
    for ($index = 0; $index < $workerCount; $index++) {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, __FILE__, 'worker', $root, $barrier],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start concurrent config worker.');
        }
        fclose($pipes[0]);
        $processes[] = ['process' => $process, 'pipes' => $pipes];
    }

    $deadline = microtime(true) + 10;
    while (count(glob($barrier . '.ready.*') ?: []) < $workerCount && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (count(glob($barrier . '.ready.*') ?: []) !== $workerCount) {
        throw new RuntimeException('Concurrent config workers did not become ready.');
    }
    file_put_contents($barrier . '.start', 'go');

    $workers = [];
    foreach ($processes as $entry) {
        $stdout = stream_get_contents($entry['pipes'][1]);
        $stderr = stream_get_contents($entry['pipes'][2]);
        fclose($entry['pipes'][1]);
        fclose($entry['pipes'][2]);
        $exitCode = proc_close($entry['process']);
        if ($exitCode !== 0) {
            throw new RuntimeException('Concurrent config worker failed: ' . $stderr);
        }
        $worker = json_decode((string) $stdout, true);
        if (!is_array($worker)) {
            throw new RuntimeException('Concurrent config worker returned invalid JSON.');
        }
        $workers[] = $worker;
    }

    $folder = json_decode((string) file_get_contents($root . DIRECTORY_SEPARATOR . 'poff.config.json'), true);
    $file = json_decode((string) file_get_contents($root . DIRECTORY_SEPARATOR . '.works' . DIRECTORY_SEPARATOR . 'note.txt.config.json'), true);

    $folder['extensionMetadata'] = ['marker' => 'keep'];
    file_put_contents($root . DIRECTORY_SEPARATOR . 'poff.config.json', json_encode($folder));
    file_put_contents($root . DIRECTORY_SEPARATOR . 'added-after-init.txt', 'new tree entry');
    touch($root, time() + 2);

    foreach (['left', 'right'] as $workerKey) {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, __FILE__, 'update-worker', $root, $updateBarrier, $workerKey],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start config update worker.');
        }
        fclose($pipes[0]);
        $updateProcesses[] = ['process' => $process, 'pipes' => $pipes];
    }

    $updateWorkerCount = count($updateProcesses);
    $deadline = microtime(true) + 10;
    while (count(glob($updateBarrier . '.ready.*') ?: []) < $updateWorkerCount && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (count(glob($updateBarrier . '.ready.*') ?: []) !== $updateWorkerCount) {
        throw new RuntimeException('Config update workers did not become ready.');
    }
    file_put_contents($updateBarrier . '.start', 'go');

    $updateResults = [];
    foreach ($updateProcesses as $entry) {
        $stdout = stream_get_contents($entry['pipes'][1]);
        $stderr = stream_get_contents($entry['pipes'][2]);
        fclose($entry['pipes'][1]);
        fclose($entry['pipes'][2]);
        $exitCode = proc_close($entry['process']);
        if ($exitCode !== 0) {
            throw new RuntimeException('Config update worker failed: ' . $stderr);
        }
        $worker = json_decode((string) $stdout, true);
        if (!is_array($worker)) {
            throw new RuntimeException('Config update worker returned invalid JSON.');
        }
        $updateResults[] = $worker;
    }
    $finalFolder = json_decode((string) file_get_contents($root . DIRECTORY_SEPARATOR . 'poff.config.json'), true);

    echo json_encode([
        'workers' => $workers,
        'folderId' => (string) ($folder['id'] ?? ''),
        'fileId' => (string) ($file['id'] ?? ''),
        'updateWorkers' => $updateResults,
        'concurrentUpdates' => $finalFolder['concurrentUpdates'] ?? [],
        'extensionMetadata' => $finalFolder['extensionMetadata'] ?? [],
    ], JSON_UNESCAPED_SLASHES);
} finally {
    foreach (array_merge($processes, $updateProcesses) as $entry) {
        if (is_resource($entry['process'])) {
            proc_terminate($entry['process']);
            foreach ($entry['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_close($entry['process']);
        }
    }
    removeFixtureTree($root);
    foreach (glob($barrier . '*') ?: [] as $path) {
        @unlink($path);
    }
    foreach (glob($updateBarrier . '*') ?: [] as $path) {
        @unlink($path);
    }
}
