<?php
declare(strict_types=1);
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/mcp/vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/Converter.php';
require_once __DIR__ . '/../src/mcp/helpers.php';
require_once __DIR__ . '/../src/mcp/http-auth.php';
foreach (['workprompt', 'create', 'remote-content', 'converters', 'convert', 'create-converter', 'converter-prompt'] as $route) {
    require_once __DIR__ . '/../src/mcp/routes/' . $route . '.php';
}
use PhpMcp\Schema\Request\CallToolRequest;
use PhpMcp\Server\Server;
use PhpMcp\Server\Context;
use PhpMcp\Server\Dispatcher;
use PhpMcp\Server\Session\Session;
use PhpMcp\Server\Session\ArraySessionHandler;
use PhpMcp\Server\Session\SubscriptionManager;
use PhpMcp\Server\Defaults\BasicContainer;
use React\Http\Message\ServerRequest;
use React\Http\Message\Response;

$rootDir = $argv[1];
putenv('POFF_AUTH_STATE_DIR=' . dirname($rootDir) . '/auth-state');
putenv('POFF_TEST_AUTH_BYPASS=0');
putenv('POFF_BASE');
$_SERVER['REQUEST_METHOD'] = 'POST';
$hash = password_hash('fixture-password', PASSWORD_DEFAULT);
file_put_contents($rootDir . '/.poff-auth.php', "<?php return ['passwordHash' => '" . $hash . "'];\n");
mkdir($rootDir . '/works');file_put_contents($rootDir . '/works/note.txt', 'MCP note');
$store = new PoffCredentials($rootDir);
$read = $store->issue('mcp', ['read'], ['works']);
$write = $store->issue('mcp', ['write'], ['']);
$convert = $store->issue('mcp', ['convert'], ['works']);
$editor = $store->issue('editor', ['editor'], ['']);
$checks = [];
$check = static function (string $name, bool $allowed) use (&$checks): void {
    if (!$allowed) throw new RuntimeException($name);
    $checks[] = $name;
};
$context = static fn(string $token): Context => new Context(new Session(new ArraySessionHandler()), new ServerRequest('POST', 'http://127.0.0.1/mcp', ['Authorization' => 'Bearer ' . $token]));
$middleware = mcpStreamableHttpAuthMiddleware($rootDir);
foreach ([[$read['token'], 200], [$editor['token'], 401], ['invalid', 401]] as [$token, $expected]) {
    $response = $middleware($context($token)->request, static fn() => new Response(200));
    $check('transport audience ' . $expected . ' ' . count($checks), $response->getStatusCode() === $expected);
}
// Evaluate source-owned registration declarations only; never run listener/root
// initialization from the application entrypoint. This exercises the pinned
// library's real named-argument and Context injection into every callback.
$source = file_get_contents(__DIR__ . '/../src/mcp/http-server.php');
$start = strpos($source, '$server = Server::make()');
$end = strpos($source, '    ->build();', $start) + strlen('    ->build();');
chdir($rootDir);
eval('use PhpMcp\\Server\\Server; use PhpMcp\\Server\\Context; ' . substr($source, $start, $end - $start));
$registry = $server->getRegistry();
$check('existing nine tools retained', count($registry->getTools()) === 9);
$container = new BasicContainer();
$arguments = [
    'workprompt' => ['input' => 'works/note.txt|test'], 'create' => ['dest' => 'read-must-not-create'],
    'export_content' => ['path' => 'works'], 'import_remote' => ['url' => 'https://not-contacted.example','path' => 'works'],
    'converters' => ['path' => 'works/note.txt'], 'convert' => ['source' => ['path' => 'works/note.txt'], 'converter' => ['id' => 'unknown']],
    'save_converted_work' => ['sourcePath' => 'works/note.txt','conversion' => []], 'create_converter' => ['name' => 'forbidden'],
    'converter_prompt' => ['path' => 'works'],
];
foreach ($arguments as $name => $args) {
    $denied = false;
    try { $registry->getTool($name)->handle($container, $args, $context($read['token'])); }
    catch (RuntimeException $error) { $denied = str_contains($error->getMessage(), 'MCP credential'); }
    $check('named callback read scope ' . $name, $denied === !in_array($name, ['export_content', 'converters', 'converter_prompt'], true));
}
$check('read caused no writes', !file_exists($rootDir . '/poff/read-must-not-create') && !file_exists($rootDir . '/converters/forbidden'));
$configuration = $server->getConfiguration();
$dispatcher = new Dispatcher($configuration, $registry, new SubscriptionManager($configuration->logger));
$writeContext = $context($write['token']);
$legacyToken = cmsEditorAuthToken($rootDir, $hash);
putenv('POFF_MCP_EDITOR_AUTH_TOKEN=' . $legacyToken);
putenv('POFF_MCP_ALLOW_LEGACY_AUTH=1');
putenv('POFF_AUTH_ALLOW_LEGACY_TOKENS=1');
$nodeEntries = scandir($rootDir);
$workEntries = scandir($rootDir . '/works');
ob_start();
$missingDestination = $dispatcher->handleToolCall(new CallToolRequest(1, 'create', ['dest' => '']), $context($legacyToken));
$missingWork = $dispatcher->handleToolCall(new CallToolRequest(2, 'workprompt', ['input' => 'works/missing.txt']), $writeContext);
$rawOutput = ob_get_clean();
putenv('POFF_MCP_EDITOR_AUTH_TOKEN');
$check('create validation is a tool failure', $missingDestination->isError && str_contains($missingDestination->content[0]->text, 'Missing dest parameter'));
$check('workprompt validation is a tool failure', $missingWork->isError && str_contains($missingWork->content[0]->text, 'File not found or outside workspace'));
$check('validation emits no standalone JSON', $rawOutput === '');
$check('validation creates no files', scandir($rootDir) === $nodeEntries && scandir($rootDir . '/works') === $workEntries);
$check('authority cleared after route failures', !isset($GLOBALS['__poff_mcp_tool_authority']));
$afterFailures = $dispatcher->handleToolCall(new CallToolRequest(3, 'create', ['dest' => 'after-route-failures']), $writeContext);
$check('same dispatcher continues after route failures', !$afterFailures->isError && is_dir($rootDir . '/poff/after-route-failures'));
$denied = false;
try { $registry->getTool('export_content')->handle($container, ['path' => ''], $context($read['token'])); }
catch (RuntimeException $e) { $denied = true; }
$check('sibling/root outside path scope denied', $denied);
$created = $registry->getTool('create')->handle($container, ['dest' => 'named-arguments'], $context($write['token']));
$check('explicit write named args reaches handler', is_dir($rootDir . '/poff/named-arguments'));
$check('context cleaned after handler', !isset($GLOBALS['__poff_mcp_tool_authority']));
$check('no persistent editor grant', empty($_SESSION['poff_can_edit_roots'] ?? []));
$_SERVER['HTTP_X_POFF_EDITOR_AUTH'] = cmsEditorAuthToken($rootDir, $hash);
$denied = false;
try { $registry->getTool('create')->handle($container, ['dest' => 'global-token-must-not-create'], $context($read['token'])); }
catch (RuntimeException $e) { $denied = true; }
$check('global editor cannot override scoped read token', $denied && !file_exists($rootDir . '/poff/global-token-must-not-create'));
unset($_SERVER['HTTP_X_POFF_EDITOR_AUTH']);
$store->revoke($read['credential']['id']);
$denied = false;
try { $registry->getTool('converters')->handle($container, ['path' => 'works/note.txt'], $context($read['token'])); }
catch (RuntimeException $e) { $denied = true; }
$check('revoked token denied in current callback', $denied);
$after = $middleware($context($read['token'])->request, static fn() => new Response(200));
$check('revoked token denied on next transport request', $after->getStatusCode() === 401);
$rootRead = $store->issue('mcp');
foreach (['.poff-auth.php', 'poff.config.json', 'note.txt.bak', 'other.php.jpg'] as $privatePath) {
    $denied = false;
    try { $registry->getTool('converters')->handle($container, ['path' => $privatePath], $context($rootRead['token'])); }
    catch (RuntimeException $error) { $denied = true; }
    $check('private path denied ' . $privatePath, $denied);
}
$alias = dirname($rootDir) . '/outside-note.txt';file_put_contents($alias, 'private outside');
symlink($alias, $rootDir . '/works/alias.txt');
$denied = false;
try { $registry->getTool('converters')->handle($container, ['path' => 'works/alias.txt'], $context($rootRead['token'])); }
catch (RuntimeException $error) { $denied = true; }
$check('symlink path denied', $denied);
$childNode = $rootDir . '/works/child-node';
mkdir($childNode);
file_put_contents($childNode . '/poff.node.json', '{}');
file_put_contents($childNode . '/private.txt', 'child Node content');
$check('child Node boundary denied by credential path policy', !mcpStreamablePathAllowed($rootDir, $rootRead['credential'], 'works/child-node/private.txt'));
$denied = false;
try { $registry->getTool('converters')->handle($container, ['path' => 'works/child-node/private.txt'], $context($rootRead['token'])); }
catch (RuntimeException $error) { $denied = true; }
$check('MCP callback cannot cross into child Node', $denied);
file_put_contents($rootDir . '/poff/named-source.txt', 'copy content');
$copyToken = $store->issue('mcp', ['write'], ['poff/named-source.txt', 'poff/named-copy']);
$registry->getTool('create')->handle($container, ['dest' => 'named-copy', 'path' => 'named-source.txt'], $context($copyToken['token']));
$check('copy source uses poff-relative authorization', file_get_contents($rootDir . '/poff/named-copy') === 'copy content');
$wrongCopy = $store->issue('mcp', ['write'], ['named-source.txt', 'poff/forbidden-copy']);
$denied = false;
try { $registry->getTool('create')->handle($container, ['dest' => 'forbidden-copy', 'path' => 'named-source.txt'], $context($wrongCopy['token'])); }
catch (RuntimeException $error) { $denied = true; }
$check('unprefixed copy source does not authorize poff sibling', $denied && !file_exists($rootDir . '/poff/forbidden-copy'));
$denied = false;
try { $registry->getTool('create')->handle($container, ['dest' => 'normalization alias'], $context($write['token'])); }
catch (RuntimeException $error) { $denied = true; }
$check('write normalization cannot escape exact scope', $denied && !file_exists($rootDir . '/poff/normalization-alias'));
$denied = false;
try {
    mcpStreamableRunTool($rootDir, 'converters', ['path' => 'works/note.txt'], $context($rootRead['token']), static function (): never { throw new RuntimeException('fixture operation error'); });
} catch (RuntimeException $error) { $denied = $error->getMessage() === 'fixture operation error'; }
$check('authority cleared after exception', $denied && !isset($GLOBALS['__poff_mcp_tool_authority']));
$sessionToken = $store->issue('mcp');
$secondSessionToken = $store->issue('mcp');
$sessionResponse = $middleware($context($sessionToken['token'])->request, static fn() => new Response(200, ['Mcp-Session-Id' => 'bound-fixture-session']));
$check('new transport session bound', $sessionResponse->getStatusCode() === 200);
$ownSessionRequest = $context($sessionToken['token'])->request->withHeader('Mcp-Session-Id', 'bound-fixture-session');
$otherSessionRequest = $context($secondSessionToken['token'])->request->withHeader('Mcp-Session-Id', 'bound-fixture-session');
$check('own session request allowed', $middleware($ownSessionRequest, static fn() => new Response(200))->getStatusCode() === 200);
$check('cross credential session denied', $middleware($otherSessionRequest, static fn() => new Response(200))->getStatusCode() === 401);
$check('unknown session denied', $middleware($ownSessionRequest->withHeader('Mcp-Session-Id','unknown'), static fn() => new Response(200))->getStatusCode() === 401);
$streamToken = $store->issue('mcp');
$openResponses = [];
for ($index = 0; $index < MCP_STREAMABLE_MAX_SSE_STREAMS; $index++) {
    $stream = new React\Stream\ThroughStream();
    $openResponses[] = mcpStreamableCredentialBoundResponse(
        new Response(200, ['Content-Type' => 'text/event-stream'], $stream), $rootDir, $streamToken['token']
    );
}
$extraStream = new React\Stream\ThroughStream();
$excessResponse = mcpStreamableCredentialBoundResponse(
    new Response(200, ['Content-Type' => 'text/event-stream'], $extraStream), $rootDir, $streamToken['token']
);
$check('open SSE count is capped', $excessResponse->getStatusCode() === 503);
foreach ($openResponses as $openResponse) $openResponse->getBody()->close();

foreach (['revocation', 'expiration'] as $mode) {
    $active = $store->issue('mcp', ['read'], [''], $mode === 'expiration' ? 1 : 60);
    $stream = new React\Stream\ThroughStream();
    $response = mcpStreamableCredentialBoundResponse(new Response(200, ['Content-Type' => 'text/event-stream'], $stream), $rootDir, $active['token']);
    $loop = React\EventLoop\Loop::get();
    $closed = false;
    $response->getBody()->on('close', static function () use (&$closed, $loop): void { $closed = true; $loop->stop(); });
    if ($mode === 'revocation') $store->revoke($active['credential']['id']);
    $safety = $loop->addTimer(3.0, static function () use ($loop): void { $loop->stop(); });
    $loop->run();
    $loop->cancelTimer($safety);
    $closedByCredential = $closed;
    $response->getBody()->close();
    $check('open SSE closes on ' . $mode, $closedByCredential);
}
echo json_encode(['checks' => $checks]);
