<?php
declare(strict_types=1);

/** Private per-Node credentials. No credential state belongs in Work metadata. */
final class PoffCredentials
{
    public const EDITOR_TTL = 43200;
    public const HOST_TTL = 604800;
    public const SESSION_IDLE = 1800;
    public const MCP_MAX_TTL = 2592000;
    public const MAX_CREDENTIALS = 512;
    public const MAX_MCP_SESSIONS = 1024;
    public const MAX_STATE_BYTES = 1048576;

    private string $root;
    private string $binding;
    private Closure $clock;

    public function __construct(string $rootDir, ?callable $clock = null)
    {
        $root = realpath($rootDir);
        if (!is_string($root) || !is_dir($root)) {
            throw new InvalidArgumentException('Invalid credential Node root.');
        }
        $this->root = $root;
        $this->binding = hash('sha256', $root);
        $this->clock = $clock !== null ? Closure::fromCallable($clock) : static fn(): int => time();
    }

    public static function isVersioned(string $token): bool
    {
        return str_starts_with($token, 'poff_v2.');
    }

    private static function maxTtl(string $audience): int
    {
        return match ($audience) {
            'editor' => self::EDITOR_TTL,
            'host' => self::HOST_TTL,
            default => self::MCP_MAX_TTL,
        };
    }

    public function issue(string $audience, array $scopes = ['read'], array $paths = [''], ?int $ttl = null): ?array
    {
        $ttl ??= self::maxTtl($audience);
        if (!$this->validScope($audience, $scopes, $paths) || $ttl < 1
            || $ttl > self::maxTtl($audience)) {
            return null;
        }
        return $this->transaction(function (array &$state) use ($audience, $scopes, $paths, $ttl): ?array {
            return $this->issueInState($state, $audience, $scopes, $paths, $ttl);
        }, true);
    }

    /** Do not bind a login verified before a password change to the new password. */
    public function issueEditorAfterPasswordVerification(string $verifiedHash): ?array
    {
        return $this->transaction(function (array &$state) use ($verifiedHash): ?array {
            $current = (string) (cmsLoadAuthConfig($this->root)['passwordHash'] ?? '');
            if ($verifiedHash === '' || !hash_equals($verifiedHash, $current)) {
                return null;
            }
            return $this->issueInState($state, 'editor', ['editor'], [''], self::EDITOR_TTL);
        }, true);
    }

    public function validate(string $token, string $audience, bool $touch = false): ?array
    {
        return $this->transaction(function (array &$state) use ($token, $audience, $touch): ?array {
            $record = $this->tokenRecord($state, $token, $audience);
            if ($record === null) {
                return null;
            }
            if ($touch && $audience === 'editor') {
                $state['credentials'][$record['id']]['lastSeen'] = ($this->clock)();
                $record['lastSeen'] = ($this->clock)();
            }
            return $this->publicRecord($record);
        }, false, $touch);
    }

    /** Bind transport session IDs to one MCP credential, not an editor grant. */
    public function bindMcpSession(string $token, string $sessionId): bool
    {
        if ($sessionId === '' || strlen($sessionId) > 256 || preg_match('/[\x00-\x20\x7f]/', $sessionId)) {
            return false;
        }
        return $this->transaction(function (array &$state) use ($token, $sessionId): bool {
            $record = $this->tokenRecord($state, $token, 'mcp');
            if ($record === null) {
                return false;
            }
            $sessions = $state['mcpSessions'] ?? [];
            $now = ($this->clock)();
            foreach ($sessions as $key => $binding) {
                $entry = $state['credentials'][$binding['credentialId']] ?? null;
                if ($binding['expiresAt'] <= $now || !is_array($entry) || $entry['revokedAt'] !== null || $entry['expiresAt'] <= $now) {
                    unset($sessions[$key]);
                }
            }
            $key = hash('sha256', $sessionId);
            if (isset($sessions[$key]) && $sessions[$key]['credentialId'] !== $record['id']) {
                return false;
            }
            if (!isset($sessions[$key]) && count($sessions) >= self::MAX_MCP_SESSIONS) {
                return false;
            }
            $sessions[$key] = ['credentialId' => $record['id'], 'expiresAt' => $record['expiresAt']];
            $state['mcpSessions'] = $sessions;
            return true;
        }) === true;
    }

