<?php
declare(strict_types=1);

// Tests only route argument wiring with inert handlers; no application entrypoint.
final class DispatchResponse extends RuntimeException
{
    public function __construct(public array $payload, public int $status) {}
}
function mcpJsonResponse(array $response, int $status = 200): never { throw new DispatchResponse($response, $status); }
function mcpQueryString(string $key, ?string $default = null): ?string { return $_GET[$key] ?? $default; }
function mcpRouteFile(): string { return 'query-file.txt'; }
function mcpRouteStyle(): string { return 'query-style'; }
function mcpRouteDest(): string { return 'query-destination'; }
function mcpRoutePath(): string { return 'query-path'; }
function cmsRequestScheme(): string
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') return 'https';
    $scheme = strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? ''));
    if (in_array($scheme, ['http', 'https'], true)) return $scheme;
    return (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443 ? 'https' : ((int) ($_SERVER['SERVER_PORT'] ?? 0) === 80 ? 'http' : '');
}
function mcpRequestNodeUrl(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php');
    return $host !== '' ? $scheme . '://' . $host . $script : $script;
}
function mcpRequestExportBaseUrl(): string { return 'https://node.example/fixture/index.php'; }
function mcpPoffDirOverride(): string { return '/fixture/override'; }
function mcpReadRequestData(): array { return ['path' => 'body-path', 'url' => 'https://body.example/', 'sourceId' => 'body-id', 'replace' => true, 'mode' => 'copy', 'destinationName' => 'body-name', 'createPlayer' => true]; }
function mcpReadLimitedRequestData(int $limit): array { return mcpReadRequestData() + ['_readLimit' => $limit]; }
function mcpConvertersInput(): array { return ['mimeType' => 'text/plain']; }
function mcpEnforceHttpRouteMethod(string $route): void { $GLOBALS['checkedRoute'] = $route; }
function mcpWorkPromptArgs(string $root, string $file, string $style): array { return compact('root', 'file', 'style'); }
function mcpCreateArgs(string $root, array $options): array { return ['root' => $root] + $options; }
function mcpBuildFileTree(string $root, string $base): array { return ['fixture-tree']; }
function mcpEnsureConfig(string $path, array $tree, bool $write = true): array { return ['path' => $path, 'tree' => $tree, 'write' => $write]; }
function mcpBuildInfoRouteResponse(string $url, array $config): array { return ['route' => 'info', 'mcpUrl' => $url, 'config' => $config]; }
class Converter { public const MAX_REMOTE_REQUEST_BYTES = 150000000; }
function handleWorkPrompt(array $args): array { return [__FUNCTION__, $args]; }
function handleCreate(array $args): array { return [__FUNCTION__, $args]; }
function handleEditConfig(array $args): array { return [__FUNCTION__, $args]; }
function handlePromptTemplate(array $args): array { return [__FUNCTION__, $args]; }
function handleExportContent(array $args): array { return [__FUNCTION__, $args]; }
function handleImportRemote(array $args): array { return [__FUNCTION__, $args]; }
function handleRemoteWorkPresentation(array $args): array { return [__FUNCTION__, $args]; }
function handleRemoteReferenceStatus(string $root, array $input, string $method): array { return [__FUNCTION__, $root, $input, $method]; }
function handleConverters(array $args): array { return [__FUNCTION__, $args]; }
function handleConvert(array $args): array { return [__FUNCTION__, $args]; }
function handleConverterOffers(array $args): array { return [__FUNCTION__, $args]; }
function handleRemoteConverters(array $args): array { return [__FUNCTION__, $args]; }
function handleRegisterPoffNode(array $args): array { return [__FUNCTION__, $args]; }
function handleConvertOffered(array $args): array { return [__FUNCTION__, $args]; }
function handleCreateConverter(array $args): array { return [__FUNCTION__, $args]; }
function handleSaveConvertedWork(array $args): array { return [__FUNCTION__, $args]; }
function handleBulkConvert(array $args): array { return [__FUNCTION__, $args]; }
function handleConverterPrompt(array $args): array { return [__FUNCTION__, $args]; }
function handleReconnectNode(string $root, array $data, string $method): array { return [__FUNCTION__, $root, $data, $method]; }
function handleStyleRoute(string $prompt, string $url, string $path): array { return [__FUNCTION__, $prompt, $url, $path]; }

