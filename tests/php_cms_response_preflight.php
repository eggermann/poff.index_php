<?php
declare(strict_types=1);

define('CMS_JSON_MAX_RESPONSE_BYTES', (int) ($argv[1] ?? 21));
require_once __DIR__ . '/../src/includes/viewer/utils/core.php';

register_shutdown_function(static function (): void {
    fwrite(STDERR, 'HTTP_STATUS=' . http_response_code());
});

$payload = match ($argv[2] ?? 'unicode') {
    'emoji' => ['x' => '💩'],
    'escaped' => ['x' => str_repeat("\x01", 8)],
    'nested' => ['a' => ['b' => 'x']],
    'invalid' => ['x' => "\xC3("],
    'large' => ['payload' => str_repeat('x', 58 * 1024 * 1024)],
    default => ['x' => 'é'],
};

cmsJsonResponse($payload);
