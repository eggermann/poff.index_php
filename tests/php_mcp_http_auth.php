<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/mcp/vendor/autoload.php';
require_once __DIR__ . '/../src/mcp/http-auth.php';

use PhpMcp\Server\Transports\StreamableHttpServerTransport;
use React\Http\Message\Response;
use React\Http\Message\ServerRequest;
use React\Promise\PromiseInterface;
use React\Promise\Deferred;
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

    $admission = mcpStreamableAdmissionMiddleware(1);
    $pending = new Deferred();
    $first = $admission($asyncRequest, static fn() => $pending->promise());
    $rejected = $admission($asyncRequest, static fn() => new Response(200));
    mcpHttpAuthAssert($rejected instanceof Response && $rejected->getStatusCode() === 503, 'Excess MCP work must be rejected instead of queued.');
    $pending->resolve(new Response(200));
    $first->then(static function (): void {});
    $afterRelease = $admission($asyncRequest, static fn() => new Response(200));
    mcpHttpAuthAssert($afterRelease instanceof Response && $afterRelease->getStatusCode() === 200, 'Completed requests must release admission capacity.');

    $admit = mcpStreamableAdmissionMiddleware();
    $pendingOne = new Deferred();
    $pendingTwo = new Deferred();
    $one = $admit($asyncRequest, static fn() => $pendingOne->promise());
    $two = $admit($asyncRequest, static fn() => $pendingTwo->promise());
    mcpHttpAuthAssert($one instanceof PromiseInterface && $two instanceof PromiseInterface, 'Two requests should fit the default listener budget.');
    $overflow = $admit($asyncRequest, static fn() => throw new LogicException('Excess work dispatched.'));
    mcpHttpAuthAssert($overflow->getStatusCode() === 503 && $overflow->getHeaderLine('Retry-After') === '1',
        'A third request must receive an immediate retry response.');
    $failure = new RuntimeException('Synthetic tool failure');
    $seen = null;
    $one->catch(static function (Throwable $error) use (&$seen): void { $seen = $error; });
    $pendingOne->reject($failure);
    mcpHttpAuthAssert($seen === $failure, 'The admission layer must preserve asynchronous failure.');
    try {
        $admit($asyncRequest, static fn() => throw $failure);
        throw new LogicException('Rejected promise did not release capacity.');
    } catch (RuntimeException $error) {
        mcpHttpAuthAssert($error === $failure, 'The admission layer must preserve synchronous failure.');
    }
    $replacement = new Deferred();
    $retry = $admit($asyncRequest, static fn() => $replacement->promise());
    mcpHttpAuthAssert($retry instanceof PromiseInterface, 'Synchronous failure must release capacity.');
    $stillFull = $admit($asyncRequest, static fn() => new Response(200));
    mcpHttpAuthAssert($stillFull->getStatusCode() === 503, 'A failed request must only release its own slot.');
    $pendingTwo->resolve(new Response(200));
    $replacement->resolve(new Response(200));

    $batchLimit = mcpStreamableBatchLimitMiddleware(2);
    $batchBody = json_encode([['jsonrpc' => '2.0'], ['jsonrpc' => '2.0'], ['jsonrpc' => '2.0']]);
    $batchRequest = new ServerRequest('POST', 'http://127.0.0.1:8080/mcp', [], $batchBody);
    $batchDispatched = false;
    $batchResponse = $batchLimit($batchRequest, static function () use (&$batchDispatched): Response {
        $batchDispatched = true;
        return new Response(200);
    });
    mcpHttpAuthAssert($batchResponse instanceof Response && $batchResponse->getStatusCode() === 413 && !$batchDispatched, 'Oversized JSON-RPC batches must be denied before dispatch.');
    $nestedBatch = '[{"items":[1,{"value":","}]},{"text":"comma, bracket ] brace }"}]';
    mcpHttpAuthAssert(mcpStreamableJsonBatchCount($nestedBatch, 2) === 2, 'Batch counting must ignore nested separators and delimiters inside strings.');
    mcpHttpAuthAssert(mcpStreamableJsonBatchCount($nestedBatch) === 2, 'The default JSON limit must accept two entries.');
    mcpHttpAuthAssert(mcpStreamableJsonBatchCount('[{},{},{},{}]') === 3, 'Default counting must stop on the first excess entry.');
    mcpHttpAuthAssert(mcpStreamableJsonBatchCount($nestedBatch, 1) === 2, 'Batch counting must stop as soon as the request limit is exceeded.');
    mcpHttpAuthAssert(mcpStreamableJsonBatchCount('[]  ', 2) === 0, 'Empty top-level batches must count as empty.');
    mcpHttpAuthAssert(mcpStreamableJsonBatchCount('[1,,2]', 2) === null, 'Malformed batches must be left for the protocol parser.');
    mcpHttpAuthAssert(mcpStreamableJsonBatchCount('{"items":[1,2]}', 2) === null, 'A JSON object must not be mistaken for a batch.');

    putenv('MCP_JSON=1');
    $jsonBatchLimit = mcpStreamableBatchLimitMiddleware();
    $jsonBatchRequest = new ServerRequest('POST', 'http://127.0.0.1:8080/mcp', [], json_encode([
        ['jsonrpc' => '2.0'],
        ['jsonrpc' => '2.0'],
    ]));
    $jsonBatchDispatched = false;
    $jsonBatchResponse = $jsonBatchLimit($jsonBatchRequest, static function () use (&$jsonBatchDispatched): Response {
        $jsonBatchDispatched = true;
        return new Response(200);
    });
    mcpHttpAuthAssert($jsonBatchResponse instanceof Response && $jsonBatchResponse->getStatusCode() === 200 && $jsonBatchDispatched, 'JSON mode must admit two bounded tool results.');
    $jsonOverBatchRequest = new ServerRequest('POST', 'http://127.0.0.1:8080/mcp', [], json_encode([
        ['jsonrpc' => '2.0'],
        ['jsonrpc' => '2.0'],
        ['jsonrpc' => '2.0'],
    ]));
    $jsonOverBatchDispatched = false;
    $jsonOverBatchResponse = $jsonBatchLimit($jsonOverBatchRequest, static function () use (&$jsonOverBatchDispatched): Response {
        $jsonOverBatchDispatched = true;
        return new Response(200);
    });
    mcpHttpAuthAssert($jsonOverBatchResponse instanceof Response && $jsonOverBatchResponse->getStatusCode() === 413 && !$jsonOverBatchDispatched, 'JSON batches above the aggregate result budget must be rejected before dispatch.');

    putenv('MCP_JSON=0');
    $sseBatchLimit = mcpStreamableBatchLimitMiddleware();
    $sseBatchRequest = new ServerRequest('POST', 'http://127.0.0.1:8080/mcp', [], json_encode([
        ['jsonrpc' => '2.0'],
        ['jsonrpc' => '2.0'],
    ]));
    $sseBatchDispatched = false;
    $sseBatchResponse = $sseBatchLimit($sseBatchRequest, static function () use (&$sseBatchDispatched): Response {
        $sseBatchDispatched = true;
        return new Response(200);
    });
    mcpHttpAuthAssert($sseBatchResponse instanceof Response && $sseBatchResponse->getStatusCode() === 413 && !$sseBatchDispatched, 'SSE mode must reject multi-request batches before any operation can run.');
    putenv('MCP_JSON');

    $smallResponse = mcpStreamableBoundedResponse(new Response(200, [], 'small'), 5);
    mcpHttpAuthAssert($smallResponse->getStatusCode() === 200, 'Responses within the configured byte limit must pass through.');
    $oversizedResponse = mcpStreamableBoundedResponse(new Response(200, [], 'oversized'), 5);
    mcpHttpAuthAssert($oversizedResponse->getStatusCode() === 413, 'Known-length responses above the configured byte limit must fail closed.');
    mcpHttpAuthAssert(str_contains((string) $oversizedResponse->getBody(), 'maxBytes'), 'Oversized response must include the configured limit.');

    $unknownLengthBody = new React\Stream\ThroughStream();
    $unknownLengthResponse = mcpStreamableBoundedResponse(new Response(200, ['Content-Type' => 'application/json'], $unknownLengthBody), 5);
    mcpHttpAuthAssert($unknownLengthResponse->getStatusCode() === 413, 'Unknown-length non-SSE responses must fail closed.');
    mcpHttpAuthAssert(!$unknownLengthBody->isReadable(), 'Unknown-length non-SSE response streams must close before returning the rejection.');

    $sseBody = new React\Stream\ThroughStream();
    $sseResponse = mcpStreamableBoundedResponse(new Response(200, ['Content-Type' => 'text/event-stream'], $sseBody), 5);
    mcpHttpAuthAssert($sseBody->isReadable(), 'SSE streams within the cumulative byte limit must remain open.');
    $sseBody->write('1234');
    mcpHttpAuthAssert($sseBody->isReadable(), 'SSE streams must remain open at the exact cumulative byte limit.');
    $sseBody->write('67');
    mcpHttpAuthAssert(!$sseBody->isReadable(), 'SSE streams must close after exceeding the cumulative byte limit.');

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
