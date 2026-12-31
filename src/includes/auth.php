<?php

require_once __DIR__ . '/Credentials.php';

// Set query privacy headers before a viewer can emit HTML/resources. This does
// not accept the URL credential; policy and token validation still run below.
if (array_key_exists('authToken', $_GET) && !headers_sent()) {
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
}

function cmsAuthConfigCandidates(string $rootDir): array
{
    $root = rtrim($rootDir, DIRECTORY_SEPARATOR);
    return [
        $root . DIRECTORY_SEPARATOR . '.poff-auth.php',
        $root . DIRECTORY_SEPARATOR . 'auth.config.php',
    ];
}

function cmsAuthSessionKey(string $rootDir): string
{
    $resolved = realpath($rootDir);
    if (!is_string($resolved) || $resolved === '') {
        $resolved = $rootDir;
    }

    return sha1($resolved);
}

function cmsAuthCookieName(): string
{
    return 'poff_editor_auth';
}

function cmsAuthCookiePath(): string
{
    $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/'));
    $directory = trim((string) dirname($scriptName), '/');
    if ($directory === '' || $directory === '.') {
        return '/';
    }

    return '/' . $directory . '/';
}

function cmsAuthCookieEncode(array $entries): string
{
    $json = json_encode($entries, JSON_UNESCAPED_SLASHES);
    if (!is_string($json) || $json === '') {
        return '';
    }

    return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
}

function cmsAuthCookieDecode(string $value): array
{
    $raw = trim($value);
    if ($raw === '' || strlen($raw) > 16384) {
        return [];
    }

    $decoded = base64_decode(strtr($raw, '-_', '+/'), true);
    if (!is_string($decoded) || $decoded === '') {
        return [];
    }

    $parsed = json_decode($decoded, true, 4);
    if (!is_array($parsed) || count($parsed) > 128) {
        return [];
    }
    return array_filter($parsed, static fn($token, $key): bool => is_string($key)
        && preg_match('/^[a-f0-9]{40}$/D', $key) === 1 && is_string($token) && strlen($token) <= 256, ARRAY_FILTER_USE_BOTH);
}

function cmsEditorAuthToken(string $rootDir, string $passwordHash): string
{
    $rootKey = cmsAuthSessionKey($rootDir);
    return hash_hmac('sha256', $rootKey . '|' . $passwordHash, $passwordHash);
}

function cmsAuthCookieToken(string $rootDir, string $passwordHash): string
{
    return cmsEditorAuthToken($rootDir, $passwordHash);
}

function cmsEditorAuthHeaderToken(): string
{
    $header = is_string($_SERVER['HTTP_X_POFF_EDITOR_AUTH'] ?? null) ? trim($_SERVER['HTTP_X_POFF_EDITOR_AUTH']) : '';
    if ($header !== '') {
        return $header;
    }
    $query = is_string($_GET['authToken'] ?? null) ? trim($_GET['authToken']) : '';
    // Versioned credentials never enter the URL compatibility channel.
    if (cmsLegacyUrlAuthAllowed() && $query !== '' && !PoffCredentials::isVersioned($query)) {
        if (!headers_sent()) {
            header('Warning: 299 PageOff "URL authentication is deprecated; use X-Poff-Editor-Auth."');
            header('Referrer-Policy: no-referrer');
            header('Cache-Control: no-store');
        }
        return $query;
    }
    return '';
}

function cmsLegacyTokenAuthAllowed(): bool
{
    return getenv('POFF_AUTH_ALLOW_LEGACY_TOKENS') !== '0';
}

function cmsLegacyUrlAuthAllowed(): bool
{
    return cmsLegacyTokenAuthAllowed() && getenv('POFF_AUTH_ALLOW_LEGACY_URL') !== '0';
}

function cmsCurrentEditorToken(string $rootDir, ?string $token = null): string
{
    static $issued = [];
    $key = cmsAuthSessionKey($rootDir);
    if ($token !== null) {
        $issued[$key] = $token;
    }
    return $issued[$key] ?? '';
}

function cmsEditorCredentialStore(string $rootDir): PoffCredentials
{
    return new PoffCredentials($rootDir);
}

function cmsRequestOriginAuthority(string $host, int $port, string $scheme): ?array
{
    $host = strtolower(rtrim(trim($host), '.'));
    if ($host === '' || preg_match('/[\x00-\x20]/', $host) || strpbrk($host, "/\\\\?#@") !== false) {
        return null;
    }

    $port = $port > 0 ? $port : ($scheme === 'https' ? 443 : 80);
    if ($port > 65535) {
        return null;
    }

    return [$host, $port];
}

