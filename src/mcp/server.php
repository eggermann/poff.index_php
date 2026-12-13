<?php
/**
 * Simple MCP endpoint for exposing the current file tree and config state.
 * - Exposes current public tree and config state without writing on info reads.
 * - Exposes JSON routes under /index.php?mcp=1[&route=...]
 *
 * MCP is an adapter layer for tools/agents. Core layout inheritance and
 * rendering live in PoffConfig, Worktype, and viewer/render.
 */

declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
@require_once __DIR__ . '/../includes/MediaType.php';
@require_once __DIR__ . '/../includes/Worktype.php';
@require_once __DIR__ . '/../includes/Converter.php';
@require_once __DIR__ . '/../includes/PoffConfig.php';
@require_once __DIR__ . '/../includes/NodeIdentity.php';
require_once __DIR__ . '/dispatcher.php';

$runtime = mcpRuntimeContext();
$rootDir = $runtime['rootDir'];
$configPath = $runtime['configPath'];
$route = mcpQueryString('route', 'info') ?? 'info';

header('Content-Type: application/json');

try {
    $mcpUrl = $runtime['mcpUrl'];

    $response = mcpDispatchJsonRoute($route, $rootDir, $mcpUrl, $runtime['poffDir'], $configPath);
    if ($response === null) {
        // Build the public info snapshot without persisting a config sync.
        try {
            $tree = mcpBuildFileTree($rootDir, $rootDir);
        } catch (LengthException $error) {
            mcpJsonResponse([
                'ok' => false,
                'error' => 'File tree exceeds the safe traversal limit.',
            ], 413);
        }
        $configState = mcpEnsureConfig($configPath, $tree, false);
        $response = mcpBuildInfoRouteResponse($mcpUrl, $configState);
    }

    mcpJsonResponse($response);

} catch (LengthException) {
    mcpJsonResponse([
        'ok' => false,
        'error' => 'Folder exceeds the safe tree limits.',
    ], 413);
} catch (McpRouteFailure $failure) {
    mcpJsonResponse($failure->payload(), $failure->status);
}