    public function allowsMcpSession(string $token, string $sessionId): bool
    {
        if ($sessionId === '' || strlen($sessionId) > 256) {
            return false;
        }
        return $this->transaction(function (array &$state) use ($token, $sessionId): bool {
            $record = $this->tokenRecord($state, $token, 'mcp');
            $session = $state['mcpSessions'][hash('sha256', $sessionId)] ?? null;
            return $record !== null && is_array($session) && $session['credentialId'] === $record['id']
                && $session['expiresAt'] > ($this->clock)();
        }, false, false) === true;
    }

    public function validateId(string $id, string $audience, bool $touch = false): ?array
    {
        return $this->transaction(function (array &$state) use ($id, $audience, $touch): ?array {
            $record = $this->activeRecord($state, $id, $audience);
            if ($record === null) {
                return null;
            }
            if ($touch && $audience === 'editor') {
                $state['credentials'][$id]['lastSeen'] = ($this->clock)();
                $record['lastSeen'] = ($this->clock)();
            }
            return $this->publicRecord($record);
        }, false, $touch);
    }

    public function revoke(string $id, bool $missingOk = false): bool
    {
        return $this->transaction(function (array &$state) use ($id, $missingOk): bool {
            if (!isset($state['credentials'][$id])) {
                return $missingOk;
            }
            $state['credentials'][$id]['revokedAt'] = ($this->clock)();
            return true;
        }) === true;
    }

    /** Logout can revoke an expired token, but cannot revoke a guessed ID. */
    public function revokeToken(string $token, string $audience = 'editor'): bool
    {
        if (preg_match('/^poff_v2\.([a-f0-9]{32})\.([a-f0-9]{64})$/D', $token, $match) !== 1) {
            return true; // An invalid token was never authority.
        }
        return $this->transaction(function (array &$state) use ($token, $audience, $match): bool {
            $record = $state['credentials'][$match[1]] ?? null;
            if (is_array($record) && $record['audience'] === $audience
                && hash_equals($record['hash'], hash_hmac('sha256', $token, $state['key']))) {
                $state['credentials'][$match[1]]['revokedAt'] = ($this->clock)();
            }
            return true;
        }) === true;
    }

    public function revokeAll(): bool
    {
        return $this->transaction(static function (array &$state): bool {
            $state['generation']++;
            $state['credentials'] = [];
            $state['mcpSessions'] = [];
            return true;
        }, true) === true;
    }

    public function listing(): ?array
    {
        return $this->transaction(fn(array &$state): array => array_map($this->publicRecord(...), array_values($state['credentials'])), false, false);
    }

    /** Operator rotation preserves audience/scopes; overlap is explicit and bounded. */
    public function rotate(string $id, int $overlapSeconds = 0, ?int $ttl = null): ?array
    {
        if ($overlapSeconds < 0 || $overlapSeconds > 86400) {
            return null;
        }
        return $this->transaction(function (array &$state) use ($id, $overlapSeconds, $ttl): ?array {
            $old = $state['credentials'][$id] ?? null;
            if (!is_array($old) || $this->activeRecord($state, $id, $old['audience']) === null) {
                return null;
            }
            $new = $this->issueInState($state, $old['audience'], $old['scopes'], $old['paths'], $ttl ?? self::maxTtl($old['audience']));
            if ($new === null) {
                return null;
            }
            $state['credentials'][$id]['expiresAt'] = min($old['expiresAt'], ($this->clock)() + $overlapSeconds);
            return $new;
        });
    }