function cmsRequestScheme(): string
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return 'https';
    }

    $requestScheme = strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? ''));
    if (in_array($requestScheme, ['http', 'https'], true)) {
        return $requestScheme;
    }

    $serverPort = (int) ($_SERVER['SERVER_PORT'] ?? 0);
    return $serverPort === 443 ? 'https' : ($serverPort === 80 ? 'http' : '');
}

function cmsRequestIsSecure(): bool
{
    return cmsRequestScheme() === 'https';
}

function cmsEditorAuthSessionGrant(string $rootDir): ?string
{
    $config = cmsLoadAuthConfig($rootDir);
    $hash = (string) ($config['passwordHash'] ?? '');
    return $hash !== '' ? cmsEditorAuthToken($rootDir, $hash) : null;
}

function cmsRequestOriginIsAllowed(): bool
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return true;
    }

    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin === '') {
        $fetchSite = strtolower(trim((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
        return !in_array($fetchSite, ['cross-site', 'same-site'], true);
    }

    $originParts = parse_url($origin);
    if (!is_array($originParts)
        || !in_array(strtolower((string) ($originParts['scheme'] ?? '')), ['http', 'https'], true)
        || !isset($originParts['host'])
        || isset($originParts['user'])
        || isset($originParts['pass'])
        || isset($originParts['query'])
        || isset($originParts['fragment'])
        || (isset($originParts['path']) && !in_array($originParts['path'], ['', '/'], true))) {
        return false;
    }
    if (array_key_exists('port', $originParts) && ((int) $originParts['port'] < 1 || (int) $originParts['port'] > 65535)) {
        return false;
    }

    $scheme = strtolower((string) $originParts['scheme']);
    $requestScheme = cmsRequestScheme();

    if ($requestScheme === '' || $scheme !== $requestScheme) {
        return false;
    }

    $requestHost = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));
    if ($requestHost === '' || preg_match('/[\x00-\x20]/', $requestHost) || strpbrk($requestHost, "/\\\\?#@") !== false) {
        return false;
    }
    $requestParts = parse_url('http://' . $requestHost);
    if (!is_array($requestParts) || !isset($requestParts['host'])
        || isset($requestParts['user']) || isset($requestParts['pass'])
        || isset($requestParts['path']) || isset($requestParts['query']) || isset($requestParts['fragment'])) {
        return false;
    }
    if (array_key_exists('port', $requestParts) && ((int) $requestParts['port'] < 1 || (int) $requestParts['port'] > 65535)) {
        return false;
    }

    $requestAuthority = cmsRequestOriginAuthority(
        (string) $requestParts['host'],
        (int) ($requestParts['port'] ?? 0),
        $requestScheme
    );
    $originAuthority = cmsRequestOriginAuthority(
        (string) $originParts['host'],
        (int) ($originParts['port'] ?? 0),
        $scheme
    );

    return $requestAuthority !== null && $originAuthority !== null && $requestAuthority === $originAuthority;
}

function cmsRestoreEditorAuthFromToken(string $rootDir, string $token): bool
{
    if ($token === '' || cmsAuthBypassEnabled() || cmsEditorLoggedOutInRequest($rootDir)) {
        return false;
    }
    $expected = cmsEditorAuthSessionGrant($rootDir);
    if (!is_string($expected)) {
        return false;
    }
    $credential = null;
    if (PoffCredentials::isVersioned($token)) {
        $credential = cmsEditorCredentialStore($rootDir)->validate($token, 'editor', true);
        if ($credential === null) {
            return false;
        }
    } elseif (!cmsLegacyTokenAuthAllowed() || !hash_equals($expected, $token)) {
        return false;
    }
    cmsAuthStartSession();
    if (session_status() === PHP_SESSION_ACTIVE) {
        $rootKey = cmsAuthSessionKey($rootDir);
        $_SESSION['poff_can_edit_roots'][$rootKey] = $credential === null ? $expected
            : ['credentialId' => $credential['id'], 'password' => $expected];
        $_SESSION['poff_auth_times'][$rootKey] = [
            'issuedAt' => $credential['issuedAt'] ?? time(),
            'lastSeen' => time(),
            'expiresAt' => $credential['expiresAt'] ?? (time() + PoffCredentials::EDITOR_TTL),
        ];
    }
    return true;
}

