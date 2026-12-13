<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit/move.php';

$root = (string) ($argv[1] ?? '');
$mode = (string) ($argv[2] ?? '');
if ($mode === 'prepare') {
    mkdir($root . '/destination');
    $ids = [];
    foreach (['left.txt', 'right.txt'] as $name) {
        file_put_contents($root . '/' . $name, $name);
        $ids[$name] = PoffConfig::ensureFileConfig($root, $name)['id'];
    }
    PoffConfig::ensure($root . '/destination');
    PoffConfig::updateFolderConfig($root, static function (array $config): array {
        foreach ($config['tree'] as &$item) {
            if (in_array($item['name'], ['left.txt', 'right.txt'], true)) {
                $item['title'] = 'Custom ' . $item['name'];
            }
        }
        unset($item);
        return ['config' => $config, 'error' => null];
    });
    echo json_encode($ids);
    exit;
}
if ($mode === 'prepare-same') {
    mkdir($root . '/left');
    mkdir($root . '/right');
    file_put_contents($root . '/race.txt', 'single source');
    $id = PoffConfig::ensureFileConfig($root, 'race.txt')['id'];
    PoffConfig::ensure($root . '/left');
    PoffConfig::ensure($root . '/right');
    echo json_encode(['id' => $id]);
    exit;
}
if ($mode === 'move') {
    $name = (string) ($argv[3] ?? '');
    file_put_contents($root . '/.ready-' . $name, 'ready');
    $deadline = microtime(true) + 5;
    while (!is_file($root . '/.start') && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($root . '/.start')) throw new RuntimeException('Move barrier timed out.');
    echo json_encode(cmsMoveTarget($root, $name, 'destination'));
    exit;
}
if ($mode === 'move-same') {
    $destination = (string) ($argv[3] ?? '');
    file_put_contents($root . '/.ready-same-' . $destination, 'ready');
    $deadline = microtime(true) + 5;
    while (!is_file($root . '/.start-same') && microtime(true) < $deadline) {
        usleep(1000);
    }
    if (!is_file($root . '/.start-same')) throw new RuntimeException('Same-work move barrier timed out.');
    echo json_encode(cmsMoveTarget($root, 'race.txt', $destination));
    exit;
}
if ($mode === 'inspect') {
    $ids = [];
    foreach (['left.txt', 'right.txt'] as $name) {
        $ids[$name] = PoffConfig::readFileConfig($root . '/destination', $name)['id'];
    }
    echo json_encode(['ids' => $ids, 'tree' => PoffConfig::read($root . '/destination')['tree']]);
    exit;
}
if ($mode === 'inspect-same') {
    $placements = [];
    foreach (['left', 'right'] as $directory) {
        $path = $root . '/' . $directory . '/race.txt';
        if (is_file($path)) {
            $placements[$directory] = PoffConfig::readFileConfig($root . '/' . $directory, 'race.txt')['id'] ?? null;
        }
    }
    echo json_encode(['placements' => $placements]);
    exit;
}
throw new RuntimeException('Unknown move mode.');
