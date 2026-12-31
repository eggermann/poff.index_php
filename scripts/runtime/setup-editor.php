<?php
declare(strict_types=1);

// First installation only. Never publish a password via a web request.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = $argc === 2 && $argv[1] !== '' ? realpath($argv[1]) : false;
if (!$root || !is_file($root . '/index.php') || is_link($root . '/index.php')) {
    fwrite(STDERR, "Usage: php setup-editor.php /path/to/node-with-index.php\n");
    exit(2);
}
foreach (['.poff-auth.php', 'auth.config.php'] as $file) {
    if (file_exists($root . '/' . $file) || is_link($root . '/' . $file)) {
        fwrite(STDERR, "Existing editor configuration detected. No changes made.\n");
        exit(1);
    }
}

umask(0077);
$password = bin2hex(random_bytes(20));
$hash = password_hash($password, PASSWORD_DEFAULT);
$contents = "<?php\nreturn ['passwordHash' => " . var_export($hash, true) . "];\n";
$stage = tempnam($root, '.poff-auth-');
if ($stage === false) {
    fwrite(STDERR, "Cannot stage editor configuration.\n");
    exit(1);
}
try {
    // A hard link publishes the complete file only when the destination is absent.
    $installed = dirname($stage) === $root
        && file_put_contents($stage, $contents) === strlen($contents)
        && @link($stage, $root . '/.poff-auth.php');
} finally {
    unlink($stage);
}
if (!$installed) {
    fwrite(STDERR, "Cannot install editor configuration. Check for an existing file, permissions and hard-link support.\n");
    exit(1);
}
fwrite(STDERR, "Save this new editor password in your password manager. It is shown once.\n");
fwrite(STDOUT, $password . "\n");
