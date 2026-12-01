<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/auth.php';

putenv('POFF_TEST_AUTH_BYPASS=1');
echo json_encode([
    'cli' => cmsAuthBypassSapiAllowed('cli'),
    'cliServer' => cmsAuthBypassSapiAllowed('cli-server'),
    'fpm' => cmsAuthBypassSapiAllowed('fpm-fcgi'),
    'default' => cmsAuthBypassEnabled(),
]);
