<?php
declare(strict_types=1);

define('CMS_JSON_MAX_RESPONSE_BYTES', 32);
require_once __DIR__ . '/../src/includes/viewer/utils/core.php';

register_shutdown_function(static function (): void {
    fwrite(STDERR, 'HTTP_STATUS=' . http_response_code());
});

cmsJsonResponse(['payload' => str_repeat('x', 32)]);
