<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require_once __DIR__ . '/../src/includes/auth.php';
require_once __DIR__ . '/../src/includes/edit-mode.php';
require_once __DIR__ . '/../src/includes/Markdown.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit/action/dispatch.php';

$_SERVER['REQUEST_METHOD'] = $argv[2] ?? 'POST';
$_SERVER['HTTP_SEC_FETCH_SITE'] = $argv[3] ?? 'same-origin';
register_shutdown_function(static function (): void {
    fwrite(STDERR, (string) (http_response_code() ?: 200));
});
cmsHandleMarkdownPreviewAction(realpath($argv[1]), stream_get_contents(STDIN));
