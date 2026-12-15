#!/usr/bin/env php
<?php
declare(strict_types=1);

chdir(dirname(__DIR__, 2)); // project root

require __DIR__ . '/../../vendor/autoload.php';
$mcpAutoload = __DIR__ . '/vendor/autoload.php';
if (is_file($mcpAutoload)) {
    require_once $mcpAutoload;
}
if (!class_exists(\PhpMcp\Server\Server::class)) {
    fwrite(STDERR, "MCP dependencies missing. Run composer install --working-dir=src/mcp.\n");
    exit(1);
}
@require_once __DIR__ . '/../includes/MediaType.php';
@require_once __DIR__ . '/../includes/Worktype.php';
@require_once __DIR__ . '/../includes/Converter.php';
@require_once __DIR__ . '/../includes/PoffConfig.php';
@require_once __DIR__ . '/../includes/NodeIdentity.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/http-auth.php';
require_once __DIR__ . '/routes/workprompt.php';
require_once __DIR__ . '/routes/create.php';
require_once __DIR__ . '/routes/remote-content.php';
require_once __DIR__ . '/routes/converters.php';
require_once __DIR__ . '/routes/convert.php';
require_once __DIR__ . '/routes/create-converter.php';
require_once __DIR__ . '/routes/converter-prompt.php';

use PhpMcp\Server\Server;
use PhpMcp\Server\Context;
use PhpMcp\Server\Transports\StreamableHttpServerTransport;
use React\Http\Middleware\RequestBodyBufferMiddleware;
use React\Http\Middleware\StreamingRequestMiddleware;

// MCP is an adapter layer for tools/agents. Core layout inheritance and
// rendering live in PoffConfig, Worktype, and viewer/render.
$runtime = mcpRuntimeContext();
$rootDir = mcpStreamableNodeRoot($runtime['rootDir']);

