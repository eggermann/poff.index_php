<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/includes/auth.php';
require_once __DIR__ . '/../src/includes/Credentials.php';

$root = $argv[1];
$mode = $argv[2];
$store = dirname($root) . '/auth-state';
putenv('POFF_AUTH_STATE_DIR=' . $store);
putenv('POFF_TEST_AUTH_BYPASS=0');
$now = $mode === 'offline-restore' ? time() : 2000000000;
$clock = static function () use (&$now): int { return $now; };
$credentials = new PoffCredentials($root, $clock);
$checks = [];
$check = static function (string $name, bool $condition) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }
    $checks[] = $name;
};
$hash = password_hash('fixture-password', PASSWORD_DEFAULT);
if (!is_file($root . '/.poff-auth.php')) {
    file_put_contents($root . '/.poff-auth.php', "<?php return ['passwordHash' => '" . $hash . "'];\n");
}
if ($mode === 'issue') {
    $result = $credentials->issue('mcp');
    if ($result === null) throw new RuntimeException('Concurrent issue failed.');
    echo json_encode(['id' => $result['credential']['id']]);
    exit;
}
if ($mode === 'list') {
    echo json_encode($credentials->listing());
    exit;
}
$issued = $credentials->issue('editor', ['editor'], ['']);
$check('editor issued', is_array($issued));
$token = $issued['token'];
$id = $issued['credential']['id'];
$statePath = $store . '/' . hash('sha256', realpath($root)) . '/credentials.json';
if ($mode === 'identity') {
    $check('v2 entropy/shape', preg_match('/^poff_v2\.[a-f0-9]{32}\.[a-f0-9]{64}$/D', $token) === 1);
    $check('secret not stored', !str_contains(file_get_contents($statePath), $token) && !str_contains(file_get_contents($statePath), explode('.', $token)[2]));
    $check('valid editor', $credentials->validate($token, 'editor') !== null);
    $check('audience denied', $credentials->validate($token, 'mcp') === null);
    $other = dirname($root) . '/other'; mkdir($other);
    copy($root . '/.poff-auth.php', $other . '/.poff-auth.php');
    $check('cross Node denied', (new PoffCredentials($other, $clock))->validate($token, 'editor') === null);
    $check('unknown/malformed denied', $credentials->validate($token . 'x', 'editor') === null);
    $public = $credentials->listing();
    $check('listing omits secret material', !str_contains(json_encode($public), 'hash') && !str_contains(json_encode($public), 'passwordBinding'));
    $check('private directory', (fileperms(dirname($statePath)) & 0777) === 0700);
    $check('private state file', (fileperms($statePath) & 0777) === 0600);
} elseif ($mode === 'expiry') {
    $now += PoffCredentials::SESSION_IDLE - 1;
    $check('before idle bound', $credentials->validate($token, 'editor') !== null);
    $now++;
    $check('exact idle bound', $credentials->validate($token, 'editor') === null);
    $new = $credentials->issue('editor', ['editor'], ['']);
    for ($i = 0; $i < 24; $i++) {
        $now += 1799;
        $check('active touch ' . $i, $credentials->validate($new['token'], 'editor', true) !== null);
    }
    $now = $new['credential']['expiresAt'];
    $check('absolute expiry regardless activity', $credentials->validate($new['token'], 'editor', true) === null);
    $mcp = $credentials->issue('mcp', ['read'], [''], 10);
    $now += 9;
    $check('MCP before expiry', $credentials->validate($mcp['token'], 'mcp') !== null);
    $now++;
    $check('MCP exact expiry', $credentials->validate($mcp['token'], 'mcp') === null);
    $check('excessive TTL denied', $credentials->issue('mcp', ['read'], [''], PoffCredentials::MCP_MAX_TTL + 1) === null);
} elseif ($mode === 'revoke') {
    $other = $credentials->issue('editor', ['editor'], ['']);
    $check('revoke one', $credentials->revoke($id));
    $check('revoked token denied', $credentials->validate($token, 'editor') === null);
    $check('revoked session reference denied', $credentials->validateId($id, 'editor') === null);
    $check('independent token survives', $credentials->validate($other['token'], 'editor') !== null);
    $check('revoke all', $credentials->revokeAll());
    $check('all revoked', $credentials->validate($other['token'], 'editor') === null);
} elseif ($mode === 'rotation') {
    $mcp = $credentials->issue('mcp', ['read', 'convert'], ['works'], 5000);
    $rotated = $credentials->rotate($mcp['credential']['id'], 60, 5000);
    $check('new secret', $rotated['token'] !== $mcp['token']);
    $check('same scope', $rotated['credential']['paths'] === ['works'] && $rotated['credential']['scopes'] === ['read', 'convert']);
    $check('overlap old valid', $credentials->validate($mcp['token'], 'mcp') !== null);
    $check('new valid', $credentials->validate($rotated['token'], 'mcp') !== null);
    $now += 60;
    $check('overlap expires exactly', $credentials->validate($mcp['token'], 'mcp') === null);
    $check('new remains valid', $credentials->validate($rotated['token'], 'mcp') !== null);
} elseif ($mode === 'scope') {
    $check('default MCP read', $credentials->issue('mcp')['credential']['scopes'] === ['read']);
    $check('unknown scope denied', $credentials->issue('mcp', ['admin']) === null);
    $check('cross audience scope denied', $credentials->issue('editor', ['write']) === null);
    $check('invalid scope path denied', $credentials->issue('mcp', ['read'], ['../outside']) === null);
    $check('contained path', PoffCredentials::pathAllowed(['paths' => ['works']], 'works/note.txt'));
    $check('prefix sibling denied', !PoffCredentials::pathAllowed(['paths' => ['works']], 'works-else/note.txt'));
    $check('traversal denied', !PoffCredentials::pathAllowed(['paths' => ['']], 'works/../private'));
    $check('absolute path denied', !PoffCredentials::pathAllowed(['paths' => ['']], '/etc/passwd'));
} elseif ($mode === 'storage') {
    $bytes = file_get_contents($statePath);
    file_put_contents($statePath, '{broken');
    $check('corrupt state denies', $credentials->validate($token, 'editor') === null);
    $check('corrupt state never reset by issue', $credentials->issue('mcp') === null && file_get_contents($statePath) === '{broken');
    file_put_contents($statePath, $bytes); chmod($statePath, 0644);
    $check('public permissions deny', $credentials->validate($token, 'editor') === null);
    chmod($statePath, 0600); unlink($statePath);
    $check('missing state denies', $credentials->validate($token, 'editor') === null && !file_exists($statePath));
    $outside = dirname($root) . '/outside'; file_put_contents($outside, $bytes);chmod($outside, 0600);symlink($outside, $statePath);
    $check('state symlink denies', $credentials->validate($token, 'editor') === null && $credentials->issue('mcp') === null);
    unlink($statePath);file_put_contents($statePath, str_repeat('x', PoffCredentials::MAX_STATE_BYTES + 1));chmod($statePath, 0600);
    $check('oversized state denies', $credentials->validate($token, 'editor') === null);
    putenv('POFF_AUTH_STATE_DIR=' . $root . '/public-state');
    $check('Node public storage forbidden', $credentials->issue('mcp') === null && !file_exists($root . '/public-state'));
} elseif ($mode === 'offline-restore') {
    // Synthetic registry only. Keep all clients offline until the stale grants have been retired.
    $mcp = $credentials->issue('mcp');
    $host = $credentials->issue('host', ['moderate:' . str_repeat('a', 64)], ['gallery']);
    $check('audiences issued', is_array($mcp) && is_array($host));
    $check('session bound', $credentials->bindMcpSession($mcp['token'], 'pre-backup'));
    $snapshot = file_get_contents($statePath);
    $grants = ['editor' => $issued, 'mcp' => $mcp, 'host' => $host];
    foreach ($grants as $audience => $grant) {
        $check($audience . ' active at backup', $credentials->validate($grant['token'], $audience) !== null);
        $check($audience . ' revoked later', $credentials->revoke($grant['credential']['id']));
    }
    $check('snapshot restored offline', file_put_contents($statePath, $snapshot) === strlen($snapshot));
    $process = proc_open([PHP_BINARY, __DIR__ . '/../scripts/runtime/auth-credentials.php', $root, 'revoke-all'],
        [1 => ['pipe', 'w']], $pipes);
    $check('operator CLI started', is_resource($process));
    $result = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $check('operator CLI retired restored grants', proc_close($process) === 0 && trim($result) === 'true');
    $reopened = new PoffCredentials($root);
    $check('no credentials restored to service', $reopened->listing() === []);
    foreach ($grants as $audience => $grant) {
        $check($audience . ' still denied', $reopened->validate($grant['token'], $audience) === null);
    }
    $newMcp = $reopened->issue('mcp');
    $check('new MCP grant issued', is_array($newMcp) && $reopened->validate($newMcp['token'], 'mcp') !== null);
    $check('previous session not inherited', !$reopened->allowsMcpSession($newMcp['token'], 'pre-backup'));
    $check('new session can bind', $reopened->bindMcpSession($newMcp['token'], 'new-session'));
} elseif ($mode === 'interrupted-password') {
    $hash = password_hash('changed-before-state-publication', PASSWORD_DEFAULT);
    $changed = $credentials->changePassword(static function () use ($root, $hash, $statePath): bool {
        $written = cmsWriteAuthConfig($root . '/.poff-auth.php', $hash);
        rename(dirname($statePath), dirname($statePath) . '-interrupted');
        file_put_contents(dirname($statePath), 'interrupted directory publication');
        return $written;
    }, true);
    unlink(dirname($statePath));
    rename(dirname($statePath) . '-interrupted', dirname($statePath));
    $check('interrupted publication reported', $changed === null);
    $check('old bearer fails after password replacement', $credentials->validate($token, 'editor') === null);
    $check('old session fails after password replacement', $credentials->validateId($id, 'editor') === null);
    $check('new password retained', password_verify('changed-before-state-publication', cmsLoadAuthConfig($root)['passwordHash']));
    $check('new login can recover', $credentials->issue('editor', ['editor'], ['']) !== null);
} elseif ($mode === 'sessions') {
    $a = $credentials->issue('mcp'); $b = $credentials->issue('mcp');
    $check('session bind', $credentials->bindMcpSession($a['token'], 'session-a'));
    $check('own session allowed', $credentials->allowsMcpSession($a['token'], 'session-a'));
    $check('cross credential session denied', !$credentials->allowsMcpSession($b['token'], 'session-a'));
    $check('session ownership immutable', !$credentials->bindMcpSession($b['token'], 'session-a'));
    $check('oversized session denied', !$credentials->bindMcpSession($a['token'], str_repeat('x', 257)));
    $state = json_decode(file_get_contents($statePath), true);
    $entry = ['credentialId' => $a['credential']['id'], 'expiresAt' => $a['credential']['expiresAt']];
    $state['mcpSessions'] = [];
    for ($i = 0; $i < PoffCredentials::MAX_MCP_SESSIONS; $i++) $state['mcpSessions'][hash('sha256', 'fixture-session-' . $i)] = $entry;
    file_put_contents($statePath, json_encode($state));
    $check('session cap exact', $credentials->bindMcpSession($a['token'], 'fixture-session-0'));
    $check('session cap overflow', !$credentials->bindMcpSession($a['token'], 'overflow-session'));
    $credentials->revoke($a['credential']['id']);
    $check('revoked sessions deny', !$credentials->allowsMcpSession($a['token'], 'fixture-session-0'));
    $check('expired bindings reclaimed', $credentials->bindMcpSession($b['token'], 'new-session'));
} elseif ($mode === 'capacity') {
    $state = json_decode(file_get_contents($statePath), true);
    $entry = $state['credentials'][$id];
    for ($i = 0; $i < PoffCredentials::MAX_CREDENTIALS - 1; $i++) {
        $next = str_pad(dechex($i), 32, '0', STR_PAD_LEFT);$copy = $entry;$copy['id'] = $next;$state['credentials'][$next] = $copy;
    }
    file_put_contents($statePath, json_encode($state));
    $check('full capacity bounded', count($credentials->listing()) === PoffCredentials::MAX_CREDENTIALS && $credentials->issue('mcp') === null);
    $check('revocation frees capacity', $credentials->revoke($id) && $credentials->issue('mcp') !== null);
} elseif (in_array($mode, ['login-race-v2', 'login-race-legacy'], true)) {
    // Execute the actual login helper with a deterministic password replacement
    // immediately after initial verification, before credential publication.
    $function = new ReflectionFunction('cmsAttemptEditorLogin');
    $lines = file($function->getFileName());
    $source = implode('', array_slice($lines, $function->getStartLine() - 1, $function->getEndLine() - $function->getStartLine() + 1));
    $source = str_replace('function cmsAttemptEditorLogin(', 'function credentialRaceLogin(', $source);
    $replacement = <<<'PHP'
    cmsWriteAuthConfig($rootDir . '/.poff-auth.php', password_hash('changed-during-login', PASSWORD_DEFAULT));
    cmsAuthStartSession();
PHP;
    $source = str_replace('    cmsAuthStartSession();', $replacement, $source);
    eval($source);
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $accepted = credentialRaceLogin($root, 'fixture-password', $mode === 'login-race-v2');
    $check('stale verified password cannot complete login', !$accepted);
    $check('stale login cannot restore editor authority', !cmsIsEditorAuthenticated($root));
    $check('replacement password persisted', password_verify('changed-during-login', cmsLoadAuthConfig($root)['passwordHash']));
} elseif ($mode === 'password') {
    $mcp = $credentials->issue('mcp');
    $nextHash = password_hash('new-password', PASSWORD_DEFAULT);
    $changed = $credentials->changePassword(static function () use ($root, $nextHash): bool {
        return cmsWriteAuthConfig($root . '/.poff-auth.php', $nextHash);
    }, true);
    $check('new password issues current credential', is_array($changed));
    $check('old editor revoked', $credentials->validate($token, 'editor') === null);
    $check('old MCP revoked', $credentials->validate($mcp['token'], 'mcp') === null);
    $check('new editor accepted', $credentials->validate($changed['token'], 'editor') !== null);
}
echo json_encode(['checks' => $checks]);
