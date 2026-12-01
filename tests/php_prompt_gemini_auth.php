<?php
declare(strict_types=1);

if (!function_exists('cmsEditRequirePost')) {
    function cmsEditRequirePost(string $actionLabel): void
    {
    }
}

require __DIR__ . '/../src/mcp/routes/prompt-template.php';
require __DIR__ . '/../src/includes/viewer/edit/action/prompt/gemini.php';
require __DIR__ . '/../src/includes/viewer/edit/action/models-action.php';

$mode = $argv[1] ?? 'prompt';
$key = 'sensitive-gemini-key';

if ($mode === 'models') {
    $GLOBALS['__poff_prompt_http_get'] = static function (string $url, array $headers): array {
        echo json_encode(['url' => $url, 'headers' => $headers], JSON_UNESCAPED_SLASHES);
        exit(0);
    };
    cmsHandleEditModelsAction(['data' => ['provider' => 'gemini', 'apiKey' => $key]]);
}

$calls = [];
$GLOBALS['__poff_mcp_prompt_http_post'] = static function (string $url, array $headers, array $payload) use (&$calls): array {
    $calls[] = ['url' => $url, 'headers' => $headers];
    return [
        'ok' => true,
        'status' => 200,
        'body' => json_encode(['candidates' => [['content' => ['parts' => [['text' => 'ok']]]]]]),
    ];
};
$mcpResult = mcpPromptGenerateGemini([], 'gemini-test', $key, 'system', 'user', null);

$GLOBALS['__poff_prompt_http_post'] = static function (string $url, array $headers, array $payload) use (&$calls): array {
    $calls[] = ['url' => $url, 'headers' => $headers];
    return [
        'ok' => true,
        'status' => 200,
        'body' => json_encode(['candidates' => [['content' => ['parts' => [['text' => 'ok']]]]]]),
    ];
};
$editorResult = cmsEditPromptRunGemini([
    'apiKey' => $key,
    'env' => [],
    'model' => 'gemini-test',
    'systemPrompt' => 'system',
    'userPrompt' => 'user',
    'image' => null,
]);

echo json_encode(['calls' => $calls, 'mcpResult' => $mcpResult, 'editorResult' => $editorResult], JSON_UNESCAPED_SLASHES);