    /** Serialize password replacement with issue/revoke operations. */
    public function changePassword(callable $change, bool $issueEditor): ?array
    {
        return $this->transaction(function (array &$state) use ($change, $issueEditor): ?array {
            if ($change() !== true) {
                return null;
            }
            $state['generation']++;
            $state['credentials'] = [];
            $state['mcpSessions'] = [];
            return $issueEditor ? $this->issueInState($state, 'editor', ['editor'], [''], self::EDITOR_TTL) : ['changed' => true];
        }, true);
    }

    public static function pathAllowed(array $credential, string $path): bool
    {
        if (str_contains($path, "\0") || str_contains($path, '\\') || str_starts_with($path, '/')
            || preg_match('#(?:^|/)(?:\.|\.\.)(?:/|$)|//#', $path)) {
            return false;
        }
        if (($credential['audience'] ?? '') === 'host') {
            return ($credential['paths'] ?? []) === [$path];
        }
        $path = rtrim($path, '/');
        foreach ($credential['paths'] ?? [] as $allowed) {
            if ($allowed === '' || $path === $allowed || str_starts_with($path, $allowed . '/')) {
                return true;
            }
        }
        return false;
    }

    private function validScope(string $audience, array $scopes, array $paths): bool
    {
        if ($audience === 'host') {
            // Host paths are exact. Never apply the MCP descendant rule here.
            return count($scopes) === 1 && is_string($scopes[0] ?? null)
                && preg_match('/^moderate:[a-f0-9]{64}$/D', $scopes[0]) === 1
                && count($paths) === 1 && is_string($paths[0] ?? null) && strlen($paths[0]) <= 4096
                && trim($paths[0], '/') === $paths[0] && self::pathAllowed(['paths' => ['']], $paths[0]);
        }
        $allowed = $audience === 'editor' ? ['editor'] : ($audience === 'mcp' ? ['read', 'write', 'convert'] : []);
        if ($allowed === [] || !array_is_list($scopes) || $scopes === [] || count($scopes) > 3
            || !array_is_list($paths) || $paths === [] || count($paths) > 64) {
            return false;
        }
        foreach ($scopes as $scope) {
            if (!is_string($scope) || !in_array($scope, $allowed, true)) {
                return false;
            }
        }
        foreach ($paths as $path) {
            if (!is_string($path) || strlen($path) > 4096 || ($path !== '' && (trim($path, '/') !== $path
                || !self::pathAllowed(['paths' => ['']], $path)))) {
                return false;
            }
        }
        return true;
    }

    private function passwordBinding(): ?string
    {
        $hash = (string) (cmsLoadAuthConfig($this->root)['passwordHash'] ?? '');
        return $hash !== '' ? hash_hmac('sha256', $this->binding, $hash) : null;
    }

    private function issueInState(array &$state, string $audience, array $scopes, array $paths, int $ttl): ?array
    {
        if ($ttl < 1 || $ttl > self::maxTtl($audience)) {
            return null;
        }
        $now = ($this->clock)();
        $passwordBinding = $this->passwordBinding();
        if ($passwordBinding === null) return null;
        foreach ($state['credentials'] as $id => $entry) {
            if ($entry['expiresAt'] <= $now || $entry['revokedAt'] !== null
                || $entry['generation'] !== $state['generation'] || !hash_equals($entry['passwordBinding'], $passwordBinding)) {
                unset($state['credentials'][$id]);
            }
        }
        if (count($state['credentials']) >= self::MAX_CREDENTIALS) {
            return null;
        }
        $id = bin2hex(random_bytes(16));
        $token = 'poff_v2.' . $id . '.' . bin2hex(random_bytes(32));
        $record = ['id' => $id, 'audience' => $audience, 'scopes' => array_values(array_unique($scopes)),
            'paths' => array_values(array_unique($paths)), 'issuedAt' => $now, 'lastSeen' => $now,
            'expiresAt' => $now + $ttl, 'revokedAt' => null, 'generation' => $state['generation'],
            'passwordBinding' => $passwordBinding, 'hash' => hash_hmac('sha256', $token, $state['key'])];
        $state['credentials'][$id] = $record;
        return ['token' => $token, 'credential' => $this->publicRecord($record)];
    }

