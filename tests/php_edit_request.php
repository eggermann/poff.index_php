<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit.php';

$cwdArg = $argv[1] ?? '';
$action = $argv[2] ?? '';
$relativePath = $argv[3] ?? '';
$payloadArg = $argv[4] ?? '{}';
$sessionId = $argv[5] ?? '';

$cwd = realpath($cwdArg);
if ($cwd === false || !is_dir($cwd)) {
    fwrite(STDERR, "Invalid cwd: {$cwdArg}\n");
    exit(1);
}

$payload = json_decode($payloadArg, true);
if (!is_array($payload)) {
    $payload = [];
}

if (($sessionPath = getenv('POFF_TEST_SESSION_PATH')) !== false && $sessionPath !== '') session_save_path($sessionPath);
if (isset($payload['_authToken'])) { $_SERVER['HTTP_X_POFF_EDITOR_AUTH'] = (string) $payload['_authToken']; unset($payload['_authToken']); }
if (isset($payload['_authCookie'])) { $_COOKIE['poff_editor_auth'] = (string) $payload['_authCookie']; unset($payload['_authCookie']); }
$queryToken = $payload['_queryAuthToken'] ?? null; unset($payload['_queryAuthToken']);
$uploadedFiles = $payload['_files'] ?? null; unset($payload['_files']);
if (is_array($uploadedFiles)) $_FILES['files'] = $uploadedFiles;
if (array_key_exists('_contentLength', $payload)) {
    $_SERVER['CONTENT_LENGTH'] = (string) $payload['_contentLength'];
    unset($payload['_contentLength']);
}
if (array_key_exists('_contentType', $payload)) {
    $_SERVER['CONTENT_TYPE'] = (string) $payload['_contentType'];
    unset($payload['_contentType']);
}

foreach (['_origin' => 'HTTP_ORIGIN', '_fetchSite' => 'HTTP_SEC_FETCH_SITE', '_host' => 'HTTP_HOST', '_scheme' => 'REQUEST_SCHEME', '_https' => 'HTTPS'] as $payloadKey => $serverKey) {
    if (!array_key_exists($payloadKey, $payload)) {
        continue;
    }
    $_SERVER[$serverKey] = (string) $payload[$payloadKey];
    unset($payload[$payloadKey]);
}

if ($sessionId !== '') {
    session_id($sessionId);
}

$_GET = ['edit' => $action];
if ($queryToken !== null) $_GET['authToken'] = $queryToken;
if ($relativePath !== '') {
    $_GET['path'] = $relativePath;
}
$_POST = $payload;
$_SERVER['REQUEST_METHOD'] = strtoupper((string) ($payload['_method'] ?? 'POST'));
unset($_POST['_method']);

chdir($cwd);
cmsHandleEditAction();
