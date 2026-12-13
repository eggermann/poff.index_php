<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit/upload.php';

$root = realpath((string) ($argv[1] ?? ''));
$target = realpath((string) ($argv[2] ?? ''));
$source = realpath((string) ($argv[3] ?? ''));
$name = (string) ($argv[4] ?? '');
$barrier = (string) ($argv[5] ?? '');
if (!is_string($root) || !is_dir($root) || !is_string($target) || !is_dir($target)
    || !is_string($source) || !is_file($source) || $name === '' || !is_dir($barrier)) {
    fwrite(STDERR, "Invalid concurrent upload fixture.\n");
    exit(2);
}

if (@file_put_contents($barrier . DIRECTORY_SEPARATOR . $name . '.ready', 'ready') === false) {
    fwrite(STDERR, "Could not reach upload barrier.\n");
    exit(3);
}
$deadline = microtime(true) + 10;
while (count(glob($barrier . DIRECTORY_SEPARATOR . '*.ready') ?: []) < 2) {
    if (microtime(true) >= $deadline) {
        fwrite(STDERR, "Concurrent upload barrier timed out.\n");
        exit(4);
    }
    usleep(10000);
}

$result = PoffConfig::withNodeMutationLock($root, static function () use ($target, $source, $name): array {
    usleep(100000);
    $stored = cmsStoreUploadEntries($target, [[
        'name' => $name,
        'tmp_name' => $source,
        'error' => UPLOAD_ERR_OK,
        'size' => (int) filesize($source),
        'type' => 'text/plain',
    ]]);
    if (($stored['stored'] ?? []) !== []) {
        $stored['config'] = PoffConfig::read($target);
    }
    return $stored;
});

echo json_encode($result, JSON_UNESCAPED_SLASHES);
