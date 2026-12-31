<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/edit-mode.php';
require_once __DIR__ . '/../includes/Core/FilesystemPathPolicy.php';
require_once __DIR__ . '/../includes/Core/JsonRequestLimit.php';
require_once __DIR__ . '/../includes/Core/JsonResponseLimit.php';

if (!defined('MCP_JSON_MAX_RESPONSE_BYTES')) {
    define('MCP_JSON_MAX_RESPONSE_BYTES', 33554432);
}
if (!defined('MCP_FILE_TREE_MAX_ENTRIES')) {
    define('MCP_FILE_TREE_MAX_ENTRIES', 5000);
}
if (!defined('MCP_FILE_TREE_MAX_DEPTH')) {
    define('MCP_FILE_TREE_MAX_DEPTH', 24);
}
if (!defined('MCP_FILE_TREE_MAX_DIRECTORY_ENTRIES')) {
    define('MCP_FILE_TREE_MAX_DIRECTORY_ENTRIES', 5000);
}
if (!defined('MCP_FILE_TREE_MAX_METADATA_BYTES')) {
    define('MCP_FILE_TREE_MAX_METADATA_BYTES', 16777216);
}
if (!defined('MCP_CONFIG_MAX_BYTES')) {
    define('MCP_CONFIG_MAX_BYTES', 8388608);
}
if (!defined('MCP_JSON_MAX_REQUEST_NODES')) {
    define('MCP_JSON_MAX_REQUEST_NODES', PoffJsonRequestLimit::MAX_NODES);
}
if (!defined('MCP_JSON_MAX_REQUEST_DEPTH')) {
    define('MCP_JSON_MAX_REQUEST_DEPTH', PoffJsonRequestLimit::MAX_DEPTH);
}

function mcpPoffDirOverride(): ?string
{
    $poffBase = getenv('POFF_BASE');
    if (!is_string($poffBase) || trim($poffBase) === '') {
        return null;
    }

    return rtrim($poffBase, '/\\');
}

function mcpRuntimeContext(): array
{
    $rootDir = getcwd();
    $scriptName = rtrim($_SERVER['SCRIPT_NAME'] ?? '/index.php', '/');

    return [
        'rootDir' => $rootDir,
        'configPath' => $rootDir . DIRECTORY_SEPARATOR . 'poff.config.toon',
        'poffDir' => mcpPoffDirOverride(),
        'mcpUrl' => $scriptName . '#mcp',
    ];
}

function mcpRoutePath(): string
{
    return mcpQueryString('path', '') ?? '';
}

function mcpRouteFile(): string
{
    return mcpQueryString('file', '') ?? '';
}

function mcpRouteStyle(): string
{
    return mcpQueryString('style', '') ?? '';
}

function mcpRouteDest(): string
{
    return mcpQueryString('dest', '') ?? '';
}

function mcpRequestNodeUrl(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
    return $host !== '' ? $scheme . '://' . $host . $script : $script;
}

