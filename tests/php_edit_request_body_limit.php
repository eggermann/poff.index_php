<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/viewer/utils/core.php';

$maxBytes = max(0, (int) ($argv[1] ?? 4));
$raw = (string) ($argv[2] ?? '');
if ($raw === '--too-many-nodes') {
    $raw = '[' . str_repeat('0,', 99999) . '0]';
}
$decoded = cmsDecodeEditJsonBody($raw, $maxBytes);
if (isset($argv[3]) || isset($argv[4])) {
    echo json_encode([
        'tooComplex' => PoffJsonRequestLimit::exceedsStructureLimit(
            $raw,
            (int) ($argv[3] ?? PoffJsonRequestLimit::MAX_NODES),
            (int) ($argv[4] ?? PoffJsonRequestLimit::MAX_DEPTH)
        ),
        'decoded' => $decoded,
    ], JSON_UNESCAPED_SLASHES);
} else {
    echo json_encode($decoded, JSON_UNESCAPED_SLASHES);
}
