<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/http-tool-auth.php';

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;

const MCP_STREAMABLE_TOOL_RESULT_MAX_BYTES = 15728640;
const MCP_STREAMABLE_REQUEST_MAX_BYTES = 33554432;
// Keep a whole batch within known response bounds before any operation runs.
// An SSE stream can only be closed after its byte limit is crossed. Admit one request.
const MCP_STREAMABLE_JSON_BATCH_MAX_REQUESTS = 2;
const MCP_STREAMABLE_SSE_BATCH_MAX_REQUESTS = 1;
const MCP_STREAMABLE_SSE_MAX_RESPONSE_BYTES = 33554432;
const MCP_STREAMABLE_CONCURRENT_REQUESTS = 2;
const MCP_STREAMABLE_MAX_SSE_STREAMS = 8;
const MCP_STREAMABLE_SSE_MAX_SECONDS = 900;

/** Refuse excess work immediately instead of retaining an unbounded queue. */
function mcpStreamableAdmissionMiddleware(int $maximum = MCP_STREAMABLE_CONCURRENT_REQUESTS): callable
{
    $active = 0;
    return static function (ServerRequestInterface $request, callable $next) use (&$active, $maximum) {
        if ($active >= $maximum) {
            // Admission precedes body buffering. Do not reuse a connection with unread request bytes.
            return new Response(503, [
                'Cache-Control' => 'no-store',
                'Connection' => 'close',
                'Retry-After' => '1',
            ], 'MCP request capacity is full.');
        }

        $active++;
        try {
            $response = $next($request);
        } catch (Throwable $error) {
            $active--;
            throw $error;
        }

        $release = static function () use (&$active): void {
            $active = max(0, $active - 1);
        };
        return $response instanceof PromiseInterface ? $response->finally($release) : (function () use ($response, $release) {
            $release();
            return $response;
        })();
    };
}

/** Reject oversized JSON-RPC batches after bounded body buffering, before MCP dispatch. */
function mcpStreamableBatchLimitMiddleware(?int $maximum = null): callable
{
    $maximum ??= getenv('MCP_JSON') === '1'
        ? MCP_STREAMABLE_JSON_BATCH_MAX_REQUESTS
        : MCP_STREAMABLE_SSE_BATCH_MAX_REQUESTS;

    return static function (ServerRequestInterface $request, callable $next) use ($maximum) {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return $next($request);
        }

        $body = $request->getBody()->getContents();
        $batchCount = mcpStreamableJsonBatchCount($body, $maximum);
        if ($batchCount !== null && $batchCount > $maximum) {
            return new Response(413, [
                'Cache-Control' => 'no-store',
                'Content-Type' => 'application/json; charset=utf-8',
            ], '{"error":"MCP batch exceeds the configured request count."}');
        }

        return $next($request->withBody(new React\Http\Io\BufferedBody($body)));
    };
}

/** Count top-level JSON array entries without decoding a duplicate request tree. */
function mcpStreamableJsonBatchCount(string $body, int $stopAfter = MCP_STREAMABLE_JSON_BATCH_MAX_REQUESTS): ?int
{
    $length = strlen($body);
    $index = strspn($body, " \t\r\n");
    if ($index >= $length || $body[$index] !== '[') {
        return null;
    }

    $index++;
    $index += strspn($body, " \t\r\n", $index);
    if ($index < $length && $body[$index] === ']') {
        $index++;
        return ($index + strspn($body, " \t\r\n", $index)) === $length ? 0 : null;
    }

    $count = 0;
    $stack = [];
    $inString = false;
    $escaped = false;
    $hasEntry = false;

    for (; $index < $length; $index++) {
        $character = $body[$index];
        if ($inString) {
            if ($escaped) {
                $escaped = false;
            } elseif ($character === '\\') {
                $escaped = true;
            } elseif ($character === '"') {
                $inString = false;
            }
            continue;
        }

        if ($character === '"') {
            $inString = true;
            $hasEntry = true;
            continue;
        }
        if ($character === '[' || $character === '{') {
            $stack[] = $character === '[' ? ']' : '}';
            if (count($stack) > 512) {
                return null;
            }
            $hasEntry = true;
            continue;
        }
        if ($character === '}' || $character === ']') {
            if ($stack !== []) {
                if (array_pop($stack) !== $character) {
                    return null;
                }
                continue;
            }
            if ($character !== ']' || !$hasEntry) {
                return null;
            }
            $count++;
            if ($count > $stopAfter) {
                return $count;
            }
            $index++;
            return ($index + strspn($body, " \t\r\n", $index)) === $length ? $count : null;
        }
        if ($character === ',') {
            if ($stack !== []) {
                continue;
            }
            if (!$hasEntry) {
                return null;
            }
            $count++;
            if ($count > $stopAfter) {
                return $count;
            }
            $hasEntry = false;
            $index++;
            $index += strspn($body, " \t\r\n", $index);
            if ($index >= $length || $body[$index] === ']' || $body[$index] === ',') {
                return null;
            }
            $index--;
            continue;
        }
        if ($character === ' ' || $character === "\t" || $character === "\r" || $character === "\n") {
            continue;
        }
        $hasEntry = true;
    }

    return null;
}