function mcpRequestExportBaseUrl(): string
{
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
    $scheme = $https ? 'https' : 'http';
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $scriptName = trim((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    if ($host === '') {
        return $scriptName !== '' ? $scriptName : '/index.php';
    }

    return $scheme . '://' . $host . ($scriptName !== '' ? $scriptName : '/index.php');
}

function mcpApplyEditorAuthTokenFromEnvironment(): bool
{
    if (PHP_SAPI !== 'cli') {
        return false;
    }

    $token = trim((string) getenv('POFF_MCP_EDITOR_AUTH_TOKEN'));
    if ($token === '') {
        return false;
    }

    $_SERVER['HTTP_X_POFF_EDITOR_AUTH'] = $token;
    return true;
}

function mcpHttpRouteMethodPolicy(string $route, string $method): array
{
    $postOnly = [
        'workprompt',
        'create',
        'prompt-template',
        'reconnect-node',
        'remote-reference-status',
        'import-remote',
        'remote-work-presentation',
        'convert',
        'register-node',
        'convert-offered',
        'create-converter',
        'save-converted-work',
        'bulk-convert',
    ];
    $allowedMethods = in_array($route, $postOnly, true) ? ['POST'] : ['GET', 'POST'];
    $normalizedMethod = strtoupper(trim($method));

    return [
        'allowed' => in_array($normalizedMethod, $allowedMethods, true),
        'allowedMethods' => $allowedMethods,
        'method' => $normalizedMethod,
    ];
}

function mcpBuildInfoRouteResponse(string $mcpUrl, array $configState): array
{
    return [
        'route' => 'info',
        'mcpUrl' => $mcpUrl,
        'configCreated' => (bool) ($configState['created'] ?? false),
        'configUpdated' => (bool) ($configState['updated'] ?? false),
        'configWouldCreate' => (bool) ($configState['wouldCreate'] ?? false),
        'configWouldUpdate' => (bool) ($configState['wouldUpdate'] ?? false),
        'config' => is_array($configState['config'] ?? null) ? $configState['config'] : [],
    ];
}

function mcpEnforceHttpRouteMethod(string $route): void
{
    $policy = mcpHttpRouteMethodPolicy($route, (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!empty($policy['allowed'])) {
        return;
    }

    $allowedMethods = is_array($policy['allowedMethods'] ?? null) ? $policy['allowedMethods'] : ['POST'];
    header('Allow: ' . implode(', ', $allowedMethods));
    mcpJsonResponse([
        'route' => $route,
        'ok' => false,
        'error' => 'HTTP method not allowed for this route.',
        'allowedMethods' => $allowedMethods,
    ], 405);
}

function mcpWorkPromptArgs(string $rootDir, string $file, string $style): array
{
    return [
        'rootDir' => $rootDir,
        'file' => $file,
        'style' => $style,
    ];
}

function mcpCreateArgs(string $rootDir, array $input): array
{
    return [
        'rootDir' => $rootDir,
        'dest' => $input['dest'] ?? '',
        'path' => $input['path'] ?? null,
        'url' => $input['url'] ?? null,
        'poffDir' => $input['poffDir'] ?? mcpPoffDirOverride(),
    ];
}

function mcpBuildFileTree(string $dir, string $base, ?array &$budget = null, int $depth = 0): array
{
    $budget ??= [];
    $budget += [
        'entries' => 0,
        'metadataBytes' => 0,
        'maxMetadataBytes' => MCP_FILE_TREE_MAX_METADATA_BYTES,
    ];
    if ($depth > MCP_FILE_TREE_MAX_DEPTH) {
        throw new LengthException('File tree exceeds the safe depth limit.');
    }
    $baseReal = realpath($base);
    $dirReal = realpath($dir);
    if (!is_string($baseReal) || !is_string($dirReal)) {
        return [];
    }
    $basePrefix = rtrim($baseReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if ($dirReal !== $baseReal && strpos($dirReal, $basePrefix) !== 0) {
        return [];
    }

    $items = [];
    $directoryHandle = @opendir($dirReal);
    if (!is_resource($directoryHandle)) {
        throw new RuntimeException('Could not read a directory while building the file tree.');
    }
    $entries = [];
    try {
        while (($entry = readdir($directoryHandle)) !== false) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $entries[] = $entry;
            if (count($entries) > MCP_FILE_TREE_MAX_DIRECTORY_ENTRIES) {
                throw new LengthException('A directory exceeds the safe entry limit.');
            }
        }
    } finally {
        closedir($directoryHandle);
    }
    sort($entries, SORT_STRING);

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if (cmsIsHiddenSystemEntry($entry)) {
            continue;
        }

        $budget['entries']++;
        if ($budget['entries'] > MCP_FILE_TREE_MAX_ENTRIES) {
            throw new LengthException('File tree exceeds the safe entry limit.');
        }

        $fullPath = $dirReal . DIRECTORY_SEPARATOR . $entry;
        if (is_link($fullPath)) {
            continue;
        }
        $relPath = ltrim(substr($fullPath, strlen($baseReal)), DIRECTORY_SEPARATOR);
        $metadataBytes = strlen($entry) + strlen($relPath);
        if ($metadataBytes > $budget['maxMetadataBytes'] - $budget['metadataBytes']) {
            throw new LengthException('File tree exceeds the safe metadata byte limit.');
        }
        $budget['metadataBytes'] += $metadataBytes;

        if (is_dir($fullPath)) {
            if (PoffFilesystemPathPolicy::hasNodeBoundaryMarker($fullPath)) {
                continue;
            }
            $items[] = [
                'type' => 'directory',
                'name' => $entry,
                'path' => $relPath,
                'children' => mcpBuildFileTree($fullPath, $base, $budget, $depth + 1),
            ];
        } elseif (is_file($fullPath)) {
            $items[] = [
                'type' => 'file',
                'name' => $entry,
                'path' => $relPath,
                'size' => filesize($fullPath),
                'updatedAt' => date('c', filemtime($fullPath)),
            ];
        }
    }

    return $items;
}

function mcpEnsureConfig(string $path, array $tree, bool $persist = true): array
{
    $treeHash = hash('sha256', json_encode($tree));
    $now = date('c');
    $created = false;
    $updated = false;
    $error = null;
    $existing = [];
    $config = [
        'name' => basename(getcwd()),
        'createdAt' => $now,
        'updatedAt' => $now,
        'treeHash' => $treeHash,
        'tree' => $tree,
    ];

    if (!is_link($path) && file_exists($path)) {
        try {
            $existing = mcpReadJsonFileBounded($path, MCP_CONFIG_MAX_BYTES) ?? [];
        } catch (LengthException $error) {
            return [
                'config' => $config,
                'created' => false,
                'updated' => false,
                'wouldCreate' => false,
                'wouldUpdate' => false,
                'error' => 'Existing MCP config exceeds the safe read limit.',
            ];
        }
        $config['createdAt'] = $existing['createdAt'] ?? $now;
        if (($existing['treeHash'] ?? null) !== $treeHash) {
            $updated = true;
        } else {
            $config['tree'] = $existing['tree'] ?? $tree;
        }
    } else {
        $created = true;
    }

    $wouldCreate = $created;
    $wouldUpdate = $updated;
    if ($wouldCreate || $wouldUpdate) {
        $config['updatedAt'] = $now;
        $config['treeHash'] = $treeHash;
        $config['tree'] = $tree;
        if ($persist) {
            $error = mcpWriteJsonFile($path, $config);
        }
    } else {
        $config['updatedAt'] = $existing['updatedAt'] ?? $now;
    }

    return [
        'config' => $config,
        'created' => $persist && $wouldCreate && $error === null,
        'updated' => $persist && $wouldUpdate && $error === null,
        'wouldCreate' => $wouldCreate,
        'wouldUpdate' => $wouldUpdate,
        'error' => $error,
    ];
}

function mcpReadJsonFileBounded(string $path, int $maxBytes): ?array
{
    if (is_link($path) || !is_file($path)) {
        return null;
    }
    $stream = @fopen($path, 'rb');
    if (!is_resource($stream)) {
        return null;
    }
    try {
        $stat = fstat($stream);
        if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
            return null;
        }
        $contents = stream_get_contents($stream, max(0, $maxBytes) + 1);
    } finally {
        fclose($stream);
    }
    if (!is_string($contents)) {
        return null;
    }
    if (strlen($contents) > max(0, $maxBytes)) {
        throw new LengthException('JSON file exceeds the safe read limit.');
    }
    $decoded = json_decode($contents, true);
    return is_array($decoded) ? $decoded : null;
}

/** A route failure that an adapter can report without ending its process. */
final class McpRouteFailure extends RuntimeException
{
    public function __construct(string $message, private array $details, public int $status = 400)
    {
        parent::__construct($message);
    }

    public function payload(): array
    {
        return array_merge(['error' => $this->getMessage()], $this->details);
    }
}

function mcpWriteJsonFile(string $path, array $data): ?string
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return 'Failed to encode JSON: ' . json_last_error_msg();
    }

    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        return 'Failed to create directory.';
    }

    if (is_link($path)) {
        return 'Refusing to read or write a linked metadata file.';
    }

    $temporaryPath = @tempnam($dir, '.poff-mcp-config-');
    if (!is_string($temporaryPath) || $temporaryPath === '') {
        return 'Failed to create temporary file.';
    }
    $existingPermissions = is_file($path) ? @fileperms($path) : false;
    $permissions = is_int($existingPermissions)
        ? ($existingPermissions & 0666)
        : (0666 & ~umask());
    $written = @file_put_contents($temporaryPath, $json, LOCK_EX);
    $ok = $written === strlen($json)
        && @chmod($temporaryPath, $permissions)
        && @rename($temporaryPath, $path);
    if (!$ok) {
        @unlink($temporaryPath);
        return 'Failed to atomically write file.';
    }

    return null;
}