function cmsAuthCookieEntries(): array
{
    return cmsAuthCookieDecode((string) ($_COOKIE[cmsAuthCookieName()] ?? ''));
}

function cmsPersistEditorAuthCookie(string $rootDir, bool $allowed): void
{
    if (cmsAuthBypassEnabled() || headers_sent()) {
        return;
    }

    $cookieName = cmsAuthCookieName();
    $cookiePath = cmsAuthCookiePath();
    $entries = cmsAuthCookieEntries();
    $rootKey = cmsAuthSessionKey($rootDir);

    if ($allowed) {
        $config = cmsLoadAuthConfig($rootDir);
        $hash = (string) ($config['passwordHash'] ?? '');
        if ($hash === '') {
            return;
        }

        $entries[$rootKey] = cmsCurrentEditorToken($rootDir) ?: cmsAuthCookieToken($rootDir, $hash);
    } else {
        unset($entries[$rootKey]);
    }

    if ($entries === []) {
        header(sprintf(
            'Set-Cookie: %s=; Expires=%s; Max-Age=0; Path=%s; %sHttpOnly; SameSite=Strict',
            $cookieName,
            gmdate('D, d M Y H:i:s T', time() - 3600),
            $cookiePath,
            cmsRequestIsSecure() ? 'Secure; ' : ''
        ), false);
        return;
    }

    $encoded = cmsAuthCookieEncode($entries);
    if ($encoded === '') {
        return;
    }

    header(sprintf(
        'Set-Cookie: %s=%s; Path=%s; %sHttpOnly; SameSite=Strict',
        $cookieName,
        $encoded,
        $cookiePath,
        cmsRequestIsSecure() ? 'Secure; ' : ''
    ), false);
}

function cmsRestoreEditorAuthFromCookie(string $rootDir): bool
{
    if (cmsAuthBypassEnabled()) {
        return true;
    }

    $entries = cmsAuthCookieEntries();
    if ($entries === []) {
        return false;
    }

    $config = cmsLoadAuthConfig($rootDir);
    $hash = (string) ($config['passwordHash'] ?? '');
    if ($hash === '') {
        return false;
    }

    $rootKey = cmsAuthSessionKey($rootDir);
    $cookieValue = (string) ($entries[$rootKey] ?? '');
    if ($cookieValue === '') {
        return false;
    }

    return cmsRestoreEditorAuthFromToken($rootDir, $cookieValue);
}

function cmsRestoreEditorAuthFromHeader(string $rootDir): bool
{
    return cmsRestoreEditorAuthFromToken($rootDir, cmsEditorAuthHeaderToken());
}

function cmsAuthBypassSapiAllowed(string $sapi): bool
{
    return $sapi === 'cli';
}

function cmsAuthBypassEnabled(): bool
{
    if (!cmsAuthBypassSapiAllowed(PHP_SAPI)) {
        return false;
    }
    $flag = getenv('POFF_TEST_AUTH_BYPASS');
    return is_string($flag) && in_array(strtolower(trim($flag)), ['1', 'true', 'yes', 'on'], true);
}

function cmsAuthStartSession(): void
{
    if (cmsAuthBypassEnabled() || session_status() === PHP_SESSION_ACTIVE || headers_sent()) {
        return;
    }

    session_start([
        'use_strict_mode' => true,
        'use_only_cookies' => true,
        'use_trans_sid' => false,
        'cookie_httponly' => true,
        'cookie_samesite' => 'Strict',
        'cookie_secure' => cmsRequestIsSecure(),
    ]);
}

function cmsLoadAuthConfig(string $rootDir): array
{
    foreach (cmsAuthConfigCandidates($rootDir) as $candidate) {
        if (is_link($candidate) || !is_file($candidate)) {
            continue;
        }

        $loaded = require $candidate;
        $hash = '';

        if (is_string($loaded)) {
            $hash = trim($loaded);
        } elseif (is_array($loaded)) {
            $hash = trim((string) ($loaded['passwordHash'] ?? $loaded['password_hash'] ?? $loaded['hash'] ?? ''));
        }

        return [
            'configured' => $hash !== '',
            'passwordHash' => $hash,
            'path' => $candidate,
        ];
    }

    return [
        'configured' => false,
        'passwordHash' => '',
        'path' => null,
    ];
}

