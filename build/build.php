<?php
/**
 * Build script that concatenates modular PHP files into a single index.php file.
 */

// Load configuration and modules
$config = require __DIR__ . '/BuildConfig.php';
require_once __DIR__ . '/ComponentReader.php';
require_once __DIR__ . '/FileCopier.php';
require_once __DIR__ . '/PoffConfigBuilder.php';
require_once __DIR__ . '/BuildMetadata.php';
require_once __DIR__ . '/NodeAccessPolicy.php';

// Extract configuration
$sourceDir = $config['sourceDir'];
$outputDir = rtrim((string) $config['outputDir'], '/\\') . DIRECTORY_SEPARATOR;
$outputFileName = $config['outputFile'];
$outputFile = $outputDir . $outputFileName;
$buildMode = getenv('POFF_BUILD_MODE') === 'production' ? 'production' : 'development';
$isProductionBuild = $buildMode === 'production';
$skipDistributionCopies = getenv('POFF_SKIP_DISTRIBUTION_COPIES') === '1';
$mampHtdocs = rtrim((string) ($config['mampHtdocs'] ?? ''), '/\\');
$standaloneCopyTargets = is_array($config['standaloneCopyTargets'] ?? null)
    ? $config['standaloneCopyTargets']
    : [];
$additionalIndexCopyTargets = is_array($config['additionalIndexCopyTargets'] ?? null)
    ? $config['additionalIndexCopyTargets']
    : [];
if ($mampHtdocs === '') {
    $standaloneCopyTargets = [];
    $additionalIndexCopyTargets = [];
}
// Ensure output directory exists
if (!is_dir($outputDir)) {
    mkdir($outputDir, 0755, true);
}