function switchFragment(string $source): ?string
{
    $offset = strpos($source, 'switch ($route)');
    if ($offset === false) return null;
    $tokens = token_get_all('<?php ' . substr($source, $offset));
    $depth = 0;
    $started = false;
    $code = '';
    foreach ($tokens as $token) {
        if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
        $code .= is_array($token) ? $token[1] : $token;
        if ($token === '{') { $started = true; $depth++; }
        if ($token === '}' && --$depth === 0 && $started) return $code;
    }
    throw new RuntimeException('Unclosed route switch.');
}
$root = dirname(__DIR__);
$paths = ['viewer' => '/src/includes/viewer.php', 'standalone' => '/src/mcp/server.php', 'builder' => '/build/build.php'];
$routes = ['workprompt', 'create', 'edit-config', 'prompt-template', 'export-content', 'reconnect-node', 'import-remote', 'remote-work-presentation', 'remote-reference-status', 'converters', 'convert', 'converter-offers', 'remote-converters', 'register-node', 'convert-offered', 'create-converter', 'save-converted-work', 'bulk-convert', 'converter-prompt', 'style', 'info', 'unknown-route'];
$results = [];
$dispatcherPath = $root . '/src/mcp/dispatcher.php';
if (is_file($dispatcherPath)) {
    $dispatcher = file_get_contents($dispatcherPath);
    $dispatcher = preg_replace('/^\s*<\?php/', '', $dispatcher);
    $dispatcher = preg_replace('/^\s*declare[^;]+;\s*/m', '', $dispatcher);
    $dispatcher = preg_replace('/^\s*require_once[^\n]*\n/m', '', $dispatcher);
    eval($dispatcher);
}
foreach ($paths as $adapter => $path) {
    $source = file_get_contents($root . $path);
    $fragment = switchFragment($source);
    $shared = $fragment === null;
    if ($shared) {
        $start = strpos($source, '$response = mcpDispatchJsonRoute(');
        $end = strpos($source, '} catch (LengthException)', $start);
        if ($start === false || $end === false) throw new RuntimeException('Missing adapter dispatch.');
        $fragment = substr($source, $start, $end - $start);
    }
    foreach ($routes as $route) {
        $_GET = ['prompt' => 'query-prompt', 'url' => 'https://query.example/', 'sourceId' => 'query-id', 'replace' => 'false', 'path' => 'query-path'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['SCRIPT_NAME'] = '/fixture/index.php';
        $rootDir = $baseDir = '/fixture/node';
        $runtime = ['poffDir' => '/fixture/runtime-poff'];
        $mcpUrl = 'https://node.example/index.php#mcp';
        $configPath = '/fixture/info-state.toon';
        $prompt = 'query-prompt';
        $targetFile = mcpRouteFile();
        $stylePrompt = mcpRouteStyle();
        $response = null;
        try {
            if (!$shared && $adapter === 'standalone' && $route === 'reconnect-node') {
                mcpJsonResponse(handleReconnectNode($rootDir, mcpReadRequestData(), $_SERVER['REQUEST_METHOD']));
            }
            if ($fragment !== null) eval($fragment);
            else throw new RuntimeException('Shared dispatcher probe not installed yet.');
            mcpJsonResponse($response ?? []);
        } catch (DispatchResponse $result) {
            $results[$adapter][$route] = ['payload' => $result->payload, 'status' => $result->status];
        }
    }
}
echo json_encode($results, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
