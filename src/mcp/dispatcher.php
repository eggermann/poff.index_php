<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/routes/workprompt.php';
require_once __DIR__ . '/routes/create.php';
require_once __DIR__ . '/routes/edit-config.php';
require_once __DIR__ . '/routes/prompt-template.php';
require_once __DIR__ . '/routes/remote-content.php';
require_once __DIR__ . '/routes/reconnect-node.php';
require_once __DIR__ . '/routes/remote-presentation.php';
require_once __DIR__ . '/routes/converters.php';
require_once __DIR__ . '/routes/convert.php';
require_once __DIR__ . '/routes/converter-network.php';
require_once __DIR__ . '/routes/create-converter.php';
require_once __DIR__ . '/routes/converter-prompt.php';
require_once __DIR__ . '/routes/style.php';

/** Shared JSON Node API only; optional Streamable MCP keeps its own tools. */
function mcpDispatchJsonRoute(
    string $route,
    string $rootDir,
    string $mcpUrl,
    ?string $poffDir,
    string $styleConfigPath
): ?array {
    // Admission precedes body decoding. Handler authorization remains mandatory.
    mcpEnforceHttpRouteMethod($route);
    switch ($route) {
        case 'workprompt':
            return handleWorkPrompt(mcpWorkPromptArgs($rootDir, mcpRouteFile(), mcpRouteStyle()));
        case 'create':
            return handleCreate(mcpCreateArgs($rootDir, [
                'dest' => mcpRouteDest(),
                'path' => mcpQueryString('path', null),
                'url' => mcpQueryString('url', null),
                'poffDir' => $poffDir,
            ]));
        case 'edit-config':
            return handleEditConfig([
                'rootDir' => $rootDir,
                'path' => mcpRoutePath(),
            ]);
        case 'prompt-template':
            return handlePromptTemplate([
                'rootDir' => $rootDir,
                'path' => mcpRoutePath(),
            ]);
        case 'export-content':
            return handleExportContent([
                'rootDir' => $rootDir,
                'path' => mcpRoutePath(),
            ]);
        case 'reconnect-node':
            return handleReconnectNode($rootDir, mcpReadRequestData(), $_SERVER['REQUEST_METHOD'] ?? 'GET');
        case 'import-remote':
            $remoteInput = mcpReadRequestData();
            return handleImportRemote([
                'rootDir' => $rootDir,
                'path' => (string) ($remoteInput['path'] ?? mcpRoutePath()),
                'url' => (string) ($remoteInput['url'] ?? (mcpQueryString('url', '') ?? '')),
                'sourceId' => (string) ($remoteInput['sourceId'] ?? (mcpQueryString('sourceId', '') ?? '')),
                'replace' => (bool) ($remoteInput['replace'] ?? in_array(strtolower(mcpQueryString('replace', '') ?? ''), ['1', 'true', 'yes'], true)),
                'mode' => (string) ($remoteInput['mode'] ?? 'follow'),
                'destinationName' => (string) ($remoteInput['destinationName'] ?? ''),
                'createPlayer' => (bool) ($remoteInput['createPlayer'] ?? false),
            ]);
        case 'remote-work-presentation':
            return handleRemoteWorkPresentation([
                'rootDir' => $rootDir,
                'input' => mcpReadRequestData(),
            ]);
        case 'converters':
            return handleConverters([
                'rootDir' => $rootDir,
                'input' => mcpConvertersInput(),
            ]);
        case 'convert':
            return handleConvert([
                'rootDir' => $rootDir,
                'payload' => mcpReadRequestData(),
            ]);
        case 'converter-offers':
            return handleConverterOffers([
                'rootDir' => $rootDir,
                'input' => mcpReadRequestData(),
            ]);
        case 'remote-converters':
            return handleRemoteConverters([
                'rootDir' => $rootDir,
                'input' => mcpReadRequestData(),
            ]);
        case 'register-node':
            return handleRegisterPoffNode([
                'rootDir' => $rootDir,
                'input' => mcpReadRequestData(),
            ]);
        case 'convert-offered':
            return handleConvertOffered([
                'rootDir' => $rootDir,
                'payload' => mcpReadLimitedRequestData(Converter::MAX_REMOTE_REQUEST_BYTES),
            ]);
        case 'create-converter':
            return handleCreateConverter([
                'rootDir' => $rootDir,
                'path' => mcpRoutePath(),
                'payload' => mcpReadRequestData(),
            ]);
        case 'save-converted-work':
            return handleSaveConvertedWork([
                'rootDir' => $rootDir,
                'payload' => mcpReadRequestData(),
            ]);
        case 'bulk-convert':
            return handleBulkConvert([
                'rootDir' => $rootDir,
                'payload' => mcpReadRequestData(),
            ]);
        case 'converter-prompt':
            return handleConverterPrompt([
                'rootDir' => $rootDir,
                'path' => mcpRoutePath(),
            ]);
        case 'style':
            return handleStyleRoute(mcpQueryString('prompt', '') ?? '', $mcpUrl, $styleConfigPath);
        default:
            return null;
    }
}