/**
 * Authenticate each Streamable MCP HTTP request with its Node-bound MCP credential.
 * Browser origins must be listed in POFF_MCP_ALLOWED_ORIGINS as a JSON array.
 */
function mcpStreamableHttpAuthMiddleware(?string $rootDir = null): callable
{
    return static function (ServerRequestInterface $request, callable $next) use ($rootDir) {
        $origin = trim($request->getHeaderLine('Origin'));
        $allowedOrigin = $origin === '' ? null : mcpStreamableAllowedOrigin($origin);
        if ($origin !== '' && $allowedOrigin === null) {
            return new Response(403, ['Cache-Control' => 'no-store', 'Connection' => 'close'], 'Origin denied.');
        }

        if (strtoupper($request->getMethod()) === 'OPTIONS') {
            if ($allowedOrigin === null) {
                return new Response(403, ['Cache-Control' => 'no-store', 'Connection' => 'close'], 'Origin denied.');
            }

            return mcpStreamableCorsResponse(new Response(204), $allowedOrigin);
        }

        $expectedToken = trim((string) getenv('POFF_MCP_EDITOR_AUTH_TOKEN'));
        $authorization = trim($request->getHeaderLine('Authorization'));
        $matched = preg_match('/^Bearer\s+([^\s,]+)$/iD', $authorization, $matches) === 1;
        $versioned = $matched && PoffCredentials::isVersioned($matches[1]);
        $valid = false;
        if ($rootDir !== null) {
            $valid = mcpStreamableRequestCredential($rootDir, $request) !== null;
        } elseif (!$versioned && cmsLegacyTokenAuthAllowed() && getenv('POFF_MCP_ALLOW_LEGACY_AUTH') !== '0') {
            // Compatibility for embedding callers without Node context. The
            // actual Streamable server always supplies its trusted Node root.
            $valid = strlen($expectedToken) >= 32 && $matched && hash_equals($expectedToken, $matches[1]);
        }
        if (!$valid) {
            $configured = $rootDir !== null || strlen($expectedToken) >= 32;
            return mcpStreamableCorsResponse(new Response($configured ? 401 : 503, [
                'Cache-Control' => 'no-store',
                'WWW-Authenticate' => 'Bearer realm="pageoff-mcp"',
            ], $configured ? 'Bearer token required.' : 'Streamable MCP authentication is not configured.'), $allowedOrigin);
        }

        $sessionId = trim($request->getHeaderLine('Mcp-Session-Id'));
        if ($versioned && $rootDir !== null && $sessionId !== ''
            && !cmsEditorCredentialStore($rootDir)->allowsMcpSession($matches[1], $sessionId)) {
            return mcpStreamableCorsResponse(new Response(401, ['Cache-Control' => 'no-store'], 'MCP session credential mismatch.'), $allowedOrigin);
        }

        if (mcpStreamableRequestExceedsLimit($request)) {
            return mcpStreamableCorsResponse(new Response(413, [
                'Cache-Control' => 'no-store',
                'Content-Type' => 'application/json; charset=utf-8',
            ], '{"error":"MCP request exceeds configured size limit."}'), $allowedOrigin);
        }

        $transform = static function (ResponseInterface $response) use ($allowedOrigin, $rootDir, $versioned, $matches): ResponseInterface {
            if ($versioned && $rootDir !== null) {
                $response = mcpStreamableCredentialBoundResponse($response, $rootDir, $matches[1]);
            }
            return mcpStreamableCorsResponse(mcpStreamableBoundedResponse($response), $allowedOrigin);
        };
        $response = $next($request);
        if ($response instanceof PromiseInterface) {
            return $response->then(
                static function ($resolved) use ($transform) {
                    if (!$resolved instanceof ResponseInterface) {
                        return $resolved;
                    }

                    return $transform($resolved);
                }
            );
        }

        if (!$response instanceof ResponseInterface) {
            return $response;
        }

        return $transform($response);
    };
}

