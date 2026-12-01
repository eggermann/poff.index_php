<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/mcp/helpers.php';

$root = $argv[1] ?? '';
$mode = $argv[2] ?? 'missing';
$resolvedRoot = realpath($root);
if (!is_string($resolvedRoot) || !is_dir($resolvedRoot)) {
    fwrite(STDERR, "Invalid Node root.\n");
    exit(1);
}

$passwordHash = password_hash('mcp-test-password', PASSWORD_DEFAULT);
if (!is_string($passwordHash)) {
    fwrite(STDERR, "Could not create auth fixture.\n");
    exit(1);
}
file_put_contents(
    $resolvedRoot . DIRECTORY_SEPARATOR . '.poff-auth.php',
    "<?php return ['passwordHash' => '" . addslashes($passwordHash) . "'];\n"
);
$validToken = cmsEditorAuthToken($resolvedRoot, $passwordHash);
if ($mode === 'valid') {
    putenv('POFF_MCP_EDITOR_AUTH_TOKEN=' . $validToken);
} elseif ($mode === 'invalid') {
    putenv('POFF_MCP_EDITOR_AUTH_TOKEN=invalid-token');
} else {
    putenv('POFF_MCP_EDITOR_AUTH_TOKEN');
}

$sessionDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-mcp-auth-' . bin2hex(random_bytes(8));
mkdir($sessionDirectory, 0700);
session_save_path($sessionDirectory);
session_id(bin2hex(random_bytes(16)));
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['HTTPS'] = 'on';
$_SERVER['HTTP_ORIGIN'] = 'https://localhost';

$tokenApplied = mcpApplyEditorAuthTokenFromEnvironment();
$access = mcpEditorAccessState($resolvedRoot);
$otherNode = dirname($resolvedRoot) . DIRECTORY_SEPARATOR . basename($resolvedRoot) . '-other';
if (!is_dir($otherNode)) {
    mkdir($otherNode, 0700);
}
file_put_contents(
    $otherNode . DIRECTORY_SEPARATOR . '.poff-auth.php',
    "<?php return ['passwordHash' => '" . addslashes($passwordHash) . "'];\n"
);
$otherNodeAccess = mcpEditorAccessState($otherNode);
session_write_close();
foreach (glob($sessionDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $sessionFile) {
    @unlink($sessionFile);
}
@rmdir($sessionDirectory);
echo json_encode([
    'tokenApplied' => $tokenApplied,
    'allowed' => $access['allowed'],
    'otherNodeAllowed' => $otherNodeAccess['allowed'],
], JSON_UNESCAPED_SLASHES);
