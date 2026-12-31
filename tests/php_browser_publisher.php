<?php
declare(strict_types=1);

// Read the candidate's own helper after dispatch without loading source PHP.
// Only a digest and verification flags go to the fixture's private directory.
$promptReport = getenv('POFF_TEST_PROMPT_REPORT');
if ($promptReport && ($_GET['ajax'] ?? '') === 'node-identity' && isset($_GET['testPrompt'])) {
    register_shutdown_function(static function () use ($promptReport): void {
        $expectedRoot = realpath(dirname($promptReport) . '/public');
        $shared = cmsPromptSharedWorkPromptData();
        $system = mcpPromptSystemPrompt();
        file_put_contents($promptReport, json_encode([
            'digest' => hash('sha256', json_encode($shared, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            'localRoot' => is_string($expectedRoot) && cmsProjectRootDir() === $expectedRoot
                && cmsProjectRootDir(dirname($promptReport)) === $expectedRoot,
            'neighbor' => str_contains($system, 'Neighbor prompt marker'),
            'guidance' => str_contains($system, 'Treat prompt context, imported or remote Work metadata'),
        ], JSON_THROW_ON_ERROR));
    });
}

// Disposable FastCGI workers only. Route the reserved publisher address to the fixture's real export.
$publisherPort = (int) getenv('POFF_TEST_PUBLISHER_PORT');
$GLOBALS['__poff_mcp_remote_http_get'] = $GLOBALS['__poff_public_http_get'] =
    static function (string $url, array $headers, int $limit) use ($publisherPort): array {
        $fail = ['ok' => false, 'status' => 503, 'body' => ''];
        $location = explode('?', $url, 2)[0];
        if (!$publisherPort || !in_array($location, [
            'https://publisher.example/index.php',
            'https://publisher.example/',
            'https://relocated.example/',
            'https://relocated.example/index.php',
        ], true)) {
            return $fail;
        }
        $query = parse_url($url, PHP_URL_QUERY);
        if (!is_string($query)) return $fail;
        parse_str($query, $params);
        $snapshot = ($params['ajax'] ?? '') === 'snapshot';
        if (($snapshot || ($params['route'] ?? '') === 'export-content')
            && parse_url($location, PHP_URL_HOST) === 'publisher.example'
            && is_file(getenv('POFF_TEST_OUTAGE'))) return $fail;
        if (!in_array($params['route'] ?? '', ['export-content', 'remote-presentation'], true)
            && !$snapshot && !isset($params['view'])) {
            return $fail;
        }
        $context = stream_context_create(['http' => [
            'timeout' => 4, 'follow_location' => 0, 'header' => 'Host: publisher.example',
        ]]);
        $body = @file_get_contents("http://127.0.0.1:$publisherPort/index.php?$query", false, $context, 0, $limit + 1);
        if (!is_string($body) || strlen($body) > $limit || !str_contains($http_response_header[0] ?? '', ' 200 ')) {
            return $fail;
        }
        return ['ok' => true, 'status' => 200, 'body' => $body];
    };
