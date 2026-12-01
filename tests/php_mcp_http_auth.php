<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/mcp/vendor/autoload.php';
require_once __DIR__ . '/../src/mcp/http-auth.php';

use PhpMcp\Server\Transports\StreamableHttpServerTransport;
use React\Http\Message\Response;
use React\Http\Message\ServerRequest;
use React\Promise\PromiseInterface;
use function React\Promise\resolve;

function mcpHttpAuthAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function mcpHttpAuthRequest(callable $middleware, string $method, array $headers = [], string $query = ''): array
{
    $handlerCalled = false;
    $request = new ServerRequest($method, 'http://127.0.0.1:8080/mcp' . $query, $headers);
    $response = $middleware($request, static function () use (&$handlerCalled): Response {
        $handlerCalled = true;
        return new Response(200, ['Access-Control-Allow-Origin' => '*'], 'ok');
    });

    mcpHttpAuthAssert($response instanceof Response, 'Middleware returned an unexpected response type.');
    return [$response, $handlerCalled];
}

try {
    putenv('POFF_MCP_EDITOR_AUTH_TOKEN=pageoff-test-token-with-more-than-thirty-two-bytes');
    putenv('POFF_MCP_ALLOWED_ORIGINS=["https://editor.example.test"]');
    $middleware = mcpStreamableHttpAuthMiddleware();

    [$valid, $validHandlerCalled] = mcpHttpAuthRequest($middleware, 'POST', [
        'Authorization' => 'Bearer pageoff-test-token-with-more-than-thirty-two-bytes',
    ]);
    mcpHttpAuthAssert($valid->getStatusCode() === 200 && $validHandlerCalled, 'A valid bearer token should reach MCP.');
    mcpHttpAuthAssert(!$valid->hasHeader('Access-Control-Allow-Origin'), 'Requests without Origin must not retain wildcard CORS.');

    [$missing, $missingHandlerCalled] = mcpHttpAuthRequest($middleware, 'POST');
    mcpHttpAuthAssert($missing->getStatusCode() === 401 && !$missingHandlerCalled, 'A missing bearer token must be denied before MCP.');

    [$queryToken, $queryTokenHandlerCalled] = mcpHttpAuthRequest($middleware, 'POST', [], '?authToken=pageoff-test-token-with-more-than-thirty-two-bytes');
    mcpHttpAuthAssert($queryToken->getStatusCode() === 401 && !$queryTokenHandlerCalled, 'A token in the URL must not authenticate a request.');

    [$invalid, $invalidHandlerCalled] = mcpHttpAuthRequest($middleware, 'POST', [
        'Authorization' => 'Bearer invalid-token',
    ]);
    mcpHttpAuthAssert($invalid->getStatusCode() === 401 && !$invalidHandlerCalled, 'An invalid bearer token must be denied before MCP.');

    [$allowedOrigin, $allowedOriginHandlerCalled] = mcpHttpAuthRequest($middleware, 'POST', [
        'Authorization' => 'Bearer pageoff-test-token-with-more-than-thirty-two-bytes',
        'Origin' => 'https://EDITOR.example.test:443',
    ]);
    mcpHttpAuthAssert($allowedOrigin->getStatusCode() === 200 && $allowedOriginHandlerCalled, 'An allowlisted origin and valid bearer should reach MCP.');
    mcpHttpAuthAssert($allowedOrigin->getHeaderLine('Access-Control-Allow-Origin') === 'https://editor.example.test', 'Allowed CORS must reflect the normalized exact origin.');

    [$oversizedPost, $oversizedPostHandlerCalled] = mcpHttpAuthRequest($middleware, 'POST', [
        'Authorization' => 'Bearer pageoff-test-token-with-more-than-thirty-two-bytes',
        'Content-Length' => (string) (MCP_STREAMABLE_REQUEST_MAX_BYTES + 1),
    ]);
    mcpHttpAuthAssert($oversizedPost->getStatusCode() === 413 && !$oversizedPostHandlerCalled, 'Oversized declared request bodies must be rejected before body buffering or MCP dispatch.');

    $asyncRequest = new ServerRequest('POST', 'http://127.0.0.1:8080/mcp', [
        'Authorization' => 'Bearer pageoff-test-token-with-more-than-thirty-two-bytes',
        'Origin' => 'https://editor.example.test',
    ]);
    $asyncResponse = null;
    $asyncResult = $middleware($asyncRequest, static fn() => resolve(new Response(200, ['Access-Control-Allow-Origin' => '*'], 'ok')));
    mcpHttpAuthAssert($asyncResult instanceof PromiseInterface, 'Middleware must preserve the asynchronous HTTP response.');
    $asyncResult->then(static function ($response) use (&$asyncResponse): void {
        $asyncResponse = $response;
    });
    mcpHttpAuthAssert($asyncResponse instanceof Response, 'Asynchronous downstream response was not transformed.');
    mcpHttpAuthAssert($asyncResponse->getHeaderLine('Access-Control-Allow-Origin') === 'https://editor.example.test', 'Asynchronous responses must reflect only the allowed origin.');

    $smallResponse = mcpStreamableBoundedResponse(new Response(200, [], 'small'), 5);
    mcpHttpAuthAssert($smallResponse->getStatusCode() === 200, 'Responses within the configured byte limit must pass through.');
    $oversizedResponse = mcpStreamableBoundedResponse(new Response(200, [], 'oversized'), 5);
    mcpHttpAuthAssert($oversizedResponse->getStatusCode() === 413, 'Known-length responses above the configured byte limit must fail closed.');
    mcpHttpAuthAssert(str_contains((string) $oversizedResponse->getBody(), 'maxBytes'), 'Oversized response must include the configured limit.');

    $toolFixture = ['title' => 'Work "eins"', 'items' => ['grün', "line\nfeed"]];
    $prettyToolJson = json_encode($toolFixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    mcpHttpAuthAssert(
        mcpStreamableJsonPrettySize($toolFixture, 0, 10000) === strlen($prettyToolJson),
        'Tool payload size estimator must match php-mcp pretty JSON encoding.'
    );
    mcpHttpAuthAssert(
        mcpStreamableAssertBoundedToolResult(['ok' => true], 100)['ok'] === true,
        'Tool results within the configured byte budget must pass through.'
    );
    $oversizedToolResultRejected = false;
    try {
        mcpStreamableAssertBoundedToolResult(['payload' => str_repeat('x', 100)], 50);
    } catch (LengthException) {
        $oversizedToolResultRejected = true;
    }
    mcpHttpAuthAssert($oversizedToolResultRejected, 'Tool results above the configured byte budget must fail before transport serialization.');

    $oversizedRequest = new ServerRequest('POST', 'http://127.0.0.1:8080/mcp', [], str_repeat('x', 6));
    mcpHttpAuthAssert(mcpStreamableRequestExceedsLimit($oversizedRequest, 5), 'Known request bodies above the configured byte limit must fail before MCP parsing.');
    $declaredOversizedRequest = new ServerRequest('POST', 'http://127.0.0.1:8080/mcp', ['Content-Length' => '6'], 'x');
    mcpHttpAuthAssert(mcpStreamableRequestExceedsLimit($declaredOversizedRequest, 5), 'Oversized declared request lengths must fail even if body stream size differs.');

    [$deniedOrigin, $deniedOriginHandlerCalled] = mcpHttpAuthRequest($middleware, 'POST', [
        'Authorization' => 'Bearer pageoff-test-token-with-more-than-thirty-two-bytes',
        'Origin' => 'https://editor.example.test.attacker.invalid',
    ]);
    mcpHttpAuthAssert($deniedOrigin->getStatusCode() === 403 && !$deniedOriginHandlerCalled, 'An unlisted origin must be denied before MCP.');

    [$preflight, $preflightHandlerCalled] = mcpHttpAuthRequest($middleware, 'OPTIONS', [
        'Origin' => 'https://editor.example.test',
        'Access-Control-Request-Method' => 'POST',
    ]);
    mcpHttpAuthAssert($preflight->getStatusCode() === 204 && !$preflightHandlerCalled, 'An allowlisted browser preflight should complete without a bearer.');
    mcpHttpAuthAssert($preflight->getHeaderLine('Access-Control-Allow-Origin') === 'https://editor.example.test', 'Preflight must receive exact-origin CORS.');

    [$deniedPreflight, $deniedPreflightHandlerCalled] = mcpHttpAuthRequest($middleware, 'OPTIONS', [
        'Origin' => 'https://attacker.invalid',
    ]);
    mcpHttpAuthAssert($deniedPreflight->getStatusCode() === 403 && !$deniedPreflightHandlerCalled, 'An unlisted browser preflight must be denied.');

    putenv('POFF_MCP_EDITOR_AUTH_TOKEN');
    [$unconfigured, $unconfiguredHandlerCalled] = mcpHttpAuthRequest($middleware, 'POST', [
        'Authorization' => 'Bearer pageoff-test-token-with-more-than-thirty-two-bytes',
    ]);
    mcpHttpAuthAssert($unconfigured->getStatusCode() === 503 && !$unconfiguredHandlerCalled, 'Missing server credentials must fail closed.');

    $transport = new StreamableHttpServerTransport(
        host: '127.0.0.1',
        port: 0,
        middlewares: [mcpStreamableHttpAuthMiddleware()]
    );
    unset($transport);

    echo json_encode(['ok' => true], JSON_THROW_ON_ERROR) . "\n";
} finally {
    putenv('POFF_MCP_EDITOR_AUTH_TOKEN');
    putenv('POFF_MCP_ALLOWED_ORIGINS');
}
