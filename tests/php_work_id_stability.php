<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';

if (($argv[1] ?? '') === 'address-writer') {
    $rootDir = (string) ($argv[2] ?? '');
    $worker = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT);
    if ($rootDir === '' || !is_int($worker) || $worker < 0 || $worker > 7) {
        fwrite(STDERR, "Invalid node-address writer arguments.\n");
        exit(2);
    }
    for ($entry = 0; $entry < 16; $entry++) {
        $number = $worker * 16 + $entry + 1;
        $nodeId = 'poff_node_' . str_pad(dechex($number), 32, '0', STR_PAD_LEFT);
        PoffRemoteNodeAddresses::remember($rootDir, $nodeId, 'https://node-' . $number . '.example');
    }
    exit(0);
}

$rootDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-work-id-' . bin2hex(random_bytes(8));
$outsideLockPath = $rootDir . '-outside-lock';
mkdir($rootDir, 0755, true);
file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'note.txt', 'identity stability fixture');
file_put_contents($outsideLockPath, 'outside-lock-marker');

try {
    $firstFolder = PoffConfig::ensure($rootDir);
    $secondFolder = PoffConfig::ensure($rootDir);
    $legacyFolder = $rootDir . DIRECTORY_SEPARATOR . 'legacy-folder';
    mkdir($legacyFolder, 0755, true);
    $legacyInitial = PoffConfig::ensure($legacyFolder);
    $legacyConfigPath = PoffConfig::configPath($legacyFolder);
    $legacyConfig = json_decode((string) file_get_contents($legacyConfigPath), true);
    unset($legacyConfig['id']);
    file_put_contents($legacyConfigPath, json_encode($legacyConfig));
    touch($legacyFolder, time() - 60);
    $legacyEnsured = PoffConfig::ensure($legacyFolder);
    $legacyPersisted = json_decode((string) file_get_contents($legacyConfigPath), true);
    $legacyMissingIdPersisted = is_array($legacyPersisted)
        && preg_match('/^poff_[a-f0-9]{16}$/', (string) ($legacyEnsured['id'] ?? '')) === 1
        && ($legacyPersisted['id'] ?? null) === $legacyEnsured['id']
        && $legacyEnsured['id'] !== ($legacyInitial['id'] ?? null);

    $shortConfigFolder = $rootDir . DIRECTORY_SEPARATOR . 'short-config-write';
    mkdir($shortConfigFolder, 0755, true);
    $GLOBALS['__poff_config_json_writer'] = static function (string $path, string $contents): int|false {
        return file_put_contents($path, substr($contents, 0, max(0, strlen($contents) - 1)), LOCK_EX);
    };
    try {
        PoffConfig::ensure($shortConfigFolder);
        $shortFolderConfigWriteRejected = false;
    } catch (RuntimeException) {
        $temporaryFiles = glob($shortConfigFolder . DIRECTORY_SEPARATOR . '.poff-config-*') ?: [];
        $shortFolderConfigWriteRejected = !is_file(PoffConfig::configPath($shortConfigFolder)) && $temporaryFiles === [];
    } finally {
        unset($GLOBALS['__poff_config_json_writer']);
    }

    $firstFile = PoffConfig::ensureFileConfig($rootDir, 'note.txt');
    $secondFile = PoffConfig::ensureFileConfig($rootDir, 'note.txt');
    $fileConfigPath = PoffConfig::fileConfigPath($rootDir, 'note.txt');
    $legacyFileConfig = json_decode((string) file_get_contents($fileConfigPath), true);
    unset($legacyFileConfig['id']);
    file_put_contents($fileConfigPath, json_encode($legacyFileConfig));
    touch($rootDir . DIRECTORY_SEPARATOR . 'note.txt', time() - 60);
    $legacyFileEnsured = PoffConfig::ensureFileConfig($rootDir, 'note.txt');
    $legacyFilePersisted = json_decode((string) file_get_contents($fileConfigPath), true);
    $legacyFileMissingIdPersisted = is_array($legacyFilePersisted)
        && preg_match('/^poff_[a-f0-9]{16}$/', (string) ($legacyFileEnsured['id'] ?? '')) === 1
        && ($legacyFilePersisted['id'] ?? null) === $legacyFileEnsured['id']
        && $legacyFileEnsured['id'] !== ($firstFile['id'] ?? null);

    $shortFileFolder = $rootDir . DIRECTORY_SEPARATOR . 'short-file-config-write';
    mkdir($shortFileFolder, 0755, true);
    file_put_contents($shortFileFolder . DIRECTORY_SEPARATOR . 'note.txt', 'short file metadata writer fixture');
    $GLOBALS['__poff_config_json_writer'] = static function (string $path, string $contents): int|false {
        return file_put_contents($path, substr($contents, 0, max(0, strlen($contents) - 1)), LOCK_EX);
    };
    try {
        PoffConfig::ensureFileConfig($shortFileFolder, 'note.txt');
        $shortFileConfigWriteRejected = false;
    } catch (RuntimeException) {
        $metadataDir = dirname(PoffConfig::fileConfigPath($shortFileFolder, 'note.txt'));
        $temporaryFiles = glob($metadataDir . DIRECTORY_SEPARATOR . '.poff-config-*') ?: [];
        $shortFileConfigWriteRejected = !is_file(PoffConfig::fileConfigPath($shortFileFolder, 'note.txt')) && $temporaryFiles === [];
    } finally {
        unset($GLOBALS['__poff_config_json_writer']);
    }

    $lockPath = $rootDir . DIRECTORY_SEPARATOR . '.poff-node-identity.lock';
    symlink($outsideLockPath, $lockPath);
    try {
        PoffNodeIdentity::ensure($rootDir);
        $lockLinkSafe = false;
    } catch (RuntimeException) {
        $lockLinkSafe = is_link($lockPath) && file_get_contents($outsideLockPath) === 'outside-lock-marker';
    }
    unlink($lockPath);
    $firstNodeId = PoffNodeIdentity::ensure($rootDir);
    $secondNodeId = PoffNodeIdentity::ensure($rootDir);
    $shortWriteRoot = $rootDir . DIRECTORY_SEPARATOR . 'short-node-write';
    mkdir($shortWriteRoot, 0755, true);
    $GLOBALS['__poff_node_identity_writer'] = static function (string $path, string $contents): int|false {
        return file_put_contents($path, substr($contents, 0, max(0, strlen($contents) - 1)));
    };
    try {
        PoffNodeIdentity::ensure($shortWriteRoot);
        $shortIdentityWriteRejected = false;
    } catch (RuntimeException) {
        $temporaryFiles = array_filter(
            scandir($shortWriteRoot) ?: [],
            static fn(string $name): bool => str_starts_with($name, '.poff-node-identity-')
                && $name !== '.poff-node-identity.lock'
        );
        $shortIdentityWriteRejected = !is_file(PoffNodeIdentity::path($shortWriteRoot)) && $temporaryFiles === [];
    } finally {
        unset($GLOBALS['__poff_node_identity_writer']);
    }
    $shortAddressRoot = $rootDir . DIRECTORY_SEPARATOR . 'short-address-write';
    mkdir($shortAddressRoot, 0755, true);
    $shortAddressNodeId = 'poff_node_abcdefabcdefabcdefabcdefabcdefab';
    $oldAddress = 'https://old-address.example/index.php';
    $newAddress = 'https://new-address.example/index.php';
    PoffRemoteNodeAddresses::remember($shortAddressRoot, $shortAddressNodeId, $oldAddress);
    $shortAddressPath = $shortAddressRoot . DIRECTORY_SEPARATOR . '.poff-node-addresses.json';
    $oldAddressBytes = file_get_contents($shortAddressPath);
    $GLOBALS['__poff_remote_node_addresses_writer'] = static function (string $path, string $contents): int|false {
        return file_put_contents($path, substr($contents, 0, max(0, strlen($contents) - 1)), LOCK_EX);
    };
    try {
        PoffRemoteNodeAddresses::remember($shortAddressRoot, $shortAddressNodeId, $newAddress);
        $shortAddressWriteRejected = false;
        $shortAddressPreserved = false;
    } catch (RuntimeException $error) {
        $temporaryFiles = array_filter(
            scandir($shortAddressRoot) ?: [],
            static fn(string $name): bool => str_starts_with($name, '.poff-node-address-')
        );
        $shortAddressWriteRejected = $error->getMessage() === 'Unable to save node addresses.';
        $shortAddressPreserved = is_string($oldAddressBytes)
            && file_get_contents($shortAddressPath) === $oldAddressBytes
            && $temporaryFiles === [];
    } finally {
        unset($GLOBALS['__poff_remote_node_addresses_writer']);
    }
    PoffRemoteNodeAddresses::remember($shortAddressRoot, $shortAddressNodeId, $newAddress);
    $retriedAddresses = PoffRemoteNodeAddresses::load($shortAddressRoot);
    $shortAddressRetrySucceeded = ($retriedAddresses[$shortAddressNodeId] ?? null) === $newAddress;

    file_put_contents($rootDir . DIRECTORY_SEPARATOR . '.poff-node-addresses.json', str_repeat('x', 1048577));
    $oversizedAddressMapRejected = PoffRemoteNodeAddresses::load($rootDir) === [];

    echo json_encode([
        'folder' => [$firstFolder['id'] ?? '', $secondFolder['id'] ?? ''],
        'legacyMissingIdPersisted' => $legacyMissingIdPersisted,
        'shortFolderConfigWriteRejected' => $shortFolderConfigWriteRejected,
        'file' => [$firstFile['id'] ?? '', $secondFile['id'] ?? ''],
        'legacyFileMissingIdPersisted' => $legacyFileMissingIdPersisted,
        'legacyFileId' => $legacyFileEnsured['id'] ?? '',
        'shortFileConfigWriteRejected' => $shortFileConfigWriteRejected,
        'newIds' => [PoffConfig::newWorkId(), PoffConfig::newWorkId()],
        'workIdValidation' => [
            PoffConfig::isNormalizedWorkId('poff_stable-id_1') === true,
            PoffConfig::isNormalizedWorkId(' poff_stable-id_1 ') === false,
            PoffConfig::normalizeWorkId(' poff_stable-id_1 ') === 'poff_stable-id_1',
            PoffConfig::normalizeWorkId('other-id') === '',
        ],
        'nodeIds' => [$firstNodeId, $secondNodeId],
        'lockLinkSafe' => $lockLinkSafe,
        'shortIdentityWriteRejected' => $shortIdentityWriteRejected,
        'shortAddressWriteRejected' => $shortAddressWriteRejected,
        'shortAddressPreserved' => $shortAddressPreserved,
        'shortAddressRetrySucceeded' => $shortAddressRetrySucceeded,
        'oversizedAddressMapRejected' => $oversizedAddressMapRejected,
        'locations' => PoffConfig::findWorkLocations($rootDir),
    ], JSON_UNESCAPED_SLASHES);
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($rootDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isDir()) {
            rmdir($entry->getPathname());
        } else {
            unlink($entry->getPathname());
        }
    }
    rmdir($rootDir);
    @unlink($outsideLockPath);
}