function cmsWriteAuthConfig(string $path, string $hash): bool
{
    if ($path === '' || $hash === '' || is_link($path)) {
        return false;
    }

    $directory = dirname($path);
    if (!is_dir($directory)) {
        return false;
    }
    $temporaryPath = @tempnam($directory, '.poff-auth-');
    if (!is_string($temporaryPath) || $temporaryPath === '') {
        return false;
    }

    $contents = cmsAuthConfigContents($hash);
    $written = @file_put_contents($temporaryPath, $contents, LOCK_EX);
    $ok = $written === strlen($contents)
        && @chmod($temporaryPath, 0600)
        && @rename($temporaryPath, $path);
    if (!$ok) {
        @unlink($temporaryPath);
    } else {
        clearstatcache(true, $path);
        if (function_exists('opcache_invalidate')) @opcache_invalidate($path, true);
    }

    return $ok;
}

function cmsAuthConfigContents(string $hash): string
{
    return '<' . "?php\n\nreturn [\n    'passwordHash' => '" . addslashes($hash) . "',\n];\n";
}

function cmsAuthLoginThrottleFile(string $rootDir): ?string
{
    $uid = function_exists('posix_geteuid') ? (string) posix_geteuid() : 'shared';
    $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
        . DIRECTORY_SEPARATOR . 'pageoff-auth-throttle-' . $uid;

    if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
        return null;
    }

    $directoryStat = @lstat($directory);
    if (!is_array($directoryStat) || (($directoryStat['mode'] & 0170000) !== 0040000)) {
        return null;
    }
    if (function_exists('posix_geteuid') && (int) ($directoryStat['uid'] ?? -1) !== posix_geteuid()) {
        return null;
    }
    if (!@chmod($directory, 0700)) {
        return null;
    }
    $permissions = @fileperms($directory);
    if (!is_int($permissions) || ($permissions & 0077) !== 0) {
        return null;
    }

    return $directory . DIRECTORY_SEPARATOR . cmsAuthSessionKey($rootDir) . '.json';
}

// Return seconds until the next permitted attempt, zero when allowed, or
// null on a storage error. Status checks never reserve or renew an attempt.
function cmsAuthLoginThrottle(string $rootDir, string $clientAddress, string $operation): ?int
{
    if (!in_array($operation, ['attempt', 'status', 'reset'], true)) {
        return null;
    }
    $maximumStateBytes = 1_048_576;
    $path = cmsAuthLoginThrottleFile($rootDir);
    if (!is_string($path)) {
        return null;
    }

    $existingStat = @lstat($path);
    if (is_array($existingStat) && (($existingStat['mode'] & 0170000) !== 0100000)) {
        return null;
    }

    $readOnly = $operation === 'status';
    if ($readOnly && $existingStat === false) {
        return 0;
    }
    $handle = @fopen($path, $readOnly ? 'r' : 'c+');
    if (!is_resource($handle)) {
        return null;
    }
    if (!$readOnly) {
        @chmod($path, 0600);
    }
    $fileStat = @fstat($handle);
    if (!is_array($fileStat) || (($fileStat['mode'] & 0170000) !== 0100000)) {
        fclose($handle);
        return null;
    }
    if (function_exists('posix_geteuid') && (int) ($fileStat['uid'] ?? -1) !== posix_geteuid()) {
        fclose($handle);
        return null;
    }
    if ((int) ($fileStat['size'] ?? 0) > $maximumStateBytes) {
        fclose($handle);
        return null;
    }

    if (!flock($handle, $readOnly ? LOCK_SH : LOCK_EX)) {
        fclose($handle);
        return null;
    }

    rewind($handle);
    $raw = stream_get_contents($handle, $maximumStateBytes + 1);
    if (!is_string($raw) || strlen($raw) > $maximumStateBytes) {
        flock($handle, LOCK_UN);
        fclose($handle);
        return null;
    }
    $state = [];
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return null;
        }
        $state = $decoded;
    }

    $now = time();
    $windowSeconds = 900;
    foreach ($state as $key => $entry) {
        $updatedAt = is_array($entry) ? (int) ($entry['updatedAt'] ?? 0) : 0;
        if ($updatedAt <= 0 || $updatedAt <= $now - $windowSeconds) {
            unset($state[$key]);
        }
    }

    $addressKey = hash('sha256', trim($clientAddress) !== '' ? trim($clientAddress) : 'unknown');
    $entry = is_array($state[$addressKey] ?? null) ? $state[$addressKey] : ['attempts' => 0];
    $attempts = max(0, (int) ($entry['attempts'] ?? 0));

    if ($operation === 'reset') {
        unset($state[$addressKey]);
    } else {
        $retryAfter = 0;
        if ($attempts >= 5) {
            $retryAfter = (int) $entry['updatedAt'] + $windowSeconds - $now;
        } elseif (!isset($state[$addressKey]) && count($state) >= 4096) {
            $retryAfter = (int) min(array_column($state, 'updatedAt')) + $windowSeconds - $now;
        }
        if ($readOnly || $retryAfter > 0) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return $retryAfter;
        }
        $state[$addressKey] = ['attempts' => $attempts + 1, 'updatedAt' => $now];
    }

    $encoded = json_encode($state, JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded) || !ftruncate($handle, 0)) {
        flock($handle, LOCK_UN);
        fclose($handle);
        return null;
    }
    rewind($handle);
    $written = fwrite($handle, $encoded);
    $flushed = fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);

    return $written === strlen($encoded) && $flushed ? 0 : null;
}

