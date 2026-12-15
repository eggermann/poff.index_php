<?php
declare(strict_types=1);

require __DIR__ . '/../src/includes/Worktype.php';

$name = (string) ($argv[1] ?? '');
$package = Worktype::sharedLayoutPackage('work', $name);
echo json_encode([
    'template' => is_array($package) ? ($package['template'] ?? null) : null,
], JSON_UNESCAPED_SLASHES);
