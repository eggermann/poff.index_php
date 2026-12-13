<?php
declare(strict_types=1);

/** Trusted operator configuration only; never an HTTP root selector. */
function mcpStreamableNodeRoot(string $fallback): string
{
    $configured = trim((string) getenv('POFF_MCP_NODE_ROOT'));
    $root = realpath($configured !== '' ? $configured : $fallback);
    if (!is_string($root) || !is_dir($root)) {
        throw new RuntimeException('Invalid configured MCP Node root.');
    }
    return $root;
}

function mcpStreamablePort(): int
{
    $configured = getenv('POFF_MCP_PORT');
    if ($configured === false || $configured === '') return 8080;
    if (!ctype_digit($configured) || (int) $configured < 1 || (int) $configured > 65535) {
        throw new RuntimeException('Invalid configured MCP port.');
    }
    return (int) $configured;
}

/** Each callback revalidates its own current request, never a startup editor grant. */
function mcpStreamableRequestCredential(string $rootDir, Psr\Http\Message\ServerRequestInterface $request): ?array
{
    $origin = trim($request->getHeaderLine('Origin'));
    if ($origin !== '' && mcpStreamableAllowedOrigin($origin) === null) {
        return null;
    }
    if (preg_match('/^Bearer\s+([^\s,]+)$/iD', trim($request->getHeaderLine('Authorization')), $matches) !== 1) {
        return null;
    }
    $token = $matches[1];
    if (PoffCredentials::isVersioned($token)) {
        return cmsEditorCredentialStore($rootDir)->validate($token, 'mcp');
    }
    $expected = trim((string) getenv('POFF_MCP_EDITOR_AUTH_TOKEN'));
    $password = (string) (cmsLoadAuthConfig($rootDir)['passwordHash'] ?? '');
    if (getenv('POFF_MCP_ALLOW_LEGACY_AUTH') === '0' || !cmsLegacyTokenAuthAllowed()
        || strlen($expected) < 32 || $password === '' || !hash_equals($expected, $token)
        || !hash_equals(cmsEditorAuthToken($rootDir, $password), $token)) {
        return null;
    }
    return ['id' => 'legacy', 'audience' => 'mcp', 'scopes' => ['read', 'write', 'convert'], 'paths' => [''], 'legacy' => true];
}

function mcpStreamableToolPaths(string $tool, array $args): array
{
    return match ($tool) {
        'workprompt' => [trim(explode('|', (string) ($args['input'] ?? ''), 2)[0])],
        'create' => array_merge(['poff/' . (string) ($args['dest'] ?? '')], empty($args['path']) ? [] : ['poff/' . (string) $args['path']]),
        'convert' => [(string) ($args['source']['path'] ?? '')],
        'save_converted_work' => array_merge([(string) ($args['sourcePath'] ?? '')],
            ($args['conversion']['target']['mode'] ?? '') === 'replace-source-file' ? [] : [
                (dirname((string) ($args['sourcePath'] ?? '')) === '.' ? '' : dirname((string) ($args['sourcePath'] ?? '')) . '/')
                    . (string) ($args['conversion']['output']['name'] ?? 'converted.webp'),
            ]),
        'create_converter' => ['converters/' . (string) ($args['name'] ?? '')],
        'import_remote' => [
            (string) ($args['path'] ?? ''),
            ($args['mode'] ?? 'follow') === 'copy'
                ? trim((string) ($args['path'] ?? '') . '/' . (string) ($args['destinationName'] ?? ''), '/')
                : (string) ($args['path'] ?? ''),
        ],
        default => [(string) ($args['path'] ?? '')],
    };
}

