<?php
declare(strict_types=1);
require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/Converter.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';

// Exercise the documented operator procedure on separate disposable roots only.
$base = sys_get_temp_dir() . '/poff-migration-' . bin2hex(random_bytes(8));
$root = $base . '/node';
$factory = $base . '/template';
$folder = $root . '/tools/old-text';
mkdir($folder . '/.layout', 0700, true);
mkdir($factory, 0700, true);
file_put_contents($root . '/poff.node.json', json_encode(['schemaVersion' => 1, 'id' => 'poff_node_' . str_repeat('a', 32)]));
file_put_contents($folder . '/poff.config.json', json_encode(['id' => 'old-work', 'title' => 'Existing title', 'work' => ['type' => 'converter', 'template' => 'converter'], 'custom' => ['keep' => true]]));
file_put_contents($folder . '/converter.json', json_encode(['type' => 'converter', 'name' => 'old-text', 'engine' => 'remote-node', 'accepts' => ['text/plain'], 'outputs' => ['text/html'], 'remote' => ['endpoint' => 'https://old.example/converter.php'], 'network' => ['publish' => true]]));
file_put_contents($folder . '/.layout/style.css', '/* retain existing layout */');
file_put_contents($base . '/operator-registry.json', '{"operator-owned":"unchanged"}');
try {
    $installed = Converter::ensureVisibleConverterFolder($factory, 'convert-pageoff-remote-text');
    if (($installed['ok'] ?? false) !== true) throw new RuntimeException('Template fixture failed.');
    $template = PoffConfig::readStoredConfigFile($factory . '/converters/convert-pageoff-remote-text/poff.config.json');
    $candidate = $template['work']['capabilities']['converter'];
    $candidate['stableId'] = 'converter/old-text';
    $candidate['name'] = 'old-text';
    $candidate['remote'] = [];
    $candidate['url'] = '';
    $candidate['network'] = ['publish' => false];
    $configPath = $folder . '/poff.config.json';
    $before = file_get_contents($configPath);
    $legacyBytes = file_get_contents($folder . '/converter.json');
    $registryBytes = file_get_contents($base . '/operator-registry.json');
    $current = PoffConfig::readStoredConfigFile($configPath);
    $dryRun = ['workId' => $current['id'], 'capability' => $candidate];
    $dryRunUnchanged = file_get_contents($configPath) === $before;
    $prior = $current['work']['capabilities']['converter'] ?? null;
    $change = static function (?array $expected, array $replacement) use ($dryRun): Closure {
        return static function (array $resolved, ?array $stored) use ($dryRun, $expected, $replacement): array {
            if (($stored['id'] ?? null) !== $dryRun['workId']
                || ($stored['work']['capabilities']['converter'] ?? null) !== $expected) {
                return ['config' => $resolved, 'error' => 'Review required'];
            }
            // Work on the locked stored fields. Resolved templates belong to the viewer.
            $stored['work']['capabilities']['converter'] = $replacement;
            return ['config' => $stored, 'error' => null];
        };
    };
    $apply = $change($prior, $candidate);
    $first = PoffConfig::updateFolderConfig($folder, $apply);
    $after = file_get_contents($configPath);
    $stored = PoffConfig::readStoredConfigFile($configPath);
    $second = ($stored['work']['capabilities']['converter'] ?? null) === $candidate
        ? ['config' => $stored, 'error' => null]
        : PoffConfig::updateFolderConfig($folder, $apply);
    $definition = Converter::definitionFromFolder($root, 'tools/old-text');
    $sameBytes = file_get_contents($configPath) === $after;
    // The legacy descriptor advertises publish=true. Explicitly keep publication off on return.
    $rollbackFields = ['network' => ['publish' => false]];
    $rollback = $change($candidate, $rollbackFields);
    $edited = $candidate;
    $edited['name'] = 'Another operator edit';
    PoffConfig::updateFolderConfig($folder, $change($candidate, $edited));
    $changed = file_get_contents($configPath);
    $staleApply = PoffConfig::updateFolderConfig($folder, $apply);
    $staleRollback = PoffConfig::updateFolderConfig($folder, $rollback);
    $conflictsPreserved = $changed !== $after && file_get_contents($configPath) === $changed
        && $staleApply['error'] === 'Review required' && $staleRollback['error'] === 'Review required';

    // After explicit review, repeat the migration and make an unrelated edit before rollback.
    PoffConfig::updateFolderConfig($folder, $change($edited, $candidate));
    PoffConfig::updateFolderConfig($folder, static function (array $resolved, array $stored): array {
        $stored['title'] = 'New title';
        return ['config' => $stored];
    });
    $expected = PoffConfig::readStoredConfigFile($configPath);
    $expected['work']['capabilities']['converter'] = $rollbackFields;
    $restored = PoffConfig::updateFolderConfig($folder, $rollback);
    $legacy = Converter::definitionFromFolder($root, 'tools/old-text');
    echo json_encode([
        'dryRunNoWrites' => $dryRunUnchanged,
        'errors' => [$first['error'], $second['error']],
        'stableWorkId' => $second['config']['id'],
        'legacyId' => $definition['id'],
        'engine' => $definition['engine'],
        'published' => $definition['network']['publish'],
        'idempotentBytes' => $sameBytes,
        'staleChangesRejected' => $conflictsPreserved,
        'rollbackPreservesLaterEdits' => $restored['error'] === null && $expected['title'] === 'New title'
            && $expected['id'] === $dryRun['workId'] && PoffConfig::readStoredConfigFile($configPath) === $expected,
        'restoredEngine' => $legacy['engine'],
        'restoredPublished' => $legacy['network']['publish'],
        'customRetained' => $second['config']['custom'] === ['keep' => true],
        'titleRetained' => $second['config']['title'] === 'Existing title',
        'layoutRetained' => file_get_contents($folder . '/.layout/style.css') === '/* retain existing layout */',
        'legacyDefinitionRetained' => file_get_contents($folder . '/converter.json') === $legacyBytes,
        'registryUnchanged' => file_get_contents($base . '/operator-registry.json') === $registryBytes,
        'phpInstalled' => is_file($folder . '/converter.php'),
    ], JSON_THROW_ON_ERROR);
} finally {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    rmdir($base);
}
