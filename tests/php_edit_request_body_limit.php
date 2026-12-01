<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/viewer/utils/core.php';

$maxBytes = max(0, (int) ($argv[1] ?? 4));
$raw = (string) ($argv[2] ?? '');
echo json_encode(cmsDecodeEditJsonBody($raw, $maxBytes), JSON_UNESCAPED_SLASHES);
