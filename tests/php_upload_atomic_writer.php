<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit/upload/core.php';

$target = (string) ($argv[1] ?? '');
$source = (string) ($argv[2] ?? '');
if (($argv[3] ?? '') === 'initializing-lease') {
    $temporaryPath = $target . DIRECTORY_SEPARATOR . '.poff-upload-abcdef123456';
    $stage = fopen($temporaryPath, 'x+b');
    if (!$stage || !flock($stage, LOCK_EX | LOCK_NB)) {
        exit(2);
    }
    file_put_contents($temporaryPath . '.lease', '');
    $active = cmsUploadRecoverTemporaryFiles($target);
    fclose($stage);
    $abandoned = cmsUploadRecoverTemporaryFiles($target);
    echo json_encode(['active' => $active, 'abandoned' => $abandoned]);
    exit(0);
}
if (($argv[3] ?? '') === 'duplicate-normalized') {
    $result = cmsStoreUploadEntries($target, [
        ['name' => 'a?b.txt', 'tmp_name' => $source],
        ['name' => 'a*b.txt', 'tmp_name' => $source],
    ]);
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
    exit($result['stored'] === [] && $result['errors'] !== [] ? 0 : 1);
}
if (($argv[3] ?? '') === 'stage-replaced') {
    // Simulate a SAPI moving a different inode into the reserved location without
    // notifying the parent PHP process that its cached stat is now stale.
    $GLOBALS['__poff_upload_copy'] = static function (string $from, string $to): bool {
        lstat($to);
        $process = proc_open([PHP_BINARY, '-n', '-r', 'exit(rename($argv[1], $argv[2]) ? 0 : 1);',
            $from, $to], [], $pipes);
        return is_resource($process) && proc_close($process) === 0;
    };
    $result = cmsStoreUploadEntries($target, [['name' => 'public.txt', 'tmp_name' => $source]]);
    echo json_encode($result, JSON_THROW_ON_ERROR);
    exit;
}
if (($argv[3] ?? '') === 'short-write') {
    $GLOBALS['__poff_upload_copy'] = static function (string $from, string $to): bool {
        $contents = file_get_contents($from);
        if (!is_string($contents)) {
            return false;
        }
        file_put_contents($to, substr($contents, 0, max(0, strlen($contents) - 1)));
        return true;
    };
    $result = cmsStoreUploadEntries($target, [['name' => 'public.txt', 'tmp_name' => $source]]);
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
    exit($result['stored'] === [] && $result['errors'] !== [] ? 0 : 1);
}
if (($argv[3] ?? '') === 'crash-before-publish') {
    $GLOBALS['__poff_upload_before_publish'] = static function (string $temporaryPath, string $targetPath): never {
        exit(74);
    };
    cmsStoreUploadEntries($target, [['name' => 'public.txt', 'tmp_name' => $source]]);
    exit(1);
}
if (($argv[3] ?? '') === 'invalid-lease') {
    $temporaryPath = $target . DIRECTORY_SEPARATOR . '.poff-upload-abcdef123456';
    file_put_contents($temporaryPath, 'ambiguous staged bytes');
    file_put_contents($temporaryPath . '.lease', '{"schemaVersion":999}');
    $result = cmsStoreUploadEntries($target, [['name' => 'public.txt', 'tmp_name' => $source]]);
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
    exit($result['stored'] === [] && $result['errors'] !== [] ? 0 : 1);
}
if (($argv[3] ?? '') === 'linked-stage') {
    $temporaryPath = $target . DIRECTORY_SEPARATOR . '.poff-upload-abcdef123456';
    if (!symlink($source, $temporaryPath)) {
        exit(2);
    }
    $result = cmsStoreUploadEntries($target, [['name' => 'public.txt', 'tmp_name' => $source]]);
    echo json_encode($result, JSON_UNESCAPED_SLASHES);
    exit($result['stored'] === [] && $result['errors'] !== [] ? 0 : 1);
}
for ($index = 0; $index < 32; $index++) {
    $result = cmsStoreUploadEntries($target, [['name' => 'public.txt', 'tmp_name' => $source]]);
    if ($result['errors'] !== []) {
        throw new RuntimeException(implode('; ', $result['errors']));
    }
}
echo json_encode(['ok' => true]);