function cmsEditorLoggedOutInRequest(string $rootDir, ?bool $loggedOut = null): bool
{
    static $roots = [];
    $rootKey = cmsAuthSessionKey($rootDir);
    if ($loggedOut !== null) {
        $roots[$rootKey] = $loggedOut;
    }
    return $roots[$rootKey] ?? false;
}

function cmsIsEditorAuthenticated(string $rootDir): bool
{
    if (cmsAuthBypassEnabled()) {
        return true;
    }
    if (cmsEditorLoggedOutInRequest($rootDir)) {
        return false;
    }
    cmsAuthStartSession();
    $rootKey = cmsAuthSessionKey($rootDir);
    // A verified login/password change has just replaced this request's old
    // bearer. Its response must describe the newly issued credential.
    $issued = cmsCurrentEditorToken($rootDir);
    if (PoffCredentials::isVersioned($issued)) {
        return cmsRestoreEditorAuthFromToken($rootDir, $issued);
    }
    $header = cmsEditorAuthHeaderToken();
    $cookie = (string) (cmsAuthCookieEntries()[$rootKey] ?? '');
    // Explicit v2 credentials are checked even when an old PHP session exists.
    // A revoked/expired/wrong-Node bearer must not fall through to that session.
    if (PoffCredentials::isVersioned($header)) {
        return cmsRestoreEditorAuthFromToken($rootDir, $header);
    }
    if ($header === '' && PoffCredentials::isVersioned($cookie)) {
        return cmsRestoreEditorAuthFromToken($rootDir, $cookie);
    }
    $stored = $_SESSION['poff_can_edit_roots'][$rootKey] ?? null;
    $expected = cmsEditorAuthSessionGrant($rootDir);
    $times = $_SESSION['poff_auth_times'][$rootKey] ?? null;
    $timeValid = is_array($times) && is_int($times['issuedAt'] ?? null) && is_int($times['lastSeen'] ?? null)
        && is_int($times['expiresAt'] ?? null) && $times['issuedAt'] <= time()
        && time() < $times['expiresAt'] && time() < $times['lastSeen'] + PoffCredentials::SESSION_IDLE;
    if (is_array($stored) && is_string($expected) && hash_equals($expected, (string) ($stored['password'] ?? ''))
        && $timeValid && cmsEditorCredentialStore($rootDir)->validateId((string) ($stored['credentialId'] ?? ''), 'editor', true) !== null) {
        $_SESSION['poff_auth_times'][$rootKey]['lastSeen'] = time();
        return true;
    }
    if (is_string($stored) && is_string($expected) && cmsLegacyTokenAuthAllowed() && hash_equals($expected, $stored)) {
        if ($times === null) {
            // One-time migration of a pre-upgrade session. Legacy bearer/cookie
            // restoration is still explicitly controlled by operator policy.
            $_SESSION['poff_auth_times'][$rootKey] = ['issuedAt' => time(), 'lastSeen' => time(), 'expiresAt' => time() + PoffCredentials::EDITOR_TTL];
            return true;
        }
        if ($timeValid) {
            $_SESSION['poff_auth_times'][$rootKey]['lastSeen'] = time();
            return true;
        }
    }
    unset($_SESSION['poff_can_edit_roots'][$rootKey], $_SESSION['poff_auth_times'][$rootKey]);
    return cmsRestoreEditorAuthFromHeader($rootDir) || cmsRestoreEditorAuthFromCookie($rootDir);
}