/** Bound new sessions and close open SSE when their credential stops working. */
function mcpStreamableCredentialBoundResponse(ResponseInterface $response, string $rootDir, string $token): ResponseInterface
{
    $store = cmsEditorCredentialStore($rootDir);
    $credential = $store->validate($token, 'mcp');
    if ($credential === null) {
        $response->getBody()->close();
        return new Response(401, ['Cache-Control' => 'no-store'], 'MCP credential expired or revoked.');
    }
    $sessionId = trim($response->getHeaderLine('Mcp-Session-Id'));
    if ($sessionId !== '' && !$store->bindMcpSession($token, $sessionId)) {
        $response->getBody()->close();
        return new Response(503, ['Cache-Control' => 'no-store'], 'MCP session binding unavailable.');
    }
    $body = $response->getBody();
    if ($body instanceof React\Stream\ReadableStreamInterface
        && $body->isReadable() && str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/event-stream')) {
        static $activeStreams = 0;
        if ($activeStreams >= MCP_STREAMABLE_MAX_SSE_STREAMS) {
            $body->close();
            return new Response(503, ['Cache-Control' => 'no-store'], 'MCP stream capacity is full.');
        }

        $activeStreams++;
        $loop = React\EventLoop\Loop::get();
        $lifetimeTimer = $loop->addTimer(MCP_STREAMABLE_SSE_MAX_SECONDS, static function () use ($body): void {
            $body->close();
        });
        $timer = $loop->addPeriodicTimer(1.0, static function () use ($store, $token, $body): void {
            if ($store->validate($token, 'mcp') === null) {
                $body->close();
            }
        });
        $released = false;
        $cancel = static function () use (&$released, &$activeStreams, $loop, $timer, $lifetimeTimer): void {
            if ($released) return;
            $released = true;
            $activeStreams = max(0, $activeStreams - 1);
            $loop->cancelTimer($timer);
            $loop->cancelTimer($lifetimeTimer);
        };
        $body->on('close', $cancel);
        $body->on('end', $cancel);
    }
    return $response;
}

function mcpStreamableRequestExceedsLimit(ServerRequestInterface $request, int $maxBytes = MCP_STREAMABLE_REQUEST_MAX_BYTES): bool
{
    $declaredLength = trim($request->getHeaderLine('Content-Length'));
    if ($declaredLength !== '' && ctype_digit($declaredLength) && (float) $declaredLength > $maxBytes) {
        return true;
    }

    $bodySize = $request->getBody()->getSize();
    return is_int($bodySize) && $bodySize > $maxBytes;
}

