<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/mcp/routes/prompt-template.php';

$rootDir = getenv('POFF_ENV_TEST_ROOT');
if (!is_string($rootDir) || $rootDir === '') {
    fwrite(STDERR, "Missing environment test root.\n");
    exit(1);
}

echo json_encode([
    'editor' => cmsLoadEnv($rootDir),
    'mcp' => mcpPromptLoadEnv($rootDir),
], JSON_UNESCAPED_SLASHES);