function cmsSetEditorAuthenticated(string $rootDir, bool $allowed): void
{
    if (cmsAuthBypassEnabled()) {
        return;
    }
    cmsAuthStartSession();
    $rootKey = cmsAuthSessionKey($rootDir);
    if (!$allowed) {
        cmsRevokeCurrentEditorCredentials($rootDir);
    }
    cmsEditorLoggedOutInRequest($rootDir, !$allowed);
    if ($allowed) {
        $issued = cmsCurrentEditorToken($rootDir);
        // A legacy login must retain the hash it actually verified, too.
        $grant = $issued !== '' && !PoffCredentials::isVersioned($issued)
            ? $issued : cmsEditorAuthSessionGrant($rootDir);
        if (is_string($grant)) {
            $_SESSION['poff_can_edit_roots'][$rootKey] = $grant;
            $_SESSION['poff_auth_times'][$rootKey] = ['issuedAt' => time(), 'lastSeen' => time(), 'expiresAt' => time() + PoffCredentials::EDITOR_TTL];
        }
    } else {
        unset($_SESSION['poff_can_edit_roots'][$rootKey], $_SESSION['poff_auth_times'][$rootKey]);
        cmsCurrentEditorToken($rootDir, '');
        if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    }
    cmsPersistEditorAuthCookie($rootDir, $allowed);
}

function cmsEditorRevocationSucceeded(string $rootDir, ?bool $success = null): bool
{
    static $results = [];
    $key = cmsAuthSessionKey($rootDir);
    if ($success !== null) {
        $results[$key] = $success;
    }
    return $results[$key] ?? true;
}

function cmsRevokeCurrentEditorCredentials(string $rootDir): void
{
    $key = cmsAuthSessionKey($rootDir);
    $store = cmsEditorCredentialStore($rootDir);
    $ids = [];
    $grant = $_SESSION['poff_can_edit_roots'][$key] ?? null;
    if (is_array($grant) && is_string($grant['credentialId'] ?? null)) {
        $ids[] = $grant['credentialId'];
    }
    $success = true;
    foreach ([cmsEditorAuthHeaderToken(), (string) (cmsAuthCookieEntries()[$key] ?? ''), cmsCurrentEditorToken($rootDir)] as $token) {
        if (PoffCredentials::isVersioned($token)) {
            $success = $store->revokeToken($token) && $success;
        }
    }
    foreach (array_unique($ids) as $id) {
        $success = $store->revoke($id, true) && $success;
    }
    cmsEditorRevocationSucceeded($rootDir, $success);
}

function cmsBuildEditorAuthView(string $rootDir, bool $editModeAllowed = true): array
{
    $config = cmsLoadAuthConfig($rootDir);
    $authenticated = cmsIsEditorAuthenticated($rootDir);
    $configured = (bool) ($config['configured'] ?? false);

    return [
        'configured' => $configured,
        'authenticated' => $authenticated,
        'editModeAllowed' => $editModeAllowed,
        'canEdit' => $editModeAllowed && ($authenticated || cmsAuthBypassEnabled()),
        'configPath' => $authenticated ? $config['path'] : null,
        'credential' => $authenticated && is_array($_SESSION['poff_can_edit_roots'][cmsAuthSessionKey($rootDir)] ?? null)
            ? ['version' => 2, 'id' => $_SESSION['poff_can_edit_roots'][cmsAuthSessionKey($rootDir)]['credentialId'],
                'expiresAt' => $_SESSION['poff_auth_times'][cmsAuthSessionKey($rootDir)]['expiresAt'] ?? null]
            : null,
        'credentialLifecycle' => [
            'supportedVersions' => [1, 2],
            'editorTokenSeconds' => PoffCredentials::EDITOR_TTL,
            'sessionIdleSeconds' => PoffCredentials::SESSION_IDLE,
            'legacyTokensAccepted' => cmsLegacyTokenAuthAllowed(),
            'legacyUrlTokensAccepted' => cmsLegacyUrlAuthAllowed(),
        ],
    ];
}

