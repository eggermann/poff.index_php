<?php
declare(strict_types=1);

/** Shared HMAC authorization for PageOff converter execution endpoints. */
final class PoffConverterPeerAuth
{
    private const MAX_CONCURRENT_REQUESTS = 4;
    private const MAX_CONCURRENT_REQUESTS_PER_PEER = 2;

    public static function authenticate(array $payload): bool
    {
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
            return false;
        }

        $peerId = trim((string) ($_SERVER['HTTP_X_POFF_NODE_ID'] ?? ''));
        $timestamp = trim((string) ($_SERVER['HTTP_X_POFF_TIMESTAMP'] ?? ''));
        $nonce = strtolower(trim((string) ($_SERVER['HTTP_X_POFF_NONCE'] ?? '')));
        $signature = strtolower(trim((string) ($_SERVER['HTTP_X_POFF_SIGNATURE'] ?? '')));
        if (
            !preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $peerId)
            || !preg_match('/^\d{10}$/', $timestamp)
            || abs(time() - (int) $timestamp) > 300
            || !preg_match('/^[a-f0-9]{32}$/', $nonce)
            || !preg_match('/^[a-f0-9]{64}$/', $signature)
        ) {
            return false;
        }

        $trustedJson = getenv('POFF_CONVERTER_TRUSTED_PEERS');
        $trusted = is_string($trustedJson) ? json_decode($trustedJson, true) : null;
        $secret = is_array($trusted) ? (string) ($trusted[$peerId] ?? '') : '';
        if (strlen($secret) < 32) {
            return false;
        }
        foreach ($trusted as $configuredPeerId => $configuredSecret) {
            if ((string) $configuredPeerId === $peerId || !is_string($configuredSecret)) {
                continue;
            }
            if (hash_equals($secret, $configuredSecret)) {
                return false;
            }
        }

        $requestJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if (!is_string($requestJson)) {
            return false;
        }
        $canonical = "poff-converter/1\nPOST\nconvert-offered\n"
            . $timestamp . "\n" . $nonce . "\n" . hash('sha256', $requestJson);
        $expected = hash_hmac('sha256', $canonical, $secret);
        return hash_equals($expected, $signature)
            && self::consumeNonce($peerId, $nonce);
    }

    public static function consumeNonce(string $peerId, string $nonce): bool
    {
        $configuredPath = getenv('POFF_CONVERTER_REPLAY_FILE');
        if (is_string($configuredPath) && trim($configuredPath) !== '') {
            $path = trim($configuredPath);
        } else {
            $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
                . DIRECTORY_SEPARATOR . 'pageoff-converter-replay-' . substr(hash('sha256', (string) gethostname()), 0, 20);
            if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700, true))) {
                return false;
            }
            @chmod($directory, 0700);
            $directoryMode = @fileperms($directory);
            if (!is_int($directoryMode) || (($directoryMode & 0077) !== 0) || !is_writable($directory)) {
                return false;
            }
            $path = $directory . DIRECTORY_SEPARATOR . 'nonces.json';
        }
        if (is_link($path)) {
            return false;
        }
        $handle = @fopen($path, 'c+');
        if (!is_resource($handle) || !flock($handle, LOCK_EX)) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            return false;
        }

        rewind($handle);
        $contents = stream_get_contents($handle, 2097153);
        if (!is_string($contents) || strlen($contents) > 2097152) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return false;
        }
        $records = $contents !== '' ? json_decode($contents, true) : [];
        if (!is_array($records)) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return false;
        }

        $now = time();
        foreach ($records as $key => $record) {
            $seenAt = is_array($record) ? (int) ($record['time'] ?? 0) : (int) $record;
            if ($seenAt < $now - 600 || $seenAt > $now + 300) {
                unset($records[$key]);
            }
        }
        $recordKey = hash('sha256', $peerId . "\n" . $nonce);
        if (isset($records[$recordKey]) || count($records) >= 5000) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return false;
        }
        $records[$recordKey] = ['time' => $now];
        $encoded = json_encode($records, JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return false;
        }
        rewind($handle);
        $written = fwrite($handle, $encoded);
        $ok = $written === strlen($encoded) && ftruncate($handle, strlen($encoded)) && fflush($handle);
        @chmod($path, 0600);
        $fileMode = @fileperms($path);
        $ok = $ok && is_int($fileMode) && (($fileMode & 0077) === 0);
        flock($handle, LOCK_UN);
        fclose($handle);
        return $ok;
    }

    /** @return array{global: resource, peer: resource}|false */
    public static function acquireExecutionSlots(string $peerId): array|false
    {
        if (preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $peerId) !== 1) {
            return false;
        }

        $directory = self::executionLockDirectory();
        if ($directory === null) {
            return false;
        }

        $globalHandle = self::acquireExecutionSlot($directory, 'global', self::MAX_CONCURRENT_REQUESTS);
        if (!is_resource($globalHandle)) {
            return false;
        }

        $peerHandle = self::acquireExecutionSlot(
            $directory,
            'peer-' . hash('sha256', $peerId),
            self::MAX_CONCURRENT_REQUESTS_PER_PEER
        );
        if (!is_resource($peerHandle)) {
            flock($globalHandle, LOCK_UN);
            fclose($globalHandle);
            return false;
        }

        return ['global' => $globalHandle, 'peer' => $peerHandle];
    }

    public static function releaseExecutionSlots(array $slots): void
    {
        foreach (['peer', 'global'] as $name) {
            $handle = $slots[$name] ?? null;
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    public static function requestPeerId(): string
    {
        $peerId = trim((string) ($_SERVER['HTTP_X_POFF_NODE_ID'] ?? ''));
        return preg_match('/^[A-Za-z0-9._:-]{1,128}$/D', $peerId) === 1 ? $peerId : '';
    }

    public static function rejectOverCapacity(): never
    {
        http_response_code(429);
        header('Retry-After: 5');
        header('Content-Type: application/json');
        echo json_encode([
            'ok' => false,
            'error' => 'Converter capacity is temporarily full.',
            'retryAfterSeconds' => 5,
        ]);
        exit;
    }

    private static function executionLockDirectory(): ?string
    {
        $uid = function_exists('posix_geteuid') ? (string) posix_geteuid() : 'shared';
        $host = substr(hash('sha256', (string) gethostname()), 0, 20);
        $directory = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'pageoff-converter-execution-' . $uid . '-' . $host;
        if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700, true))) {
            return null;
        }

        @chmod($directory, 0700);
        $permissions = @fileperms($directory);
        if (!is_int($permissions)
            || (($permissions & 0077) !== 0)
            || !is_writable($directory)
            || (function_exists('posix_geteuid') && @fileowner($directory) !== posix_geteuid())) {
            return null;
        }

        return $directory;
    }

    /** @return resource|false */
    private static function acquireExecutionSlot(string $directory, string $prefix, int $count)
    {
        for ($slot = 0; $slot < $count; $slot++) {
            $path = $directory . DIRECTORY_SEPARATOR . $prefix . '-' . $slot . '.lock';
            if (is_link($path)) {
                return false;
            }

            $handle = @fopen($path, 'c');
            if (!is_resource($handle)) {
                return false;
            }
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                continue;
            }

            @chmod($path, 0600);
            $permissions = @fileperms($path);
            if (is_link($path) || !is_int($permissions) || (($permissions & 0077) !== 0)) {
                flock($handle, LOCK_UN);
                fclose($handle);
                return false;
            }

            return $handle;
        }

        return false;
    }

    public static function rejectDirectRequest(): never
    {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['ok' => false, 'error' => 'Authenticated converter peer request required.']);
        exit;
    }

    public static function requireDirectEndpointEnabled(string $converterId): void
    {
        $configured = getenv('POFF_CONVERTER_DIRECT_ENDPOINTS');
        $allowed = is_string($configured) ? json_decode($configured, true) : null;
        if (!is_array($allowed) || !array_is_list($allowed) || !in_array($converterId, $allowed, true)) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Direct converter endpoint is not enabled.']);
            exit;
        }
    }

    public static function requireExecutionTimeLimit(int $seconds = 30): void
    {
        $limited = $seconds > 0
            && $seconds <= 120
            && function_exists('set_time_limit')
            && @set_time_limit($seconds) === true;
        $configuredLimit = $limited ? ini_get('max_execution_time') : false;
        if (!$limited || !is_string($configuredLimit) || (int) $configuredLimit < 1 || (int) $configuredLimit > $seconds) {
            http_response_code(503);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Converter execution timeout could not be enforced.']);
            exit;
        }
    }

    public static function readBoundedJson(int $maxBytes): array
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > $maxBytes) {
            http_response_code(413);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Converter request exceeds the allowed size.']);
            exit;
        }
        $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
        if (!is_string($raw) || strlen($raw) > $maxBytes) {
            http_response_code(413);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Converter request exceeds the allowed size.']);
            exit;
        }
        $payload = $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($payload)) {
            http_response_code(400);
            header('Content-Type: application/json');
            echo json_encode(['ok' => false, 'error' => 'Invalid converter request.']);
            exit;
        }
        return $payload;
    }
}
