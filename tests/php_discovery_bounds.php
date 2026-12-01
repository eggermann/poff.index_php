<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/Converter.php';

$root = (string) ($argv[1] ?? '');
$mode = (string) ($argv[2] ?? '');
try {
    if ($mode === 'directory') {
        $definitions = Converter::discoverInDirectory($root, (string) ($argv[3] ?? 'converters'));
        echo json_encode(['limited' => false, 'labels' => array_values(array_column($definitions, 'label'))]);
    } elseif ($mode === 'catalog') {
        echo json_encode(['limited' => false, 'count' => count(Converter::discover($root))]);
    } elseif ($mode === 'refresh') {
        $before = PoffConfig::findWorkLocations($root);
        rename($root . '/first', $root . '/moved');
        $moved = PoffConfig::findWorkLocations($root);
        file_put_contents($root . '/poff.config.json', json_encode(['tree' => [['name' => 'moved', 'visible' => false]]]));
        $hidden = PoffConfig::findWorkLocations($root);
        echo json_encode(['before' => array_column($before, 'path'), 'moved' => array_column($moved, 'path'), 'hidden' => $hidden]);
    } else {
        echo json_encode(['limited' => false, 'count' => count(PoffConfig::findWorkLocations($root))]);
    }
} catch (LengthException) {
    echo json_encode(['limited' => true, 'count' => 0]);
}
