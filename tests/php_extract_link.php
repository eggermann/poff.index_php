<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';

$tempDir = sys_get_temp_dir() . '/poff-link-test-' . bin2hex(random_bytes(4));
mkdir($tempDir, 0777, true);

file_put_contents($tempDir . '/sample.url', "[InternetShortcut]\nURL=https://example.com/\n");
file_put_contents($tempDir . '/sample.webloc', '<?xml version="1.0"?><plist><dict><key>URL</key><string>https://example.org/?first=one&amp;second=two</string></dict></plist>');
file_put_contents($tempDir . '/sample.mov', str_repeat('x', 1024));
file_put_contents($tempDir . '/oversized.url', str_repeat('x', 65537));

$url = extractLinkFileUrl($tempDir . '/sample.url');
$webloc = extractLinkFileUrl($tempDir . '/sample.webloc');
$mov = extractLinkFileUrl($tempDir . '/sample.mov');
$oversized = extractLinkFileUrl($tempDir . '/oversized.url');

if ($url !== 'https://example.com/') {
    fwrite(STDERR, "Expected URL link extraction to succeed." . PHP_EOL);
    exit(1);
}

if ($webloc !== 'https://example.org/?first=one&second=two') {
    fwrite(STDERR, "Expected webloc link extraction to decode XML entities." . PHP_EOL);
    exit(1);
}

if ($mov !== null) {
    fwrite(STDERR, "Expected mov files to be ignored by link extraction." . PHP_EOL);
    exit(1);
}

if ($oversized !== null) {
    fwrite(STDERR, "Expected oversized shortcut files to be ignored." . PHP_EOL);
    exit(1);
}

foreach (['sample.url', 'sample.webloc', 'sample.mov', 'oversized.url'] as $name) {
    @unlink($tempDir . DIRECTORY_SEPARATOR . $name);
}
@rmdir($tempDir);

echo "ok" . PHP_EOL;
