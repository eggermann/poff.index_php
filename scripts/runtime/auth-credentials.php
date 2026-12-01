<?php
declare(strict_types=1);

// Explicit operator CLI only. Never invoke against an existing Node as a check.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require_once __DIR__ . '/../../src/includes/auth.php';

$root = (string) ($argv[1] ?? '');
$command = (string) ($argv[2] ?? '');
$options = [];
foreach (array_slice($argv, 3) as $argument) {
    if (preg_match('/^--([a-z-]+)=(.*)$/D', $argument, $parts) !== 1) {
        fwrite(STDERR, "Options require --name=value.\n");
        exit(2);
    }
    $options[$parts[1]] = $parts[2];
}
if ($root === '' || !in_array($command, ['issue', 'list', 'revoke', 'revoke-all', 'rotate'], true)) {
    fwrite(STDERR, "Usage: php scripts/runtime/auth-credentials.php <node-root> issue|list|revoke|revoke-all|rotate [--audience=mcp] [--scopes=read,write,convert] [--paths=works,other] [--ttl=seconds] [--id=credential-id] [--overlap=seconds]\nConfigure POFF_AUTH_STATE_DIR outside the public Node for persistent storage. Issuance prints a bearer once; protect stdout.\n");
    exit(2);
}
foreach (['ttl', 'overlap'] as $name) {
    if (isset($options[$name]) && !ctype_digit($options[$name])) {
        fwrite(STDERR, "Invalid duration.\n");
        exit(2);
    }
}
try {
    $credentials = new PoffCredentials($root);
    $audience = $options['audience'] ?? 'mcp';
    $ttl = isset($options['ttl']) ? (int) $options['ttl'] : null;
    $result = match ($command) {
        'issue' => $credentials->issue($audience,
            isset($options['scopes']) ? explode(',', $options['scopes']) : ($audience === 'editor' ? ['editor'] : ['read']),
            isset($options['paths']) ? explode(',', $options['paths']) : [''], $ttl),
        'list' => $credentials->listing(),
        'revoke' => $credentials->revoke($options['id'] ?? ''),
        'revoke-all' => $credentials->revokeAll(),
        'rotate' => $credentials->rotate($options['id'] ?? '', (int) ($options['overlap'] ?? 0), $ttl),
    };
    if ($result === null || $result === false) {
        throw new RuntimeException('Credential operation failed. Check identity, duration, limits and private storage. No credential was returned.');
    }
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
