<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';

$root = realpath((string) ($argv[1] ?? ''));
$mode = (string) ($argv[2] ?? '');
if (!is_string($root) || !is_dir($root)) {
    fwrite(STDERR, "Invalid Node root.\n");
    exit(2);
}

if (in_array($mode, ['prepare', 'commit', 'identity-conflict'], true)) {
    file_put_contents($root . '/note.txt', 'note');
    PoffConfig::ensure($root);
    $config = PoffConfig::ensureFileConfig($root, 'note.txt');
    $layoutDirectory = PoffConfig::fileLayoutDir($root, 'note.txt');
    if (!is_dir($layoutDirectory) && !mkdir($layoutDirectory, 0755, true)) {
        fwrite(STDERR, "Could not create fixture layout directory.\n");
        exit(3);
    }
    file_put_contents($layoutDirectory . '/template.hbs', '<p>before</p>');
    file_put_contents($layoutDirectory . '/style.css', '.before{color:blue;}');
    $snapshot = PoffConfig::snapshotManagedLayoutDirectories([$layoutDirectory]);
    $transactionId = PoffLayoutMutationRecovery::begin(
        $root,
        is_array($snapshot) ? $snapshot : [],
        PoffConfig::fileConfigPath($root, 'note.txt'),
        (string) ($config['id'] ?? '')
    );
    if (!is_string($transactionId) || $transactionId === '') {
        fwrite(STDERR, "Could not prepare layout recovery.\n");
        exit(4);
    }
    file_put_contents($layoutDirectory . '/template.hbs', '<p>after</p>');

    if ($mode === 'commit') {
        file_put_contents($layoutDirectory . '/style.css', '.after{color:red;}');
        $update = PoffConfig::updateFileConfig(
            $root,
            'note.txt',
            static function (array $current): array {
                $current['title'] = 'Committed title';
                return ['config' => $current, 'error' => null];
            },
            static fn(string $configPath, array $updatedConfig): bool => PoffLayoutMutationRecovery::markCommitting(
                $root,
                $transactionId,
                $configPath,
                $updatedConfig
            )
        );
        if (($update['error'] ?? null) !== null) {
            fwrite(STDERR, (string) $update['error']);
            exit(5);
        }
    }

    if ($mode === 'identity-conflict') {
        $configPath = PoffConfig::fileConfigPath($root, 'note.txt');
        $stored = PoffConfig::readStoredConfigFile($configPath);
        $stored['id'] = 'poff_replacement_work';
        file_put_contents($configPath, json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    echo json_encode(['prepared' => true]);
    exit;
}

if ($mode === 'recover') {
    try {
        $ok = PoffConfig::withNodeMutationLock($root, static fn(): bool => true);
    } catch (Throwable) {
        $ok = false;
    }
    $layoutDirectory = PoffConfig::fileLayoutDir($root, 'note.txt');
    $config = PoffConfig::readFileConfig($root, 'note.txt');
    echo json_encode([
        'ok' => $ok,
        'template' => @file_get_contents($layoutDirectory . '/template.hbs'),
        'style' => @file_get_contents($layoutDirectory . '/style.css'),
        'title' => $config['title'] ?? null,
        'journalExists' => is_file($root . '/.works/.poff-layout-recovery.json'),
    ]);
    exit;
}

fwrite(STDERR, "Unknown layout recovery mode.\n");
exit(2);