function cmsEditorAuthError(string $rootDir, bool $editModeAllowed = true): string
{
    if (!$editModeAllowed) {
        return 'Edit mode not enabled.';
    }

    $config = cmsLoadAuthConfig($rootDir);
    if (empty($config['configured'])) {
        return 'CMS auth is not configured. Create .poff-auth.php with a password hash.';
    }

    return 'Edit login required.';
}

function cmsRequireEditorAccess(string $rootDir, bool $editModeAllowed = true): void
{
    if (cmsAuthBypassEnabled()) {
        return;
    }

    if (!$editModeAllowed || !cmsIsEditorAuthenticated($rootDir)) {
        cmsJsonResponse([
            'allowed' => false,
            'error' => cmsEditorAuthError($rootDir, $editModeAllowed),
            'auth' => cmsBuildEditorAuthView($rootDir, $editModeAllowed),
        ], 403);
    }
}

function cmsAttemptEditorLogin(string $rootDir, string $password, bool $versioned = false): bool
{
    $versioned = $versioned || !cmsLegacyTokenAuthAllowed();
    $config = cmsLoadAuthConfig($rootDir);
    $hash = (string) ($config['passwordHash'] ?? '');
    if ($hash === '' || $password === '') {
        return false;
    }

    $clientAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if (cmsAuthLoginThrottle($rootDir, $clientAddress, 'attempt') !== 0) {
        return false;
    }

    if (!password_verify($password, $hash)) {
        return false;
    }

    if (cmsAuthLoginThrottle($rootDir, $clientAddress, 'reset') !== 0) {
        return false;
    }

    cmsAuthStartSession();
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    if ($versioned) {
        $issued = cmsEditorCredentialStore($rootDir)->issueEditorAfterPasswordVerification($hash);
        if ($issued === null) {
            return false;
        }
        cmsEditorLoggedOutInRequest($rootDir, false);
        cmsCurrentEditorToken($rootDir, $issued['token']);
        if (!cmsRestoreEditorAuthFromToken($rootDir, $issued['token'])) {
            return false;
        }
        cmsPersistEditorAuthCookie($rootDir, true);
    } else {
        cmsCurrentEditorToken($rootDir, cmsEditorAuthToken($rootDir, $hash));
        cmsSetEditorAuthenticated($rootDir, true);
    }
    return cmsIsEditorAuthenticated($rootDir);
}

function cmsChangeEditorPassword(string $rootDir, string $currentPassword, string $newPassword): array
{
    if (trim($newPassword) === '') {
        return ['ok' => false, 'error' => 'New password must not be empty.'];
    }
    $config = cmsLoadAuthConfig($rootDir);
    $path = (string) ($config['path'] ?? '');
    if ($path === '') {
        return ['ok' => false, 'error' => 'CMS auth is not configured.'];
    }
    $key = cmsAuthSessionKey($rootDir);
    $stored = $_SESSION['poff_can_edit_roots'][$key] ?? null;
    $versioned = is_array($stored);
    $retain = cmsIsEditorAuthenticated($rootDir);
    $changed = false;
    $result = cmsEditorCredentialStore($rootDir)->changePassword(static function () use ($rootDir, $path, $currentPassword, $newPassword, &$changed): bool {
        // Re-read and verify while holding the same Node credential lock used
        // for issuance/rotation; two simultaneous password changes cannot win.
        $hash = (string) (cmsLoadAuthConfig($rootDir)['passwordHash'] ?? '');
        if ($hash === '' || !password_verify($currentPassword, $hash)) {
            return false;
        }
        $next = password_hash($newPassword, PASSWORD_DEFAULT);
        $changed = is_string($next) && cmsWriteAuthConfig($path, $next);
        return $changed;
    }, $versioned && $retain);
    if ($result === null) {
        // Password binding rejects all prior credentials even if the private
        // state write fails after the atomic password-file replacement.
        return ['ok' => false, 'error' => $changed ? 'Password changed; sign in again. Credential rotation could not be completed.' : 'Password change failed. Check current password and private auth storage.'];
    }
    if ($retain) {
        if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
        if ($versioned) {
            cmsCurrentEditorToken($rootDir, $result['token']);
            cmsRestoreEditorAuthFromToken($rootDir, $result['token']);
            cmsPersistEditorAuthCookie($rootDir, true);
        } else {
            cmsCurrentEditorToken($rootDir, '');
            cmsSetEditorAuthenticated($rootDir, true);
        }
    }
    return ['ok' => true, 'path' => $path];
}