/** Bound buffered responses and cumulative bytes from each live SSE response. */
function mcpStreamableBoundedResponse(ResponseInterface $response, int $maxBytes = MCP_STREAMABLE_SSE_MAX_RESPONSE_BYTES): ResponseInterface
{
    $body = $response->getBody();
    if ($body instanceof React\Stream\ReadableStreamInterface
        && $body->isReadable()
        && str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/event-stream')) {
        $streamedBytes = 0;
        $body->on('data', static function (string $chunk) use (&$streamedBytes, $body, $maxBytes): void {
            $streamedBytes += strlen($chunk);
            if ($streamedBytes > $maxBytes && $body->isReadable()) {
                $body->close();
            }
        });
        return $response;
    }

    $size = $body->getSize();
    if ($size !== null && $size <= $maxBytes) {
        return $response;
    }

    if ($size === null
        && $body instanceof React\Stream\ReadableStreamInterface
        && $body->isReadable()) {
        $body->close();
    }

    return new Response(413, [
        'Cache-Control' => 'no-store',
        'Content-Type' => 'application/json; charset=utf-8',
    ], json_encode([
        'error' => 'MCP response exceeds configured size limit.',
        'maxBytes' => $maxBytes,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
}

/** Reject tool values before php-mcp turns them into a large serialized body. */
function mcpStreamableAssertBoundedToolResult(mixed $result, ?int $maxBytes = null): mixed
{
    $maxBytes ??= MCP_STREAMABLE_TOOL_RESULT_MAX_BYTES;
    $size = mcpStreamableJsonPrettySize($result, 0, $maxBytes);
    if ($size > $maxBytes) {
        throw new LengthException('MCP tool result exceeds the configured size limit.');
    }

    return $result;
}

/** Count pretty-printed JSON bytes without building one large serialized string. */
function mcpStreamableJsonPrettySize(mixed $value, int $depth, int $maxBytes, bool $object = false): int
{
    if ($depth > 64) {
        return $maxBytes + 1;
    }

    if ($value instanceof JsonSerializable) {
        return mcpStreamableJsonPrettySize($value->jsonSerialize(), $depth + 1, $maxBytes);
    }

    if (is_object($value)) {
        return mcpStreamableJsonPrettySize(get_object_vars($value), $depth, $maxBytes, true);
    }

    if (!is_array($value)) {
        if (is_string($value)) {
            return mcpStreamableJsonStringSize($value, $maxBytes);
        }

        $encoded = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return strlen($encoded);
    }

    if ($value === []) {
        return 2;
    }

    $isList = !$object && array_is_list($value);
    $size = 2;
    $index = 0;
    $count = count($value);
    foreach ($value as $key => $child) {
        $size += 1 + (4 * ($depth + 1)); // newline and pretty indentation
        if (!$isList) {
            $size += mcpStreamableJsonStringSize((string) $key, $maxBytes) + 2; // key, colon and space
        }
        $size += mcpStreamableJsonPrettySize($child, $depth + 1, $maxBytes);
        if ($size > $maxBytes) {
            return $maxBytes + 1;
        }
        if (++$index < $count) {
            $size++;
        }
    }

    return $size + 1 + (4 * $depth); // closing newline and indentation
}

function mcpStreamableJsonStringSize(string $value, int $maxBytes): int
{
    $length = strlen($value);
    if ($length > $maxBytes) {
        return $maxBytes + 1;
    }

    if (preg_match('//u', $value) !== 1) {
        return min($maxBytes + 1, ($length * 6) + 2);
    }

    $size = 2; // surrounding quotes
    for ($index = 0; $index < $length; $index++) {
        $byte = ord($value[$index]);
        if ($byte === 0x22 || $byte === 0x5c || $byte === 0x08 || $byte === 0x09 || $byte === 0x0a || $byte === 0x0c || $byte === 0x0d) {
            $size += 2;
        } elseif ($byte < 0x20) {
            $size += 6;
        } else {
            $size++;
        }
        if ($size > $maxBytes) {
            return $maxBytes + 1;
        }
    }

    return $size;
}

function mcpStreamableCorsResponse(ResponseInterface $response, ?string $origin): ResponseInterface
{
    // Early rejection deliberately precedes body buffering. Do not reuse a
    // connection with unread request bytes (React's streaming parser would
    // otherwise interpret them as the next request line).
    if ($response->getStatusCode() >= 400 || $response->getStatusCode() === 204) {
        $response = $response->withHeader('Connection', 'close');
    }
    if ($origin === null) {
        return $response
            ->withoutHeader('Access-Control-Allow-Origin')
            ->withoutHeader('Access-Control-Allow-Methods')
            ->withoutHeader('Access-Control-Allow-Headers');
    }

    return $response
        ->withHeader('Access-Control-Allow-Origin', $origin)
        ->withHeader('Access-Control-Allow-Methods', 'GET, POST, DELETE, OPTIONS')
        ->withHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type, Mcp-Session-Id, Last-Event-ID, Mcp-Protocol-Version')
        ->withHeader('Vary', 'Origin');
}

function mcpStreamableAllowedOrigin(string $origin): ?string
{
    $candidate = mcpStreamableNormalizeOrigin($origin);
    if ($candidate === null) {
        return null;
    }

    $configured = json_decode((string) getenv('POFF_MCP_ALLOWED_ORIGINS'), true);
    if (!is_array($configured) || !array_is_list($configured)) {
        return null;
    }

    foreach ($configured as $entry) {
        if (is_string($entry) && mcpStreamableNormalizeOrigin($entry) === $candidate) {
            return $candidate;
        }
    }

    return null;
}

function mcpStreamableNormalizeOrigin(string $origin): ?string
{
    $parts = parse_url(trim($origin));
    if (!is_array($parts)
        || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || !isset($parts['host'])
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])
        || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
        return null;
    }

    $scheme = strtolower((string) $parts['scheme']);
    $host = strtolower(rtrim((string) $parts['host'], '.'));
    if ($host === '' || preg_match('/[\x00-\x20\\\\]/', $host)) {
        return null;
    }

    $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    if ($port < 1 || $port > 65535) {
        return null;
    }

    $displayHost = str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host;
    $defaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
    return $scheme . '://' . $displayHost . ($defaultPort ? '' : ':' . $port);
}