$server = Server::make()
    ->withServerInfo('poff-mcp', '1.0.0')
    ->withTool(
        function (Context $context, string $input) use ($rootDir) {
            return mcpStreamableRunTool($rootDir, 'workprompt', ['input' => $input], $context, static function () use ($rootDir, $input) {
                $parts = explode('|', $input, 2);
                $file = trim($parts[0] ?? '');
                $style = trim($parts[1] ?? '');
                return mcpStreamableAssertBoundedToolResult(handleWorkPrompt(mcpWorkPromptArgs($rootDir, $file, $style)));
            });
        },
        name: 'workprompt',
        description: 'Generate/override LightnCandy HBS work.layout model/template for a file. Input: "path|style prompt".'
    )
    ->withTool(
        function (Context $context, string $dest, string $path = '', string $url = '') use ($rootDir) {
            $args = compact('dest', 'path', 'url');
            return mcpStreamableRunTool($rootDir, 'create', $args, $context, static function () use ($rootDir, $args) {
                return mcpStreamableAssertBoundedToolResult(handleCreate(mcpCreateArgs($rootDir, $args)));
            });
        },
        name: 'create',
        description: 'Create entry under /poff. Required: dest (relative inside /poff). Optional: path (copy) or url (download).',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'dest' => ['type' => 'string', 'description' => 'Relative destination inside /poff'],
                'path' => ['type' => 'string', 'description' => 'Relative path to copy into /poff/{dest}'],
                'url' => ['type' => 'string', 'description' => 'URL to download into /poff/{dest}'],
            ],
            'required' => ['dest'],
        ]
    )
    ->withTool(
        function (Context $context, string $path = '', string $baseUrl = '', string $sourceId = '') use ($rootDir) {
            $args = compact('path', 'baseUrl', 'sourceId');
            return mcpStreamableRunTool($rootDir, 'export_content', $args, $context, static function () use ($rootDir, $args) {
                $resolvedBaseUrl = trim((string) ($args['baseUrl'] ?? ''));
                if ($resolvedBaseUrl === '') {
                    $resolvedBaseUrl = mcpRequestExportBaseUrl();
                }
                return mcpStreamableAssertBoundedToolResult(handleExportContent([
                    'rootDir' => $rootDir,
                    'path' => $args['path'] ?? '',
                    'baseUrl' => $resolvedBaseUrl,
                    'sourceId' => $args['sourceId'] ?? '',
                ]));
            });
        },
        name: 'export_content',
        description: 'Export a folder as normalized JSON content for remote CMS nodes. Optional: path, baseUrl, sourceId.',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'path' => ['type' => 'string', 'description' => 'Relative folder path inside the workspace root'],
                'baseUrl' => ['type' => 'string', 'description' => 'Optional public base URL for absolute viewer and asset links'],
                'sourceId' => ['type' => 'string', 'description' => 'Optional stable source id embedded in the export'],
            ],
        ]
    )
    ->withTool(
        function (Context $context, string $url, string $path = '', string $sourceId = '', bool $replace = false, string $mode = 'follow', string $destinationName = '', bool $createPlayer = false) use ($rootDir) {
            $args = compact('url', 'path', 'sourceId', 'replace', 'mode', 'destinationName', 'createPlayer');
            return mcpStreamableRunTool($rootDir, 'import_remote', $args, $context, static function () use ($rootDir, $args) {
                return mcpStreamableAssertBoundedToolResult(handleImportRemote([
                    'rootDir' => $rootDir,
                    'path' => $args['path'] ?? '',
                    'url' => $args['url'] ?? '',
                    'sourceId' => $args['sourceId'] ?? '',
                    'replace' => (bool) ($args['replace'] ?? false),
                    'mode' => $args['mode'] ?? 'follow',
                    'destinationName' => $args['destinationName'] ?? '',
                    'createPlayer' => (bool) ($args['createPlayer'] ?? false),
                ]));
            });
        },
        name: 'import_remote',
        description: 'Follow a remote export feed or copy its public files into a local folder. Required: url. Optional: path, sourceId, replace, mode, destinationName, createPlayer.',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'path' => ['type' => 'string', 'description' => 'Relative local folder path that should receive imported entries'],
                'url' => ['type' => 'string', 'description' => 'Public export-content URL to fetch'],
                'sourceId' => ['type' => 'string', 'description' => 'Optional stable source id used for imported entries'],
                'replace' => ['type' => 'boolean', 'description' => 'Replace prior imported entries from the same source id before adding the new ones'],
                'mode' => ['type' => 'string', 'enum' => ['follow', 'copy'], 'description' => 'Follow remote entries or copy their files locally'],
                'destinationName' => ['type' => 'string', 'description' => 'Folder name for a local copy'],
                'createPlayer' => ['type' => 'boolean', 'description' => 'Create a looping playlist layout when copied files include videos'],
            ],
            'required' => ['url'],
        ]
    )
    ->withTool(
        function (Context $context, string $path = '', string $mimeType = '', string $kind = '') use ($rootDir) {
            $args = compact('path', 'mimeType', 'kind');
            return mcpStreamableRunTool($rootDir, 'converters', $args, $context, static function () use ($rootDir, $args) {
                return mcpStreamableAssertBoundedToolResult(handleConverters([
                    'rootDir' => $rootDir,
                    'input' => $args,
                ]));
            });
        },
        name: 'converters',
        description: 'List poff converters available for a MIME/worktype/file extension.',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'path' => ['type' => 'string'],
                'mimeType' => ['type' => 'string'],
                'kind' => ['type' => 'string'],
            ],
        ]
    )
    ->withTool(
        function (Context $context, array $source, array $converter, array $target = []) use ($rootDir) {
            $args = compact('source', 'converter', 'target');
            return mcpStreamableRunTool($rootDir, 'convert', $args, $context, static function () use ($rootDir, $args) {
                return mcpStreamableAssertBoundedToolResult(handleConvert([
                    'rootDir' => $rootDir,
                    'payload' => $args,
                ]));
            });
        },
        name: 'convert',
        description: 'Convert a source work into a web-readable generated work payload.',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'source' => ['type' => 'object'],
                'converter' => ['type' => 'object'],
                'target' => ['type' => 'object'],
            ],
            'required' => ['source', 'converter'],
        ]
    )
    ->withTool(
        function (Context $context, string $sourcePath, array $conversion) use ($rootDir) {
            $args = compact('sourcePath', 'conversion');
            return mcpStreamableRunTool($rootDir, 'save_converted_work', $args, $context, static function () use ($rootDir, $args) {
                return mcpStreamableAssertBoundedToolResult(handleSaveConvertedWork([
                    'rootDir' => $rootDir,
                    'payload' => $args,
                ]));
            });
        },
        name: 'save_converted_work',
        description: 'Save a successful conversion response as hidden generated work beside the source.',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'sourcePath' => ['type' => 'string'],
                'conversion' => ['type' => 'object'],
            ],
            'required' => ['sourcePath', 'conversion'],
        ]
    )
    ->withTool(
        function (Context $context, string $name, string $path = '') use ($rootDir) {
            $args = compact('name', 'path');
            return mcpStreamableRunTool($rootDir, 'create_converter', $args, $context, static function () use ($rootDir, $args) {
                return mcpStreamableAssertBoundedToolResult(handleCreateConverter([
                    'rootDir' => $rootDir,
                    'path' => $args['path'] ?? '',
                    'payload' => $args,
                ]));
            });
        },
        name: 'create_converter',
        description: 'Create a new folder-backed converter app from the default starter grain. Authorization is scoped to Node Edit Mode.',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'path' => ['type' => 'string', 'description' => 'Optional relative source Work path; destination permission scope remains the Node root.'],
                'name' => ['type' => 'string', 'description' => 'Converter folder name such as convert-image'],
            ],
            'required' => ['name'],
        ]
    )
    ->withTool(
        function (Context $context, string $path = '') use ($rootDir) {
            $args = compact('path');
            return mcpStreamableRunTool($rootDir, 'converter_prompt', $args, $context, static function () use ($rootDir, $args) {
                return mcpStreamableAssertBoundedToolResult(handleConverterPrompt([
                    'rootDir' => $rootDir,
                    'path' => $args['path'] ?? '',
                ]));
            });
        },
        name: 'converter_prompt',
        description: 'Return prompt instructions and grain metadata for editing a folder-backed poff converter app.',
        inputSchema: [
            'type' => 'object',
            'properties' => [
                'path' => ['type' => 'string', 'description' => 'Relative converter folder path such as poff/converters/convert-image'],
            ],
        ]
    )
    ->build();

// Streamable HTTP transport (SSE by default). Host cannot be 0.0.0.0 per MCP spec.
$jsonMode = getenv('MCP_JSON') === '1';
$stateless = getenv('MCP_STATELESS') === '1';

$transport = new StreamableHttpServerTransport(
    '127.0.0.1',
    mcpStreamablePort(),
    'mcp',
    sslContext: null,
    enableJsonResponse: $jsonMode,
    stateless: $jsonMode ? true : $stateless, // JSON mode prefers stateless POST; SSE mode keeps false unless explicitly set
    middlewares: [
        new StreamingRequestMiddleware(), // Disable React HTTP's implicit 64 KiB cap.
        mcpStreamableAdmissionMiddleware(),
        mcpStreamableHttpAuthMiddleware($rootDir),
        new RequestBodyBufferMiddleware(MCP_STREAMABLE_REQUEST_MAX_BYTES),
        mcpStreamableBatchLimitMiddleware(),
    ]
);

$server->listen($transport);