try {
    $starterParent = BuildMetadata::starterParent(
        (string) getenv('POFF_PARENT_NODE_URL'),
        (string) getenv('POFF_PARENT_NODE_ID')
    );
    $buildContent = "<?php\n";
    $stripPhp = static function (string $content): string {
        $content = preg_replace('/^\s*<\?php\s*/', '', $content, 1) ?? $content;
        $content = preg_replace('/\?>\s*$/', '', $content, 1) ?? $content;
        $content = preg_replace('/^\s*declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;\s*/m', '', $content) ?? $content;
        return preg_replace('/^\s*@?require_once[^\n]*\n/m', '', $content);
    };
    $stripRequires = static function (string $content): string {
        $content = preg_replace('/^\s*declare\s*\(\s*strict_types\s*=\s*1\s*\)\s*;\s*/m', '', $content) ?? $content;
        return preg_replace('/^\s*@?require_once[^\n]*\n/m', '', $content);
    };
    $appendPhpBlock = static function (string &$buffer, string $content): void {
        $buffer .= trim($content) . "\n\n";
    };
    $readSourceFile = static function (string $relativePath) use ($sourceDir): string {
        return ComponentReader::readComponentFile($sourceDir . $relativePath);
    };
    $appendSourceParts = static function (string &$buffer, array $relativePaths, ?callable $transform = null) use ($readSourceFile, $appendPhpBlock): void {
        foreach ($relativePaths as $relativePath) {
            $content = $readSourceFile($relativePath);
            if ($transform !== null) {
                $content = $transform($content);
            }
            $appendPhpBlock($buffer, $content);
        }
    };
    $appendExportAssignment = static function (string &$buffer, string $variable, mixed $value, ?string $setter = null) use ($appendPhpBlock): void {
        $appendPhpBlock($buffer, $variable . ' = ' . var_export($value, true) . ';');
        if ($setter !== null) {
            $appendPhpBlock($buffer, $setter);
        }
    };

    // Embed the LightnCandy renderer so the built output can render HBS templates
    // without depending on the project vendor directory at runtime.
    $lightnCandyStripPhp = static function (string $content): string {
        $content = preg_replace('/^\s*<\?php\s*/', '', $content, 1) ?? $content;
        $content = preg_replace('/\s*\?>\s*$/', '', $content, 1) ?? $content;
        return preg_replace('/^\s*namespace\s+LightnCandy\s*;\s*/m', '', $content);
    };
    $lightnCandyFiles = [
        '/vendor/zordius/lightncandy/src/Flags.php',
        '/vendor/zordius/lightncandy/src/Context.php',
        '/vendor/zordius/lightncandy/src/Token.php',
        '/vendor/zordius/lightncandy/src/Encoder.php',
        '/vendor/zordius/lightncandy/src/SafeString.php',
        '/vendor/zordius/lightncandy/src/Parser.php',
        '/vendor/zordius/lightncandy/src/Expression.php',
        '/vendor/zordius/lightncandy/src/Validator.php',
        '/vendor/zordius/lightncandy/src/Partial.php',
        '/vendor/zordius/lightncandy/src/Exporter.php',
        '/vendor/zordius/lightncandy/src/Runtime.php',
        '/vendor/zordius/lightncandy/src/Compiler.php',
        '/vendor/zordius/lightncandy/src/LightnCandy.php',
    ];
    $embeddedLightnCandySources = [];
    foreach ($lightnCandyFiles as $lightnCandyRelativePath) {
        $embeddedLightnCandySources[] = trim($lightnCandyStripPhp(
            ComponentReader::readComponentFile(__DIR__ . '/..' . $lightnCandyRelativePath)
        ));
    }
    $appendPhpBlock($buildContent, '$__embeddedLightnCandySources = ' . var_export($embeddedLightnCandySources, true) . ';');
    $appendPhpBlock($buildContent, <<<'PHP'
if (!class_exists('\LightnCandy\LightnCandy', false)) {
    foreach ($__embeddedLightnCandySources as $__lightnCandySource) {
        eval("namespace LightnCandy {\n" . $__lightnCandySource . "\n}");
    }
}
unset($__embeddedLightnCandySources, $__lightnCandySource);

PHP
    );

    // Link extraction and inline text previews both use cmsReadFilePrefix().
    $appendSourceParts($buildContent, ['/includes/functions.php'], $stripPhp);

    // Add MediaType helper
    $appendSourceParts($buildContent, ['/includes/MediaType.php'], static function (string $content): string {
        return str_replace(['<?php', '?>'], '', $content);
    });

    $appendPhpBlock($buildContent, "/* Parsedown\n" . $readSourceFile('/includes/third-party/parsedown/LICENSE.txt') . "*/");
    $appendSourceParts($buildContent, [
        '/includes/third-party/parsedown/Parsedown.php',
        '/includes/Markdown.php',
    ], $stripPhp);

    // Shared Converter guards precede both source-derived class and edit dispatch.
    $appendSourceParts($buildContent, [
        '/includes/worktypes/templates/converter/image-policy.php',
        '/includes/worktypes/templates/converter/peer-auth.php',
        '/includes/worktypes/templates/converter/text-operation.php',
        '/includes/worktypes/templates/converter/image-operation.php',
    ], $stripPhp);
    $starterAssets = '/includes/Converter/StarterAssets.php';
    require_once $sourceDir . $starterAssets;
    $appendSourceParts($buildContent, [$starterAssets], $stripPhp);
    $appendExportAssignment($buildContent, 'const POFF_CONVERTER_STARTERS',
        ConverterStarterAssets::bundle($sourceDir . '/includes/worktypes/templates/converter'));

    // Add converter registry before edit-mode config references it.
    $appendSourceParts($buildContent, [
        '/includes/Converter/Discovery.php',
        '/includes/Converter/Installation.php',
        '/includes/Converter/Identity.php',
        '/includes/Converter/Execution.php',
        '/includes/Converter/Trust.php',
        '/includes/Converter/Persistence.php',
        '/includes/Converter/Remote.php',
        '/includes/Converter/Engines/Image.php',
        '/includes/Converter/Engines/Text.php',
        '/includes/Converter/Definition.php',
        '/includes/Converter.php',
    ], $stripPhp);

    // Add Worktype helper as a standalone class without runtime require_once dependencies.
    $appendSourceParts($buildContent, [
        '/includes/Worktype/State.php',
        '/includes/Worktype/Definitions.php',
        '/includes/Worktype/Context.php',
        '/includes/Worktype/Layout.php',
        '/includes/Worktype/Render.php',
        '/includes/Worktype.php',
    ], $stripPhp);
    // Embed worktype definitions and templates (prefer bundle file)
    $bundlePath = $sourceDir . '/includes/worktypes/worktypes.php';
    $embeddedWorktypes = [];
    $embeddedTemplates = [];
    $embeddedLayoutAssets = [];
    if (file_exists($bundlePath)) {
        $bundle = include $bundlePath;
        if (is_array($bundle)) {
            if (isset($bundle['definitions']) && is_array($bundle['definitions'])) {
                $embeddedWorktypes = $bundle['definitions'];
            }
            if (isset($bundle['metadata']) && is_array($bundle['metadata'])) {
                foreach ($bundle['metadata'] as $kind => $metadata) {
                    if (!is_string($kind) || !is_array($metadata) || !isset($embeddedWorktypes[$kind])) {
                        continue;
                    }
                    $embeddedWorktypes[$kind] = array_replace($metadata, $embeddedWorktypes[$kind]);
                }
            }
            if (isset($bundle['templates']) && is_array($bundle['templates'])) {
                $embeddedTemplates = $bundle['templates'];
            }
            if (!$embeddedWorktypes) {
                foreach ($bundle as $key => $value) {
                    if (!is_array($value)) {
                        continue;
                    }
                    if (isset($value['model'])) {
                        $embeddedWorktypes[$key] = $value['model'];
                    } elseif (isset($value['definition'])) {
                        $embeddedWorktypes[$key] = $value['definition'];
                    }
                    if (isset($value['template'])) {
                        $embeddedTemplates[$key] = $value['template'];
                    }
                }
            }
        }
    }
    if (!$embeddedWorktypes) {
        $worktypeFiles = glob($sourceDir . '/includes/worktypes/*.worktype.php') ?: [];
        foreach ($worktypeFiles as $wtFile) {
            $key = pathinfo($wtFile, PATHINFO_FILENAME);
            $data = include $wtFile;
            if (is_array($data)) {
                $embeddedWorktypes[$key] = $data['model'] ?? $data['definition'] ?? $data;
                if (is_array($embeddedWorktypes[$key])) {
                    $metadataKeys = ['mimes', 'mimeTypes', 'extensions', 'suffixes', 'label', 'preferred', 'description'];
                    $metadata = array_intersect_key($data, array_flip($metadataKeys));
                    $embeddedWorktypes[$key] = array_replace($metadata, $embeddedWorktypes[$key]);
                }
            }
        }
    }
    if (!$embeddedTemplates) {
        $templateFiles = glob($sourceDir . '/includes/worktypes/templates/*.hbs') ?: [];
        $templateFiles = array_merge($templateFiles, [
            'poff-layout' => $sourceDir . '/includes/worktypes/templates/layout/default/template.hbs',
            'filesystem-layout' => $sourceDir . '/includes/worktypes/templates/layout/file-system/template.hbs',
        ]);
        foreach ($templateFiles as $key => $tplFile) {
            if (!is_file($tplFile)) {
                continue;
            }
            if (!is_string($key)) {
                $key = pathinfo($tplFile, PATHINFO_FILENAME);
            }
            $embeddedTemplates[$key] = file_get_contents($tplFile);
        }
    }
    foreach ([
        'poff-layout' => $sourceDir . '/includes/worktypes/templates/layout/default',
        'filesystem-layout' => $sourceDir . '/includes/worktypes/templates/layout/file-system',
    ] as $layoutName => $layoutDir) {
        if (!is_dir($layoutDir)) {
            continue;
        }
        $layoutAssets = [];
        foreach (['style.css', 'script.js'] as $assetFile) {
            $assetPath = $layoutDir . DIRECTORY_SEPARATOR . $assetFile;
            if (!is_file($assetPath)) {
                continue;
            }
            $layoutAssets[$assetFile] = file_get_contents($assetPath);
        }
        if ($layoutAssets !== []) {
            $embeddedLayoutAssets[$layoutName] = $layoutAssets;
        }
    }
    $appendExportAssignment($buildContent, '$__worktypeEmbedded', $embeddedWorktypes, "Worktype::setEmbedded(\$__worktypeEmbedded, true);");
    $appendExportAssignment($buildContent, '$__worktypeTemplates', $embeddedTemplates, "Worktype::setEmbeddedTemplates(\$__worktypeTemplates);");
    $appendExportAssignment($buildContent, '$__worktypeLayoutAssets', $embeddedLayoutAssets, "Worktype::setEmbeddedLayoutAssets(\$__worktypeLayoutAssets);");
    $viewerShellCssAsset = __DIR__ . '/assets/app.css';
    $appendExportAssignment(
        $buildContent,
        '$__embeddedViewerShellCss',
        is_file($viewerShellCssAsset) ? trim((string) file_get_contents($viewerShellCssAsset)) : ''
    );

    $appendExportAssignment(
        $buildContent,
        '$__embeddedMarkdownPlayground',
        file_get_contents($sourceDir . '/assets/js/markdown-playground.js')
    );

    $appendExportAssignment(
        $buildContent,
        '$__embeddedHostPanel',
        file_get_contents($sourceDir . '/assets/js/host-panel.js')
    );

    // The editor and JSON API share this source with the JS prompt composer.
    // Never look for project files above a deployed Node.
    $appendExportAssignment($buildContent, 'const POFF_SHARED_WORK_PROMPT',
        PoffConfigBuilder::readSharedWorkPrompt($sourceDir . '/assets/js/edit/prompt/shared-work-prompt.json'));

    // Add edit-mode helpers, root detection, prompt/template sanitizers, and PoffConfig model so the built output stays single-file.
    $editModeHelpers = $stripPhp($stripRequires($readSourceFile('/includes/edit-mode.php')));
    $projectRootHelpers = $stripPhp($readSourceFile('/includes/project-root.php'));
    $promptTemplateSanitize = $stripPhp($readSourceFile('/includes/prompt-template-sanitize.php'));
    $poffConfigLayoutHelpers = $readSourceFile('/includes/PoffConfig/layout-helpers.php');
    $poffConfigCoreHelpers = $readSourceFile('/includes/PoffConfig/core-helpers.php');
    $poffConfigLayoutFiles = $readSourceFile('/includes/PoffConfig/layout-files.php');
    $poffConfigLayoutView = $readSourceFile('/includes/PoffConfig/layout-view.php');
    $poffConfigLayoutCollections = $readSourceFile('/includes/PoffConfig/layout-collections.php');
    $poffConfigPromptHelpers = $readSourceFile('/includes/PoffConfig/prompt-helpers.php');
    $viewerLinkTargets = $stripPhp($readSourceFile('/includes/viewer/link-targets.php'));
    $poffConfigContent = $readSourceFile('/includes/PoffConfig.php');
    $poffConfigContent = PoffConfigBuilder::buildClass($poffConfigContent, [
        $poffConfigLayoutHelpers,
        $poffConfigCoreHelpers,
        $poffConfigLayoutFiles,
        $poffConfigLayoutView,
        $poffConfigLayoutCollections,
        $poffConfigPromptHelpers,
    ]);
    $poffConfigContent = $stripPhp($poffConfigContent);
    $nodeIdentityContent = $stripPhp($readSourceFile('/includes/NodeIdentity.php'));
    $credentialHelpers = $stripPhp($readSourceFile('/includes/Credentials.php'));
    $authHelpers = $stripPhp($readSourceFile('/includes/auth.php'));
    $navRenderHelpers = $stripPhp($readSourceFile('/includes/nav-render.php'));
    foreach ([
        $editModeHelpers,
        $credentialHelpers,
        $authHelpers,
        $projectRootHelpers,
        $promptTemplateSanitize,
        $viewerLinkTargets,
        $poffConfigContent,
        $nodeIdentityContent,
        $navRenderHelpers,
    ] as $phpBlock) {
        $appendPhpBlock($buildContent, $phpBlock);
    }

    // PoffConfig's require_once statements are stripped from the single-file build.
    $appendSourceParts($buildContent, [
        '/includes/NodeMutationRecovery.php',
        '/includes/RemoteReferenceMoveRecovery.php',
        '/includes/GeneratedWorkRecovery.php',
        '/includes/LayoutMutationRecovery.php',
        '/includes/ParentTreeSyncRecovery.php',
    ], $stripPhp);

    // Inline viewer helpers so the built output stays single-file (no require_once).
    $viewerSharedParts = [
        '/includes/node-access-policy.php',
        '/includes/Core/PublicHostPolicy.php',
        '/includes/Core/RemoteNodeAddresses.php',
        '/includes/Core/EnvironmentFile.php',
        '/includes/Core/FilesystemPathPolicy.php',
        '/includes/Core/JsonRequestLimit.php',
        '/includes/Core/JsonResponseLimit.php',
        '/includes/Core/PromptRelationshipProposal.php',
        '/includes/viewer/utils/core.php',
        '/includes/viewer/utils/targets.php',
        '/includes/viewer/utils/remote-html.php',
        '/includes/viewer/utils/remote-links.php',
        '/includes/viewer/utils/http.php',
        '/includes/viewer/render/entry.php',
        '/includes/viewer/render/file.php',
        '/includes/viewer/render/folder.php',
        '/includes/viewer/cache.php',
        '/includes/viewer/render/data.php',
        '/includes/viewer/render/shell.php',
    ];
    $appendSourceParts($buildContent, $viewerSharedParts, $stripRequires);

    $viewerEditParts = [
        '/includes/viewer/edit/core/config.php',
        '/includes/viewer/edit/core/parent.php',
        '/includes/viewer/edit/core/transport.php',
        '/includes/viewer/edit/prompt-parse/loose.php',
        '/includes/viewer/edit/prompt-parse/model.php',
        '/includes/viewer/edit/prompt-compact/base.php',
        '/includes/viewer/edit/prompt-compact/config.php',
        '/includes/viewer/edit/prompt-compact/context.php',
        '/includes/viewer/edit/prompt-compact/history.php',
        '/includes/viewer/edit/prompt-refs.php',
        '/includes/viewer/edit/prompt-context/wrapper.php',
        '/includes/viewer/edit/prompt-context/parent.php',
        '/includes/viewer/edit/prompt/context-state.php',
        '/includes/viewer/edit/prompt/context-build.php',
        // upload.php only wires these helpers together with require_once. Inline the
        // implementations so the generated single-file runtime keeps folder uploads.
        '/includes/viewer/edit/upload/core.php',
        '/includes/viewer/edit/upload/work-folder.php',
        '/includes/viewer/edit/upload/links.php',
        '/includes/viewer/edit/delete.php',
        '/includes/viewer/edit/move.php',
        '/includes/viewer/edit/reset.php',
        '/includes/viewer/edit/action/context.php',
        '/includes/viewer/edit/action/auth-action.php',
        '/includes/viewer/edit/action/config.php',
        '/includes/viewer/edit/action/upload-action.php',
        '/includes/viewer/edit/action/delete-action.php',
        '/includes/viewer/edit/action/move-action.php',
        '/includes/viewer/edit/action/reset-action.php',
        '/includes/viewer/edit/action/save/meta.php',
        '/includes/viewer/edit/action/save/work.php',
        '/includes/viewer/edit/action/save/layout-tree.php',
        '/includes/viewer/edit/action/save/layout-original.php',
        '/includes/viewer/edit/action/save/layout-section.php',
        '/includes/viewer/edit/action/save/layout.php',
        '/includes/viewer/edit/action/save/finalize.php',
        '/includes/viewer/edit/action/save-action.php',
        '/includes/viewer/edit/action/prompt/helpers.php',
        '/includes/viewer/edit/action/prompt/openai.php',
        '/includes/viewer/edit/action/prompt/gemini.php',
        '/includes/viewer/edit/action/prompt/local.php',
        '/includes/viewer/edit/action/prompt-action.php',
        '/includes/viewer/edit/action/models-action.php',
        '/includes/Core/RemoteFeedImport.php',
        '/includes/Core/Host.php',
        '/includes/viewer/edit/action/host.php',
        '/includes/viewer/edit/action/dispatch.php',
    ];
    $appendSourceParts($buildContent, $viewerEditParts, $stripRequires);

    $mcpParts = [
        '/mcp/helpers.php',
        '/mcp/routes/workprompt.php',
        '/mcp/routes/create.php',
        '/mcp/routes/edit-config/payload.php',
        '/mcp/routes/edit-config/apply.php',
        '/mcp/routes/edit-config.php',
        '/mcp/routes/prompt-template.php',
        '/mcp/routes/remote-content.php',
        '/mcp/routes/reconnect-node.php',
        '/mcp/routes/remote-presentation.php',
        '/mcp/routes/remote-reference-status.php',
        '/mcp/routes/converters.php',
        '/mcp/routes/convert.php',
        '/mcp/routes/converter-network.php',
        '/mcp/routes/create-converter.php',
        '/mcp/routes/converter-prompt.php',
        '/mcp/routes/style.php',
        '/mcp/dispatcher.php',
    ];
    $appendSourceParts($buildContent, $mcpParts, $stripRequires);

    if ($starterParent !== null) {
        $appendPhpBlock($buildContent, 'const POFF_STARTER_ROOT = __DIR__;');
        $appendExportAssignment($buildContent, 'const POFF_STARTER_PARENT', $starterParent);
    }

    // Add initialization code
    $buildContent .= <<<'PHP'
// Initialize path variables. Only local operator code may override the Node root.
$baseDirOverride = '';
if (defined('POFF_BASE_DIR') && is_string(POFF_BASE_DIR)) {
    $baseDirOverride = trim(POFF_BASE_DIR);
}
$resolvedBaseDir = $baseDirOverride !== '' ? realpath($baseDirOverride) : false;
$baseDir = ($resolvedBaseDir !== false && is_dir($resolvedBaseDir)) ? $resolvedBaseDir : (realpath(__DIR__) ?: __DIR__);
// Pin project helpers to this resolved root before any editor or viewer dispatch.
if (!defined('POFF_RUNTIME_NODE_ROOT')) {
    define('POFF_RUNTIME_NODE_ROOT', $baseDir);
} elseif (POFF_RUNTIME_NODE_ROOT !== $baseDir) {
    throw new RuntimeException('Conflicting PageOff runtime roots.');
}
$currentScript = basename($_SERVER['SCRIPT_NAME']);
foreach (['path', 'file'] as $queryKey) {
    if (isset($_GET[$queryKey]) && (!is_string($_GET[$queryKey]) || str_contains($_GET[$queryKey], "\0"))) {
        http_response_code(400);
        return;
    }
}
cmsHandleEditAction($baseDir);
$currentRelativePath = isset($_GET['path']) ? trim($_GET['path'], '/\\') : '';
$currentAbsolutePath = $baseDir . ($currentRelativePath !== '' ? DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $currentRelativePath) : '');

