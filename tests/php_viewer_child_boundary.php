<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit.php';

[, $cwdArg, $action, $relativePath, $payloadArg, $capturePath] = $argv + array_fill(0, 6, '');
$cwd = realpath($cwdArg);
if ($cwd === false || !is_dir($cwd)) {
    fwrite(STDERR, "Invalid cwd\n");
    exit(1);
}

// Every outbound HTTP path is stubbed; any call is recorded and answered locally.
$record = static function (string $kind, string $url) use ($capturePath): void {
    file_put_contents($capturePath, json_encode(['kind' => $kind, 'url' => $url]) . "\n", FILE_APPEND);
};
$ok = ['ok' => true, 'status' => 200, 'statusLine' => 'HTTP/1.1 200 OK', 'body' => json_encode(['data' => [['id' => 'stub-model']]])];
$GLOBALS['__poff_prompt_http_get'] = static function (string $url) use ($record, $ok): array {
    $record('get', $url);
    return $ok;
};
$GLOBALS['__poff_prompt_http_post'] = static function (string $url) use ($record): array {
    $record('post', $url);
    $template = json_encode(['template' => '<section>{{title}}</section>']);
    return ['ok' => true, 'status' => 200, 'statusLine' => 'HTTP/1.1 200 OK', 'body' => json_encode(['choices' => [['message' => ['content' => $template]]]])];
};
$GLOBALS['__poff_public_http_get'] = static function (string $url) use ($record, $ok): array {
    $record('public-get', $url);
    return $ok;
};

$payload = json_decode($payloadArg, true);
$_GET = ['edit' => $action] + ($relativePath !== '' ? ['path' => $relativePath] : []);
$_POST = is_array($payload) ? $payload : [];
$_SERVER['REQUEST_METHOD'] = 'POST';

chdir($cwd);
ob_start(static fn (string $body): string => json_encode(['status' => http_response_code() ?: 200, 'body' => json_decode($body, true)]));
cmsHandleEditAction();