    private function tokenRecord(array $state, string $token, string $audience): ?array
    {
        if (preg_match('/^poff_v2\.([a-f0-9]{32})\.([a-f0-9]{64})$/D', $token, $match) !== 1) {
            return null;
        }
        $record = $this->activeRecord($state, $match[1], $audience);
        return $record !== null && hash_equals($record['hash'], hash_hmac('sha256', $token, $state['key'])) ? $record : null;
    }

    private function activeRecord(array $state, string $id, string $audience): ?array
    {
        $entry = $state['credentials'][$id] ?? null;
        $now = ($this->clock)();
        if (!is_array($entry) || $entry['audience'] !== $audience || $entry['revokedAt'] !== null
            || $entry['generation'] !== $state['generation'] || $entry['issuedAt'] > $now || $entry['expiresAt'] <= $now
            || !hash_equals($entry['passwordBinding'], $this->passwordBinding() ?? '')
            || ($audience === 'editor' && $entry['lastSeen'] + self::SESSION_IDLE <= $now)) {
            return null;
        }
        return $entry;
    }

    private function publicRecord(array $entry): array
    {
        unset($entry['hash'], $entry['passwordBinding']);
        return $entry;
    }

    private function directory(bool $create): ?string
    {
        $configured = trim((string) getenv('POFF_AUTH_STATE_DIR'));
        $base = $configured !== '' ? $configured : rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . '/pageoff-auth-' . (function_exists('posix_geteuid') ? posix_geteuid() : 'shared');
        if (!str_starts_with($base, '/') || is_link($base)) {
            return null;
        }
        $parent = realpath(dirname($base));
        if (!is_string($parent)) {
            return null;
        }
        $base = $parent . '/' . basename($base);
        if ($base === $this->root || str_starts_with($base, $this->root . '/')) {
            return null;
        }
        foreach ([$base, $base . '/' . $this->binding] as $dir) {
            if (!file_exists($dir) && $create) {
                @mkdir($dir, 0700); // A concurrent creator may already have made it.
            }
            clearstatcache(true, $dir);
            $stat = @lstat($dir);
            if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0040000 || ($stat['mode'] & 0777) !== 0700
                || (function_exists('posix_geteuid') && $stat['uid'] !== posix_geteuid())) {
                return null;
            }
        }
        return $base . '/' . $this->binding;
    }

    private function safeFile(string $file, int $limit): bool
    {
        clearstatcache(true, $file);
        $stat = @lstat($file);
        return is_array($stat) && ($stat['mode'] & 0170000) === 0100000 && ($stat['mode'] & 0777) === 0600
            && $stat['nlink'] === 1 && $stat['size'] <= $limit && (!function_exists('posix_geteuid') || $stat['uid'] === posix_geteuid());
    }

    private function validState(array $state): bool
    {
        if (($state['version'] ?? null) !== 1 || ($state['root'] ?? null) !== $this->binding
            || !is_string($state['key'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $state['key']) !== 1
            || !is_int($state['generation'] ?? null) || $state['generation'] < 1
            || !is_array($state['credentials'] ?? null) || count($state['credentials']) > self::MAX_CREDENTIALS) {
            return false;
        }
        $sessions = $state['mcpSessions'] ?? [];
        if (!is_array($sessions) || count($sessions) > self::MAX_MCP_SESSIONS) {
            return false;
        }
        foreach ($sessions as $key => $binding) {
            if (!is_string($key) || preg_match('/^[a-f0-9]{64}$/D', $key) !== 1 || !is_array($binding)
                || !is_string($binding['credentialId'] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $binding['credentialId']) !== 1
                || !is_int($binding['expiresAt'] ?? null)) {
                return false;
            }
        }
        foreach ($state['credentials'] as $id => $entry) {
            if (!is_string($id) || preg_match('/^[a-f0-9]{32}$/D', $id) !== 1 || !is_array($entry)
                || ($entry['id'] ?? null) !== $id || !is_string($entry['audience'] ?? null)
                || !$this->validScope($entry['audience'], $entry['scopes'] ?? [], $entry['paths'] ?? [])) {
                return false;
            }
            foreach (['issuedAt', 'lastSeen', 'expiresAt', 'generation'] as $key) {
                if (!is_int($entry[$key] ?? null)) {
                    return false;
                }
            }
            foreach (['hash', 'passwordBinding'] as $key) {
                if (!is_string($entry[$key] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $entry[$key]) !== 1) {
                    return false;
                }
            }
            if (!array_key_exists('revokedAt', $entry) || ($entry['revokedAt'] !== null && !is_int($entry['revokedAt']))) {
                return false;
            }
        }
        return true;
    }

    private function transaction(callable $operation, bool $create = false, bool $write = true): mixed
    {
        $dir = $this->directory($create);
        if ($dir === null) {
            return null;
        }
        $lockPath = $dir . '/credentials.lock';
        if (!file_exists($lockPath)) {
            $newLock = false;
            if ($create) {
                $mask = umask(0077);
                try { $newLock = @fopen($lockPath, 'x+b'); }
                finally { umask($mask); }
            }
            if ($newLock === false) {
                // A concurrent creator may already have published the lock.
                if (!$this->safeFile($lockPath, 4096)) {
                    return null;
                }
            } else {
                @chmod($lockPath, 0600);
                fclose($newLock);
            }
        }
        if (!$this->safeFile($lockPath, 4096) || ($lock = @fopen($lockPath, 'r+b')) === false) {
            return null;
        }
        $temporary = null;
        try {
            if (!flock($lock, $write ? LOCK_EX : LOCK_SH)) {
                return null;
            }
            $stat = fstat($lock);
            $pathStat = @lstat($lockPath);
            if (!is_array($pathStat) || $stat['ino'] !== $pathStat['ino'] || $stat['dev'] !== $pathStat['dev']) {
                return null;
            }
            $path = $dir . '/credentials.json';
            if (file_exists($path) || is_link($path)) {
                if (!$this->safeFile($path, self::MAX_STATE_BYTES)) {
                    return null;
                }
                $bytes = @file_get_contents($path, false, null, 0, self::MAX_STATE_BYTES + 1);
                $state = is_string($bytes) ? json_decode($bytes, true, 32, JSON_THROW_ON_ERROR) : null;
                if (!is_array($state) || !$this->validState($state)) {
                    return null;
                }
            } elseif ($create) {
                $state = ['version' => 1, 'root' => $this->binding, 'key' => bin2hex(random_bytes(32)), 'generation' => 1, 'credentials' => []];
            } else {
                return null;
            }
            $before = $state;
            $result = $operation($state);
            if ($write && $result !== null && ($state !== $before || !file_exists($path))) {
                $bytes = json_encode($state, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                if (strlen($bytes) > self::MAX_STATE_BYTES || ($temporary = @tempnam($dir, '.credentials-')) === false) {
                    return null;
                }
                @chmod($temporary, 0600);
                if (dirname($temporary) !== $dir || !$this->safeFile($temporary, self::MAX_STATE_BYTES)) {
                    return null;
                }
                $handle = @fopen($temporary, 'wb');
                if ($handle === false) {
                    return null;
                }
                $written = fwrite($handle, $bytes);
                $flushed = fflush($handle) && (!function_exists('fsync') || fsync($handle));
                fclose($handle);
                if ($written !== strlen($bytes) || !$flushed || (file_exists($path) && !$this->safeFile($path, self::MAX_STATE_BYTES))
                    || !@rename($temporary, $path)) {
                    return null;
                }
                $temporary = null;
            }
            return $result;
        } catch (Throwable) {
            return null;
        } finally {
            if (is_string($temporary)) {
                @unlink($temporary);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
