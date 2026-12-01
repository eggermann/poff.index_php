<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit/upload/core.php';

$target = (string) ($argv[1] ?? '');
$source = (string) ($argv[2] ?? '');
for ($index = 0; $index < 32; $index++) {
    $result = cmsStoreUploadEntries($target, [['name' => 'public.txt', 'tmp_name' => $source]]);
    if ($result['errors'] !== []) {
        throw new RuntimeException(implode('; ', $result['errors']));
    }
}
echo json_encode(['ok' => true]);
