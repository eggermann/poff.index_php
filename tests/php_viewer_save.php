<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit.php';

$cwdArg = $argv[1] ?? '';
$cwd = realpath($cwdArg);
if ($cwd === false || !is_dir($cwd)) {
    fwrite(STDERR, "Invalid cwd: {$cwdArg}\n");
    exit(1);
}

$relativePath = $argv[2] ?? '';
$payloadArg = $argv[3] ?? '{}';
$payload = json_decode($payloadArg, true);
if (!is_array($payload)) {
    $payload = [];
}

$testFailConfigAfterLayout = !empty($payload['_testFailConfigWriteAfterLayout']);
$testShortLayoutAfterFirstWrite = !empty($payload['_testShortLayoutWriteAfterOne']);
$testFailParentTreeWrite = !empty($payload['_testFailParentTreeWrite']);
$testCrashParentTreeWrite = !empty($payload['_testCrashParentTreeWrite']);
unset($payload['_testFailConfigWriteAfterLayout'], $payload['_testShortLayoutWriteAfterOne'], $payload['_testFailParentTreeWrite'], $payload['_testCrashParentTreeWrite']);
if ($testFailConfigAfterLayout || $testShortLayoutAfterFirstWrite || $testFailParentTreeWrite || $testCrashParentTreeWrite) {
    $layoutWrites = 0;
    $parentTreeConfigDirectory = ($testFailParentTreeWrite || $testCrashParentTreeWrite)
        ? realpath(dirname($cwd . DIRECTORY_SEPARATOR . $relativePath))
        : false;
    $committedTitle = (string) ($payload['title'] ?? '');
    $subjectConfigCommitted = false;
    $GLOBALS['__poff_managed_layout_writer'] = static function (string $path, string $contents) use (&$layoutWrites, $testShortLayoutAfterFirstWrite): int|false {
        $layoutWrites++;
        if ($testShortLayoutAfterFirstWrite && $layoutWrites === 2) {
            return file_put_contents($path, substr($contents, 0, max(1, intdiv(strlen($contents), 2))), LOCK_EX);
        }
        return file_put_contents($path, $contents, LOCK_EX);
    };
    if ($testFailConfigAfterLayout || $testFailParentTreeWrite || $testCrashParentTreeWrite) {
        $GLOBALS['__poff_config_json_writer'] = static function (string $path, string $contents) use (&$layoutWrites, &$subjectConfigCommitted, $testFailConfigAfterLayout, $testFailParentTreeWrite, $testCrashParentTreeWrite, $parentTreeConfigDirectory, $committedTitle): int|false {
            if ($layoutWrites > 0) {
                return false;
            }
            if ($testFailConfigAfterLayout) {
                return file_put_contents($path, $contents, LOCK_EX);
            }
            if (($testFailParentTreeWrite || $testCrashParentTreeWrite) && basename(dirname($path)) === '.works') {
                $written = file_put_contents($path, $contents, LOCK_EX);
                $saved = json_decode($contents, true);
                if ($written === strlen($contents) && is_array($saved) && ($saved['title'] ?? null) === $committedTitle) {
                    $subjectConfigCommitted = true;
                }
                return $written;
            }
            if ($testCrashParentTreeWrite && $subjectConfigCommitted && $parentTreeConfigDirectory !== false
                && realpath(dirname($path)) === $parentTreeConfigDirectory
                && str_starts_with(basename($path), '.poff-config-')) {
                exit(77);
            }
            if ($testFailParentTreeWrite && $subjectConfigCommitted && $parentTreeConfigDirectory !== false
                && realpath(dirname($path)) === $parentTreeConfigDirectory
                && str_starts_with(basename($path), '.poff-config-')) {
                return false;
            }
            return file_put_contents($path, $contents, LOCK_EX);
        };
    }
}

$_GET = [
    'edit' => 'save',
    'path' => $relativePath,
];
$_POST = $payload;
$_SERVER['REQUEST_METHOD'] = 'POST';

chdir($cwd);
if (!empty($payload['_testRecoverOnly'])) {
    PoffConfig::withNodeMutationLock($cwd, static fn(): bool => true);
    echo json_encode(['recovered' => true], JSON_UNESCAPED_SLASHES);
    exit(0);
}
cmsHandleEditAction();
