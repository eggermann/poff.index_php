<?php
/**
 * Viewer bootstrap: loads edit endpoints and render helpers.
 */

require_once __DIR__ . '/viewer/utils.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/nav-render.php';
require_once __DIR__ . '/viewer/edit.php';
require_once __DIR__ . '/viewer/render.php';

if (($_GET['ajax'] ?? '') === 'node-identity') {
    cmsHandleNodeIdentityRoute(cmsProjectRootDir());
}

if ((string) ($_GET['ajax'] ?? '') === 'resolve') {
    @require_once __DIR__ . '/MediaType.php';
    @require_once __DIR__ . '/Worktype.php';
    @require_once __DIR__ . '/PoffConfig.php';
    require_once __DIR__ . '/NodeIdentity.php';
    try {
        cmsHandleResolveRoute(cmsProjectRootDir());
    } catch (LengthException) {
        http_response_code(413);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['resolved' => false, 'error' => 'Folder exceeds the safe tree limits.']);
        return;
    }
}

if ((string) ($_GET['mcp'] ?? '') === '1') {
    require_once __DIR__ . '/../mcp/helpers.php';
    @require_once __DIR__ . '/MediaType.php';
    @require_once __DIR__ . '/Worktype.php';
    @require_once __DIR__ . '/Converter.php';
    @require_once __DIR__ . '/PoffConfig.php';
    require_once __DIR__ . '/../mcp/dispatcher.php';

    register_shutdown_function(static function (): void {
        $error = error_get_last();
        if (!is_array($error)) {
            return;
        }
        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if (!in_array((int) ($error['type'] ?? 0), $fatalTypes, true) || headers_sent()) {
            return;
        }
        mcpJsonResponse([
            'ok' => false,
            'error' => sprintf(
                'MCP route fatal error: %s in %s:%d',
                (string) ($error['message'] ?? 'Unknown error'),
                (string) ($error['file'] ?? 'unknown'),
                (int) ($error['line'] ?? 0)
            ),
        ], 500);
    });

    try {
        $runtime = mcpRuntimeContext();
        $rootDir = $runtime['rootDir'];
        $route = mcpQueryString('route', 'info') ?? 'info';
        $mcpUrl = $runtime['mcpUrl'];

        header('Content-Type: application/json');

        $response = mcpDispatchJsonRoute($route, $rootDir, $mcpUrl, $runtime['poffDir'], $rootDir . DIRECTORY_SEPARATOR . 'poff.config.toon');
        mcpJsonResponse($response ?? [
            'route' => 'info',
            'mcpUrl' => $mcpUrl,
        ]);
    } catch (LengthException) {
        mcpJsonResponse([
            'ok' => false,
            'error' => 'Folder exceeds the safe tree limits.',
        ], 413);
    } catch (McpRouteFailure $failure) {
        mcpJsonResponse($failure->payload(), $failure->status);
    } catch (Throwable $error) {
        mcpJsonResponse([
            'ok' => false,
            'error' => sprintf(
                'MCP route error: %s in %s:%d',
                $error->getMessage(),
                $error->getFile(),
                $error->getLine()
            ),
        ], 500);
    }
}

if (($_GET['ajax'] ?? '') === 'snapshot') {
    $baseDir = cmsProjectRootDir();
    try {
        cmsHandleSnapshotRoute($baseDir);
    } catch (LengthException) {
        http_response_code(413);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['resolved' => false, 'error' => 'Folder exceeds the safe tree limits.']);
        return;
    }
}

if (($_GET['ajax'] ?? '') === 'nav') {
    $baseDir = cmsProjectRootDir();
    $currentRelativePath = isset($_GET['path']) ? trim((string) $_GET['path'], '/\\') : '';
    cmsServeViewerNavigation($baseDir, $currentRelativePath);
    return;
}

// Handle edit/prompt requests if present.
$viewerEditAction = $_GET['edit'] ?? '';
if (in_array($viewerEditAction, ['auth', 'config', 'save', 'prompt', 'upload', 'delete', 'move', 'reset', 'models'], true)) {
    register_shutdown_function(static function (): void {
        $error = error_get_last();
        if (!is_array($error)) {
            return;
        }
        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if (!in_array((int) ($error['type'] ?? 0), $fatalTypes, true) || headers_sent()) {
            return;
        }
        cmsJsonResponse([
            'allowed' => true,
            'error' => sprintf(
                'Edit endpoint fatal error: %s in %s:%d',
                (string) ($error['message'] ?? 'Unknown error'),
                (string) ($error['file'] ?? 'unknown'),
                (int) ($error['line'] ?? 0)
            ),
        ], 500);
    });

    try {
        cmsHandleEditAction();
    } catch (LengthException) {
        cmsJsonResponse([
            'allowed' => false,
            'error' => 'Folder exceeds the safe tree limits.',
        ], 413);
    } catch (Throwable $error) {
        cmsJsonResponse([
            'allowed' => true,
            'error' => sprintf(
                'Edit endpoint error: %s in %s:%d',
                $error->getMessage(),
                $error->getFile(),
                $error->getLine()
            ),
        ], 500);
    }
} else {
    cmsHandleEditAction();
}
