<?php
// Simple CLI helper to invoke handleCreate for tests
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../src/mcp/helpers.php';
require __DIR__ . '/../src/mcp/routes/create.php';

$rootDir = realpath((string) (getenv('POFF_CREATE_TEST_ROOT') ?: (__DIR__ . '/..')));
$dest = '';
$path = null;
$url = null;
$poffDir = getenv('POFF_BASE') ? rtrim(getenv('POFF_BASE'), '/\\') : null;

if (getenv('POFF_CREATE_TEST_PRIVATE_DNS') === '1') {
    $GLOBALS['__poff_converter_dns_lookup'] = static fn(string $host): array => [['ip' => '10.0.0.9']];
}
if (getenv('POFF_CREATE_TEST_DOWNLOAD') === '1') {
    $GLOBALS['__poff_converter_dns_lookup'] = static fn(string $host): array => [['ip' => '93.184.216.34']];
    $GLOBALS['__poff_create_url_fetcher'] = static fn(string $url): array => [
        'ok' => true,
        'status' => 200,
        'body' => 'mock downloaded body',
        'error' => '',
    ];
}
if (getenv('POFF_CREATE_TEST_SHORT_DOWNLOAD_WRITE') === '1') {
    $GLOBALS['__poff_create_download_writer'] = static function (string $path, string $body): int|false {
        $shortBody = substr($body, 0, max(1, intdiv(strlen($body), 2)));
        return file_put_contents($path, $shortBody, LOCK_EX);
    };
}
if (is_string(getenv('POFF_CREATE_TEST_CRASH_STAGE'))) {
    $crashAt = getenv('POFF_CREATE_TEST_CRASH_STAGE');
    $GLOBALS['__poff_create_after_stage'] = static function (string $point) use ($crashAt): void {
        if ($point === $crashAt) {
            exit(74);
        }
    };
}
if (getenv('POFF_CREATE_TEST_SHORT_COPY') === '1') {
    $GLOBALS['__poff_mcp_create_copy_writer'] = static function (string $source, string $destination): bool {
        if (!copy($source, $destination)) {
            return false;
        }
        $size = filesize($destination);
        $handle = @fopen($destination, 'r+');
        if (!is_int($size) || $size < 1 || !is_resource($handle)) {
            if (is_resource($handle)) {
                fclose($handle);
            }
            return false;
        }
        $shortened = ftruncate($handle, $size - 1);
        fclose($handle);
        return $shortened;
    };
}

foreach ($argv as $arg) {
    if (str_starts_with($arg, '--dest=')) {
        $dest = substr($arg, 7);
    } elseif (str_starts_with($arg, '--path=')) {
        $path = substr($arg, 7);
    } elseif (str_starts_with($arg, '--url=')) {
        $url = substr($arg, 6);
    }
}

if (getenv('POFF_CREATE_TEST_GROW_SOURCE_AFTER_STAGE') === '1' && is_string($path) && $poffDir !== null) {
    $sourceDirectory = rtrim($poffDir, '/\\') . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    $GLOBALS['__poff_create_after_stage'] = static function (string $point) use ($sourceDirectory): void {
        if ($point !== 'after-local-copy-stage') {
            return;
        }
        $deepDirectory = $sourceDirectory;
        for ($depth = 0; $depth <= MCP_CREATE_COPY_MAX_DEPTH; $depth++) {
            $deepDirectory .= DIRECTORY_SEPARATOR . 'added-after-stage-' . $depth;
            if (!@mkdir($deepDirectory)) {
                throw new RuntimeException('Could not grow the test source tree.');
            }
        }
        if (@file_put_contents($deepDirectory . DIRECTORY_SEPARATOR . 'late.txt', 'late source entry') === false) {
            throw new RuntimeException('Could not finish growing the test source tree.');
        }
    };
}

if (getenv('POFF_CREATE_TEST_FAIL_TARGET_MKDIR') === '1' && $poffDir !== null) {
    $resolvedPoffDir = realpath($poffDir) ?: $poffDir;
    $failedRelativeTarget = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $dest);
    $failedTarget = $resolvedPoffDir . DIRECTORY_SEPARATOR . $failedRelativeTarget;
    $GLOBALS['__poff_create_directory_maker'] = static function (string $path, int $mode) use ($failedTarget, $failedRelativeTarget): bool {
        $isFailedTarget = $path === $failedTarget
            || str_ends_with($path, DIRECTORY_SEPARATOR . $failedRelativeTarget);
        return $isFailedTarget ? false : @mkdir($path, $mode);
    };
}

try {
    $result = handleCreate([
        'rootDir' => $rootDir,
        'dest' => $dest,
        'path' => $path,
        'url' => $url,
        'poffDir' => $poffDir,
    ]);
} catch (McpRouteFailure $failure) {
    mcpJsonResponse($failure->payload(), $failure->status);
}

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