function mcpJsonResponse(array $payload, int $status = 200): void
{
    $fitsResponseLimit = mcpJsonResponsePreflightFits($payload, MCP_JSON_MAX_RESPONSE_BYTES);
    if ($fitsResponseLimit === false) {
        http_response_code(413);
        echo json_encode([
            'ok' => false,
            'error' => 'Response exceeds the allowed size.',
            'maxBytes' => MCP_JSON_MAX_RESPONSE_BYTES,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        http_response_code(500);
        echo json_encode([
            'error' => 'Failed to encode JSON response',
            'jsonError' => json_last_error_msg(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if (strlen($json) > MCP_JSON_MAX_RESPONSE_BYTES) {
        http_response_code(413);
        echo json_encode([
            'ok' => false,
            'error' => 'Response exceeds the allowed size.',
            'maxBytes' => MCP_JSON_MAX_RESPONSE_BYTES,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    http_response_code($status);
    echo $json;
    exit;
}

/**
 * Count JSON-native response bytes without building the encoded response.
 * Null means the value needs json_encode() to determine its behavior.
 */
function mcpJsonResponsePreflightFits(mixed $value, int $maxBytes): ?bool
{
    return PoffJsonResponseLimit::fits($value, $maxBytes);
}

function mcpQueryString(string $key, ?string $default = ''): ?string
{
    if (!array_key_exists($key, $_GET)) {
        return $default;
    }
    return trim((string) $_GET[$key]);
}

function mcpDecodeRequestData(string $raw, array $post, int $maxBytes): array
{
    if (strlen($raw) > max(0, $maxBytes)) {
        return ['__poffRequestTooLarge' => true];
    }
    if ($raw !== '' && mcpJsonRequestExceedsStructureLimit($raw)) {
        return ['__poffRequestTooComplex' => true];
    }
    $data = $raw !== '' ? json_decode($raw, true) : [];
    if (!is_array($data) || $data === []) {
        $data = $post;
    }
    return is_array($data) ? $data : [];
}

function mcpRequireRequestDataWithinLimit(array $data): array
{
    if (($data['__poffRequestTooLarge'] ?? false) === true) {
        mcpJsonResponse(['ok' => false, 'error' => 'Request body exceeds the allowed size.'], 413);
    }
    if (($data['__poffRequestTooComplex'] ?? false) === true) {
        mcpJsonResponse(['ok' => false, 'error' => 'Request body exceeds the allowed structure limit.'], 413);
    }

    return $data;
}

/** Count JSON values and container depth before json_decode can expand them into PHP arrays. */
function mcpJsonRequestExceedsStructureLimit(
    string $json,
    int $maxNodes = MCP_JSON_MAX_REQUEST_NODES,
    int $maxDepth = MCP_JSON_MAX_REQUEST_DEPTH
): bool {
    return PoffJsonRequestLimit::exceedsStructureLimit($json, $maxNodes, $maxDepth);
}

// PHP 8.2 can reserve the entire requested length for php://input even for tiny bodies.
// Read at most one byte past the limit so the existing 413 check sees overflow.
function mcpReadRequestBytes($stream, int $maxBytes): ?string
{
    $remaining = min(PHP_INT_MAX - 1, max(0, $maxBytes)) + 1;
    $raw = '';
    while ($remaining > 0 && !feof($stream)) {
        $chunk = fread($stream, min(65536, $remaining));
        if ($chunk === false || ($chunk === '' && !feof($stream))) {
            return null;
        }
        $raw .= $chunk;
        $remaining -= strlen($chunk);
    }
    return $raw;
}

function mcpReadRequestData(int $maxBytes = 33554432): array
{
    $maxBytes = max(0, $maxBytes);
    $stream = fopen('php://input', 'rb');
    if (!$stream) {
        return [];
    }
    try {
        $raw = mcpReadRequestBytes($stream, $maxBytes);
    } finally {
        fclose($stream);
    }
    if (!is_string($raw)) {
        return [];
    }
    return mcpRequireRequestDataWithinLimit(
        mcpDecodeRequestData($raw, is_array($_POST) ? $_POST : [], $maxBytes)
    );
}

function mcpReadLimitedRequestData(int $maxBytes): array
{
    return mcpReadRequestData($maxBytes);
}

function mcpResolvePathInsideRoot(string $rootDir, string $relativePath): ?string
{
    $base = realpath(rtrim($rootDir, DIRECTORY_SEPARATOR));
    if ($base === false) {
        return null;
    }
    $trimmed = trim($relativePath, "/\\");
    if (mcpPathHasSymlinkComponent($base, $trimmed)
        || PoffFilesystemPathPolicy::crossesNodeBoundary($base, $trimmed)) {
        return null;
    }
    $candidate = $trimmed === ''
        ? $base
        : realpath($base . DIRECTORY_SEPARATOR . $trimmed);
    if ($candidate === false) {
        return null;
    }
    $basePrefix = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if ($candidate !== $base && strpos($candidate, $basePrefix) !== 0) {
        return null;
    }
    return $candidate;
}

function mcpPathHasSymlinkComponent(string $rootDir, string $relativePath): bool
{
    return PoffFilesystemPathPolicy::hasSymlinkComponent($rootDir, $relativePath);
}

function mcpResolveDirectoryInsideRoot(string $rootDir, string $relativePath): ?string
{
    $path = mcpResolvePathInsideRoot($rootDir, $relativePath);
    return $path !== null && is_dir($path) ? $path : null;
}

function mcpResolveFileInsideRoot(string $rootDir, string $relativePath): ?string
{
    $path = mcpResolvePathInsideRoot($rootDir, $relativePath);
    return $path !== null && is_file($path) ? $path : null;
}

function mcpFileMutationTargetSnapshot(string $rootDir, string $relativePath): ?array
{
    return mcpMutationTargetSnapshot($rootDir, $relativePath, 'file');
}

function mcpFileMutationTargetMatchesSnapshot(string $rootDir, string $relativePath, array $snapshot): bool
{
    return mcpMutationTargetMatchesSnapshot(mcpFileMutationTargetSnapshot($rootDir, $relativePath), $snapshot);
}

function mcpFolderMutationTargetSnapshot(string $rootDir, string $relativePath): ?array
{
    return mcpMutationTargetSnapshot($rootDir, $relativePath, 'folder');
}

function mcpFolderMutationTargetMatchesSnapshot(string $rootDir, string $relativePath, array $snapshot): bool
{
    return mcpMutationTargetMatchesSnapshot(mcpFolderMutationTargetSnapshot($rootDir, $relativePath), $snapshot);
}

function mcpMutationTargetSnapshot(string $rootDir, string $relativePath, string $type): ?array
{
    $path = mcpResolvePathInsideRoot($rootDir, $relativePath);
    if ($path === null) {
        return null;
    }

    $identity = PoffFilesystemPathPolicy::captureIdentity($path, $type);
    if ($identity === null || $identity['path'] !== $path) {
        return null;
    }
    if (!class_exists('PoffConfig')) {
        return $type === 'file' ? $identity + ['workId' => ''] : null;
    }

    $root = realpath($rootDir);
    if (!is_string($root) || !is_dir($root)) {
        return null;
    }

    $directory = $type === 'file' ? dirname($path) : $path;
    $fileName = $type === 'file' ? basename($path) : null;
    $configPath = $fileName === null
        ? PoffConfig::configPath($directory)
        : PoffConfig::fileConfigPath($directory, $fileName);
    $relativeConfigPath = PoffConfig::relativePathFromBase($configPath, $root);
    if (mcpPathHasSymlinkComponent($root, $relativeConfigPath)) {
        return null;
    }
    try {
        $workId = PoffConfig::storedWorkId($directory, $fileName);
    } catch (Throwable) {
        return null;
    }

    return $identity + ['workId' => $workId];
}

function mcpMutationTargetMatchesSnapshot(?array $current, array $snapshot): bool
{
    if ($current === null
        || $current['path'] !== ($snapshot['path'] ?? null)
        || $current['device'] !== ($snapshot['device'] ?? null)
        || $current['inode'] !== ($snapshot['inode'] ?? null)) {
        return false;
    }

    $expectedWorkId = trim((string) ($snapshot['workId'] ?? ''));
    return $expectedWorkId === '' || hash_equals($expectedWorkId, (string) ($current['workId'] ?? ''));
}

function mcpEditorAccessState(string $rootDir, ?string $path = null): array
{
    $candidateDir = $rootDir;
    if (is_string($path) && trim($path) !== '') {
        $normalizedPath = str_replace('\\', '/', trim($path, "/\\"));
        if (mcpPathHasSymlinkComponent($rootDir, $normalizedPath)
            || PoffFilesystemPathPolicy::crossesNodeBoundary($rootDir, $normalizedPath)) {
            return [
                'allowed' => false,
                'editModeAllowed' => false,
                'auth' => cmsBuildEditorAuthView($rootDir, false),
                'error' => 'Invalid target path.',
            ];
        }
        $resolved = mcpResolvePathInsideRoot($rootDir, $normalizedPath);
        if (!is_string($resolved) || $resolved === '') {
            // Missing leaf is still scoped to its existing parent directory.
            // This lets routes report "source not found" without permitting
            // traversal, symlink escapes, or nonexistent parent chains.
            $parentPath = dirname($normalizedPath);
            $parentPath = $parentPath === '.' ? '' : $parentPath;
            $resolved = mcpResolvePathInsideRoot($rootDir, $parentPath);
            if (!is_string($resolved) || !is_dir($resolved)) {
                $resolved = null;
            }
        }
        if (!is_string($resolved) || $resolved === '') {
            return [
                'allowed' => false,
                'editModeAllowed' => false,
                'auth' => cmsBuildEditorAuthView($rootDir, false),
                'error' => 'Invalid target path.',
            ];
        }
        $candidateDir = is_dir($resolved) ? $resolved : dirname($resolved);
    }

    $editModeAllowed = cmsEditModeAllowedForDirectory($candidateDir, $rootDir);
    $originAllowed = cmsRequestOriginIsAllowed();
    $scoped = function_exists('mcpStreamableScopedAccess') ? mcpStreamableScopedAccess($rootDir, $path) : null;
    $authenticated = $scoped ?? cmsIsEditorAuthenticated($rootDir);
    $authView = $scoped === null ? cmsBuildEditorAuthView($rootDir, $editModeAllowed) : [
        'configured' => true, 'authenticated' => $scoped, 'editModeAllowed' => $editModeAllowed,
        'canEdit' => $scoped && $editModeAllowed, 'configPath' => null,
    ];
    return [
        'allowed' => $originAllowed && $editModeAllowed && $authenticated,
        'editModeAllowed' => $editModeAllowed,
        'auth' => $authView,
        'error' => $originAllowed
            ? cmsEditorAuthError($rootDir, $editModeAllowed)
            : 'Cross-origin request denied.',
    ];
}

/** Parent-first map of paths to directory flags, or null if the private stage is unsafe. */
function mcpCopyStageEntries(string $directory, int $maxEntries, int $maxDepth): ?array
{
    if (is_link($directory) || !is_dir($directory) || PoffFilesystemPathPolicy::hasNodeBoundaryMarker($directory)) {
        return null;
    }

    $paths = [];
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $entry) {
            if (count($paths) >= $maxEntries || $iterator->getDepth() > $maxDepth || $entry->isLink()) {
                return null;
            }
            $path = $entry->getPathname();
            $isDirectory = $entry->isDir();
            if ($isDirectory ? PoffFilesystemPathPolicy::hasNodeBoundaryMarker($path) : !$entry->isFile()) {
                return null;
            }
            $paths[$path] = $isDirectory;
        }
    } catch (Throwable) {
        return null;
    }
    return $paths;
}

/** Caller validates the private stage name and lock/lease. */
function mcpRemoveCopyStageDirectory(string $directory, int $maxEntries, int $maxDepth): void
{
    $paths = mcpCopyStageEntries($directory, $maxEntries, $maxDepth);
    if ($paths === null) {
        return;
    }
    // Only mutate after a complete scan. Children must be removed before their parents.
    foreach (array_reverse($paths, true) as $path => $isDirectory) {
        if (!($isDirectory ? @rmdir($path) : @unlink($path))) {
            return;
        }
    }
    @rmdir($directory);
}
