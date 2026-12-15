<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/NodeIdentity.php';

$temporaryRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-node-rotation-' . bin2hex(random_bytes(6));
$sourceRoot = $temporaryRoot . DIRECTORY_SEPARATOR . 'source';
$cloneRoot = $temporaryRoot . DIRECTORY_SEPARATOR . 'clone';
mkdir($sourceRoot, 0755, true);
mkdir($cloneRoot, 0755, true);

try {
    $sourceId = PoffNodeIdentity::ensure($sourceRoot);
    file_put_contents($sourceRoot . DIRECTORY_SEPARATOR . 'poff.config.json', json_encode(['id' => 'poff_existing_work_id']));
    copy(PoffNodeIdentity::path($sourceRoot), PoffNodeIdentity::path($cloneRoot));
    copy($sourceRoot . DIRECTORY_SEPARATOR . 'poff.config.json', $cloneRoot . DIRECTORY_SEPARATOR . 'poff.config.json');

    $rotated = PoffNodeIdentity::rotate($cloneRoot);
    $cloneReadAfterInitialRotation = PoffNodeIdentity::read($cloneRoot);
    $rotationIdentityPath = PoffNodeIdentity::path($cloneRoot);
    $identityBeforeFailedRotation = file_get_contents($rotationIdentityPath);
    $idBeforeFailedRotation = PoffNodeIdentity::read($cloneRoot);
    $workConfigPath = $cloneRoot . DIRECTORY_SEPARATOR . 'poff.config.json';
    $workIdBeforeFailedRotation = json_decode((string) file_get_contents($workConfigPath), true)['id'] ?? null;
    $GLOBALS['__poff_node_identity_writer'] = static function (string $path, string $contents): int|false {
        return file_put_contents($path, substr($contents, 0, max(0, strlen($contents) - 1)), LOCK_EX);
    };
    try {
        PoffNodeIdentity::rotate($cloneRoot);
        $rotationShortWriteRejected = false;
        $rotationShortWritePreserved = false;
    } catch (RuntimeException $error) {
        $temporaryFiles = array_filter(
            glob($cloneRoot . DIRECTORY_SEPARATOR . '.poff-node-identity-*') ?: [],
            static fn(string $path): bool => basename($path) !== '.poff-node-identity.lock'
        );
        $rotationShortWriteRejected = $error->getMessage() === 'Could not write PageOff node identity file.';
        $rotationShortWritePreserved = is_string($identityBeforeFailedRotation)
            && file_get_contents($rotationIdentityPath) === $identityBeforeFailedRotation
            && PoffNodeIdentity::read($cloneRoot) === $idBeforeFailedRotation
            && (json_decode((string) file_get_contents($workConfigPath), true)['id'] ?? null) === $workIdBeforeFailedRotation
            && $temporaryFiles === [];
    } finally {
        unset($GLOBALS['__poff_node_identity_writer']);
    }
    $retryRotation = PoffNodeIdentity::rotate($cloneRoot);
    $rotationShortWriteRetrySucceeded = $retryRotation['previousId'] === $idBeforeFailedRotation
        && $retryRotation['id'] !== $idBeforeFailedRotation;
    $cloneFile = json_decode((string) file_get_contents($rotationIdentityPath), true);
    $sourceRead = PoffNodeIdentity::read($sourceRoot);

    file_put_contents(PoffNodeIdentity::path($sourceRoot), json_encode([
        'id' => $sourceId,
        'padding' => str_repeat('x', 4096),
    ]));
    try {
        PoffNodeIdentity::read($sourceRoot);
        $oversizedIdentityRejected = false;
    } catch (RuntimeException $error) {
        $oversizedIdentityRejected = true;
    }

    echo json_encode([
        'sourceId' => $sourceId,
        'rotated' => $rotated,
        'sourceRead' => $sourceRead,
        'cloneRead' => $cloneReadAfterInitialRotation,
        'cloneAfterRetryRead' => PoffNodeIdentity::read($cloneRoot),
        'retryRotation' => $retryRotation,
        'cloneRotatedAt' => $cloneFile['rotatedAt'] ?? null,
        'rotationShortWriteRejected' => $rotationShortWriteRejected,
        'rotationShortWritePreserved' => $rotationShortWritePreserved,
        'rotationShortWriteRetrySucceeded' => $rotationShortWriteRetrySucceeded,
        'oversizedIdentityRejected' => $oversizedIdentityRejected,
        'sourceWorkId' => json_decode((string) file_get_contents($sourceRoot . DIRECTORY_SEPARATOR . 'poff.config.json'), true)['id'] ?? null,
        'cloneWorkId' => json_decode((string) file_get_contents($cloneRoot . DIRECTORY_SEPARATOR . 'poff.config.json'), true)['id'] ?? null,
    ], JSON_UNESCAPED_SLASHES);
} finally {
    foreach ([$sourceRoot, $cloneRoot] as $nodeRoot) {
        foreach (scandir($nodeRoot) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                @unlink($nodeRoot . DIRECTORY_SEPARATOR . $entry);
            }
        }
        @rmdir($nodeRoot);
    }
    @rmdir($temporaryRoot);
}