function mcpStreamablePathAllowed(string $rootDir, array $credential, string $path): bool
{
    if (!PoffCredentials::pathAllowed($credential, $path)
        || mcpPathHasSymlinkComponent($rootDir, $path)
        || PoffFilesystemPathPolicy::crossesNodeBoundary($rootDir, $path)) {
        return false;
    }
    foreach (explode('/', $path) as $segment) {
        if (str_starts_with($segment, '.') || preg_match('/(?:\.config\.(?:json|toon)(?:\.|$)|^poff\.node\.json(?:\.|$)|^(?:auth\.config\.php|edit(?:\.not)?-?allow)$|\.(?:php[0-9]?|phtml|phar|phps|cgi|pl|fcgi|pem|key)(?:\.|$)|\.(?:bak|backup|old|orig|save|tmp|temp|swp|swo)(?:\.|$)|~$)/iD', $segment)) {
            return false;
        }
    }
    return true;
}

function mcpStreamableRunTool(string $rootDir, string $tool, array $args, ?object $context, callable $operation): mixed
{
    $required = match ($tool) {
        'export_content', 'converters', 'converter_prompt' => 'read',
        'convert' => 'convert',
        'create', 'workprompt', 'import_remote', 'save_converted_work', 'create_converter' => 'write',
        default => null,
    };
    $request = $context->request ?? null;
    $credential = $request instanceof Psr\Http\Message\ServerRequestInterface ? mcpStreamableRequestCredential($rootDir, $request) : null;
    if ($required === null || $credential === null || !in_array($required, $credential['scopes'], true)) {
        throw new RuntimeException('MCP credential does not authorize this tool.');
    }
    if (empty($credential['legacy'])) {
        // Permission checks must describe the path the owner will actually
        // write. Legacy adapters may normalize names; scoped writes require
        // canonical names so normalization cannot escape an exact file scope.
        if (($tool === 'create' && mcpSanitizeRelPath((string) ($args['dest'] ?? '')) !== ($args['dest'] ?? ''))
            || ($tool === 'create_converter' && preg_match('/^[a-z0-9_-][a-z0-9._-]*$/D', (string) ($args['name'] ?? '')) !== 1)
            || ($tool === 'save_converted_work' && ($args['conversion']['target']['mode'] ?? '') !== 'replace-source-file' && preg_match('/^[a-zA-Z0-9_](?:[a-zA-Z0-9._-]*[a-zA-Z0-9_])?\.[a-z0-9][a-z0-9_-]{0,31}$/D',
                (string) ($args['conversion']['output']['name'] ?? 'converted.webp')) !== 1)) {
            throw new RuntimeException('Scoped MCP writes require canonical destination names.');
        }
        foreach (mcpStreamableToolPaths($tool, $args) as $path) {
            if (!mcpStreamablePathAllowed($rootDir, $credential, $path)) {
                throw new RuntimeException('MCP credential does not authorize this Work path.');
            }
        }
        if ($tool === 'create' && mcpPoffDirOverride() !== null) {
            throw new RuntimeException('Scoped MCP create requires the Node-owned default poff directory.');
        }
    }
    $key = '__poff_mcp_tool_authority';
    $previous = $GLOBALS[$key] ?? null;
    $GLOBALS[$key] = ['root' => realpath($rootDir), 'credential' => $credential];
    try {
        // Existing handlers are synchronous. No shared editor token/session is
        // installed; authority is removed before another React request runs.
        return mcpStreamableAssertBoundedToolResult($operation());
    } finally {
        if ($previous === null) {
            unset($GLOBALS[$key]);
        } else {
            $GLOBALS[$key] = $previous;
        }
    }
}

function mcpStreamableScopedAccess(string $rootDir, ?string $path): ?bool
{
    $scope = $GLOBALS['__poff_mcp_tool_authority'] ?? null;
    if (!is_array($scope)) {
        return null;
    }
    if (($scope['root'] ?? null) !== realpath($rootDir)) {
        return false;
    }
    // Null means the handler is checking Node Edit Mode for an operation whose
    // actual target paths were already checked, not requesting a root write.
    return $path === null || !empty($scope['credential']['legacy'])
        || mcpStreamablePathAllowed($rootDir, $scope['credential'], $path);
}
