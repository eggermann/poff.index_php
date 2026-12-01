<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/auth.php';

putenv('POFF_TEST_AUTH_BYPASS=0');
$root = (string) ($argv[1] ?? '');
$mode = (string) ($argv[2] ?? '');
$_SERVER['SCRIPT_NAME'] = '/node/index.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$config = cmsLoadAuthConfig($root);
$token = cmsEditorAuthToken($root, (string) ($config['passwordHash'] ?? ''));
$_SERVER['HTTP_X_POFF_EDITOR_AUTH'] = $token;
$_COOKIE[cmsAuthCookieName()] = cmsAuthCookieEncode([cmsAuthSessionKey($root) => $token]);

if ($mode === 'next-request') {
    echo json_encode(['legacyTokenStillValid' => cmsIsEditorAuthenticated($root)]);
    exit;
}

$before = cmsIsEditorAuthenticated($root);
cmsSetEditorAuthenticated($root, false);
$view = cmsBuildEditorAuthView($root);
$grantRestored = array_key_exists(cmsAuthSessionKey($root), $_SESSION['poff_can_edit_roots'] ?? []);
$directRestore = cmsRestoreEditorAuthFromToken($root, $token);
$login = cmsAttemptEditorLogin($root, 'test-only-password');
echo json_encode([
    'before' => $before,
    'afterLogout' => $view['authenticated'],
    'canEditAfterLogout' => $view['canEdit'],
    'grantRestored' => $grantRestored,
    'directRestore' => $directRestore,
    'explicitLogin' => $login,
    'afterExplicitLogin' => cmsIsEditorAuthenticated($root),
]);