// Directory Traversal Protection
if (
    strpos($currentRelativePath, '..') !== false ||
    strpos($currentRelativePath, "\0") !== false ||
    preg_match('#^[\\/]|[\\/]{2,}#', $currentRelativePath)
) {
    http_response_code(400);
    die('Invalid path.');
}

// Viewer route for typed rendering
if (isset($_GET['view']) && (isset($_GET['file']) || array_key_exists('path', $_GET) || isset($_GET['remoteMountPath']))) {
    renderViewer($baseDir, $_GET['file'] ?? $_GET['path'] ?? '');
    return;
}

if ((string) ($_GET['mcp'] ?? '') === '1') {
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
        $route = mcpQueryString('route', 'info') ?? 'info';
        $mcpUrl = rtrim((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'), '/') . '#mcp';

        header('Content-Type: application/json');

        $response = mcpDispatchJsonRoute($route, $baseDir, $mcpUrl, mcpPoffDirOverride(), $baseDir . DIRECTORY_SEPARATOR . 'poff.config.toon');
        mcpJsonResponse($response ?? [
            'route' => 'info',
            'mcpUrl' => $mcpUrl,
            'rootDir' => $baseDir,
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

$ajax = $_GET['ajax'] ?? '';
if ($ajax === 'nav') {
    cmsServeViewerNavigation($baseDir, $currentRelativePath);
    return;
}
if ($ajax === 'node-identity') {
    cmsHandleNodeIdentityRoute($baseDir);
}
if ($ajax === 'resolve' || $ajax === 'snapshot') {
    try {
        if ($ajax === 'snapshot') {
            cmsHandleSnapshotRoute($baseDir);
        } else {
            cmsHandleResolveRoute($baseDir);
        }
    } catch (LengthException) {
        cmsJsonResponse(['resolved' => false, 'error' => 'Folder exceeds the safe tree limits.'], 413);
    }
    return;
}

// The initial shell must enforce the same Node boundary as AJAX navigation.
if (cmsIsHiddenSystemPath($currentRelativePath)
    || cmsPathHasSymlinkComponent($baseDir, $currentRelativePath)
    || PoffFilesystemPathPolicy::crossesNodeBoundary($baseDir, $currentRelativePath)) {
    http_response_code(404);
    echo 'Path not found.';
    return;
}
$folderPoffConfig = null;
if (is_dir($currentAbsolutePath)) {
    $navTarget = cmsResolveViewerNavDirectory($baseDir, $currentRelativePath);
    if ($navTarget === null) {
        http_response_code(404);
        echo 'Path not found.';
        return;
    }
    $currentAbsolutePath = $navTarget['dir'];
    $currentRelativePath = $navTarget['relativePath'];
    try {
        $folderPoffConfig = PoffConfig::ensure($currentAbsolutePath);
    } catch (LengthException) {
        http_response_code(413);
        echo 'Folder exceeds the safe tree limits.';
        return;
    }
}

// Resolve permissions before sending the shell or any editor-specific markup.
header('Cache-Control: private, no-store');
$poffAuthScopeDir = is_dir($currentAbsolutePath) ? $currentAbsolutePath : dirname($currentAbsolutePath);
$poffShellAuth = cmsBuildEditorAuthView($baseDir, cmsEditModeAllowedForDirectory($poffAuthScopeDir, $baseDir));
if (!$poffShellAuth['canEdit'] && is_array($folderPoffConfig['tree'] ?? null)) {
    $folderPoffConfig['tree'] = cmsPublicNavigationTree($folderPoffConfig['tree']);
}

PHP;

    // Close PHP tag for HTML content
    $buildContent .= "?>\n";

    // Add HTML structure from header.php without PHP tags
    $content = ComponentReader::readComponentFile($sourceDir . '/includes/header.built.php');
    $content = preg_replace('/<\?php.*?\?>\s*|^\s*\?>\s*|\s*\?>\s*$/s', '', $content);
    $content = str_replace('<html lang="en">', '<html lang="de">', $content);
    $buildContent .= trim($content) . "\n";
    $buildContent .= BuildMetadata::htmlComment(dirname(__DIR__)) . "\n";

    // Add layout.php content and inject nav placeholder from includes/nav.php
    $layout = ComponentReader::readComponentFile($sourceDir . '/includes/layout.php');
    $layout = preg_replace('/<\?php.*?\?>\s*|^\s*\?>\s*|\s*\?>\s*$/s', '', $layout);
    $nav = ComponentReader::readComponentFile($sourceDir . '/includes/nav.php');
    $nav = preg_replace('/<\?php\s*|\?>/s', '', $nav); // strip PHP tags before inlining
    $nav = preg_replace('/^\s*require_once[^\n]*\n/m', '', $nav);
    $layout = str_replace('<!-- NAV_PLACEHOLDER -->', '<?php ' . trim($nav) . ' ?>', $layout);
    $buildContent .= trim($layout) . "\n";

    // Add scripts.php content with JavaScript variables
    $content = ComponentReader::readComponentFile($sourceDir . '/includes/scripts.built.php');
    // Remove all PHP tags first
    $content = preg_replace('/<\?php.*?\?>\s*|^\s*\?>\s*|\s*\?>\s*$/s', '', $content);
    // Add back PHP expressions for JavaScript variables
    $content = str_replace(
        'const currentPoffConfig = /* POFF_CONTEXT */ null;',
        'const currentPoffConfig = <?php echo $folderPoffConfig ? json_encode($folderPoffConfig) : "null"; ?>;',
        $content
    );
    $content = str_replace(
        'const currentPathForIframe = /* POFF_IFRAME_PATH */ null;',
        'const currentPathForIframe = <?php echo json_encode($currentRelativePath); ?>;',
        $content
    );
    $content = str_replace(
        'window.POFF_CONTEXT = { currentPoffConfig, currentPathForIframe };',
        'const cmsAuth = <?php echo json_encode($poffShellAuth); ?>;' . "\n" . 'window.POFF_CONTEXT = { currentPoffConfig, currentPathForIframe, cmsAuth };',
        $content
    );
    $buildContent .= trim($content);

    if ($isProductionBuild) {
        $tempOutputFile = tempnam(sys_get_temp_dir(), 'poff-release-');
        if ($tempOutputFile === false) {
            throw new Exception('Failed to allocate temporary file for production build.');
        }
        if (file_put_contents($tempOutputFile, $buildContent) === false) {
            @unlink($tempOutputFile);
            throw new Exception("Failed to write temporary output file: $tempOutputFile");
        }
        $strippedBuildContent = php_strip_whitespace($tempOutputFile);
        @unlink($tempOutputFile);
        if ($strippedBuildContent === '') {
            throw new Exception('Failed to strip PHP whitespace for production build.');
        }
        $buildContent = $strippedBuildContent;
    }

    // Write the concatenated content to the output file
    if (file_put_contents($outputFile, $buildContent) === false) {
        throw new Exception("Failed to write output file: $outputFile");
    }
    BuildNodeAccessPolicy::install($outputDir);

    if (!$skipDistributionCopies) {
        foreach ($standaloneCopyTargets as $targetName) {
            $resolvedTargetDir = $mampHtdocs . DIRECTORY_SEPARATOR . trim((string) $targetName, '/\\');
            if ($resolvedTargetDir === '') {
                continue;
            }
            if (!is_dir($resolvedTargetDir) && !mkdir($resolvedTargetDir, 0755, true) && !is_dir($resolvedTargetDir)) {
                throw new Exception("Failed to create standalone output directory: $resolvedTargetDir");
            }

            $targetFile = $resolvedTargetDir . DIRECTORY_SEPARATOR . $outputFileName;
            if (!copy($outputFile, $targetFile)) {
                throw new Exception("Failed to copy standalone build to: $targetFile");
            }
            BuildNodeAccessPolicy::install($resolvedTargetDir);
            FileCopier::removeGeneratedEntrypointsFromSubdirectories($resolvedTargetDir, $outputFileName);

            $layoutAsset = $sourceDir . '/includes/worktypes/templates/layout/default/poff.profile.jpg';
            if (is_file($layoutAsset)) {
                FileCopier::copyFileToLayoutDirectories($layoutAsset, $resolvedTargetDir);
            }
            $converterGrainDir = $sourceDir . '/includes/worktypes/templates/converter';
            if (is_dir($converterGrainDir)) {
                FileCopier::mirrorDirectory($converterGrainDir, $resolvedTargetDir . '/worktypes/templates/converter');
            }
        }

        foreach ($additionalIndexCopyTargets as $target) {
            $targetName = (string) $target['name'];
            $cleanSubdirectories = (bool) $target['cleanSubdirectories'];
            $resolvedTargetDir = $mampHtdocs . DIRECTORY_SEPARATOR . trim($targetName, '/\\');
            if ($resolvedTargetDir === '') {
                continue;
            }
            if (!is_dir($resolvedTargetDir) && !mkdir($resolvedTargetDir, 0755, true) && !is_dir($resolvedTargetDir)) {
                throw new Exception("Failed to create additional index target directory: $resolvedTargetDir");
            }

            $targetFile = $resolvedTargetDir . DIRECTORY_SEPARATOR . $outputFileName;
            if (!copy($outputFile, $targetFile)) {
                throw new Exception("Failed to copy additional index build to: $targetFile");
            }
            BuildNodeAccessPolicy::install($resolvedTargetDir);
            if ($cleanSubdirectories) {
                FileCopier::removeGeneratedEntrypointsFromSubdirectories($resolvedTargetDir, $outputFileName);
            }
        }

        FileCopier::removeGeneratedEntrypointsFromSubdirectories($outputDir, $outputFileName);

        // Copy bundled default layout assets into each public .layout folder so wrapper assets stay web-accessible.
        $layoutAsset = $sourceDir . '/includes/worktypes/templates/layout/default/poff.profile.jpg';
        if (is_file($layoutAsset)) {
            FileCopier::copyFileToLayoutDirectories($layoutAsset, $outputDir);
        }
    }

    if (!$skipDistributionCopies || $isProductionBuild) {
        $converterGrainDir = $sourceDir . '/includes/worktypes/templates/converter';
        if (is_dir($converterGrainDir)) {
            FileCopier::mirrorDirectory($converterGrainDir, $outputDir . '/worktypes/templates/converter');
        }
    }

    if ($isProductionBuild) {
        $profileAsset = $sourceDir . '/includes/worktypes/templates/layout/default/poff.profile.jpg';
        $layoutDirectory = $outputDir . '.layout';
        if (!is_dir($layoutDirectory) && !mkdir($layoutDirectory, 0755, true)) {
            throw new Exception('Failed to create the release layout directory.');
        }
        if (!copy($profileAsset, $layoutDirectory . '/poff.profile.jpg')) {
            throw new Exception('Failed to copy the release profile image.');
        }
    }

    echo "Build completed successfully ($buildMode): $outputFile\n";

} catch (Exception $e) {
    echo "Build failed: " . $e->getMessage() . "\n";
    exit(1);
}
