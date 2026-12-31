<?php
declare(strict_types=1);

require_once __DIR__ . '/../helpers.php';
require_once __DIR__ . '/remote-content.php';

const MCP_REMOTE_PRESENTATION_MAX_RESPONSE_BYTES = 2097152;
const MCP_REMOTE_PRESENTATION_MAX_HBS_BYTES = 262144;
const MCP_REMOTE_PRESENTATION_MAX_ASSET_BYTES = 524288;

function mcpRemotePresentationError(string $message, array $extra = []): array
{
    return $extra + [
        'ok' => false,
        'route' => 'remote-work-presentation',
        'error' => $message,
    ];
}

function mcpRemotePresentationCurrentOrigin(array $requestOrigin): ?array
{
    $hostHeader = trim((string) ($requestOrigin['host'] ?? ''));
    if ($hostHeader === '') {
        return null;
    }

    $scheme = strtolower(trim((string) ($requestOrigin['scheme'] ?? '')));
    if (!in_array($scheme, ['http', 'https'], true)
        || preg_match('/[\x00-\x20]/', $hostHeader)
        || strpbrk($hostHeader, "/\\\\?#@") !== false) {
        return null;
    }
    $parts = parse_url('http://' . $hostHeader);
    if (!is_array($parts) || !isset($parts['host'])
        || isset($parts['user']) || isset($parts['pass'])
        || isset($parts['path']) || isset($parts['query']) || isset($parts['fragment'])
        || (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535))) {
        return null;
    }
    $authority = cmsRequestOriginAuthority(
        (string) $parts['host'],
        (int) ($parts['port'] ?? 0),
        $scheme
    );
    if ($authority === null) {
        return null;
    }

    return [
        'scheme' => $scheme,
        'host' => $authority[0],
        'port' => $authority[1],
    ];
}

function mcpRemotePresentationUrlMatchesCurrentOrigin(string $url, array $requestOrigin): bool
{
    $parts = parse_url(trim($url));
    $current = mcpRemotePresentationCurrentOrigin($requestOrigin);
    if (!is_array($parts) || $current === null) {
        return false;
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
        return false;
    }

    return $scheme === $current['scheme']
        && $host === $current['host']
        && (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80)) === $current['port'];
}

function mcpRemotePresentationUrlAllowed(string $url, array $requestOrigin): bool
{
    $parts = parse_url(trim($url));
    if (!is_array($parts)
        || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        || trim((string) ($parts['host'] ?? '')) === ''
        || isset($parts['user'])
        || isset($parts['pass'])) {
        return false;
    }

    $host = strtolower((string) $parts['host']);
    return !mcpRemoteUrlHostIsPrivate($host)
        || mcpRemotePresentationUrlMatchesCurrentOrigin($url, $requestOrigin);
}

function mcpRemotePresentationPrivateAccessAllowed(string $url, array $requestOrigin): bool
{
    $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
    return $host !== ''
        && mcpRemoteUrlHostIsPrivate($host)
        && mcpRemotePresentationUrlMatchesCurrentOrigin($url, $requestOrigin);
}

function mcpRemotePresentationBaseUrl(array $parts): string
{
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = (string) ($parts['host'] ?? '');
    $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    $path = (string) ($parts['path'] ?? '/');
    if ($path === '') {
        $path = '/';
    }

    return $scheme . '://' . $host . $port . $path;
}

function mcpRemotePresentationSnapshotUrl(string $sourceUrl, array $requestOrigin): array
{
    $parts = parse_url(trim($sourceUrl));
    if (!is_array($parts)) {
        return ['error' => 'Invalid remote work URL.'];
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || !mcpRemotePresentationUrlAllowed($sourceUrl, $requestOrigin)) {
        return ['error' => 'Remote work host is not allowed.'];
    }

    $baseUrl = mcpRemotePresentationBaseUrl($parts);
    parse_str((string) ($parts['query'] ?? ''), $query);
    $filePath = trim((string) ($query['file'] ?? ''), "/\\");

    if ($filePath === '') {
        $fragment = trim((string) ($parts['fragment'] ?? ''));
        $slug = str_starts_with($fragment, '/') ? trim(ltrim($fragment, '/'), "/\\") : '';
        if ($slug !== '') {
            $resolveUrl = $baseUrl . '?' . http_build_query([
                'ajax' => 'resolve',
                'slug' => $slug,
            ]);
            $resolvedResponse = mcpRemoteHttpGet(
                $resolveUrl,
                ['Accept: application/json'],
                8388608,
                mcpRemotePresentationPrivateAccessAllowed($resolveUrl, $requestOrigin)
            );
            if ((int) ($resolvedResponse['status'] ?? 0) < 200 || (int) ($resolvedResponse['status'] ?? 0) >= 300) {
                return ['error' => 'Remote work route could not be resolved.'];
            }
            $resolved = json_decode((string) ($resolvedResponse['body'] ?? ''), true);
            $resolvedIsFile = is_array($resolved)
                && (array_key_exists('isFile', $resolved)
                    ? (bool) $resolved['isFile']
                    : (($resolved['type'] ?? 'file') !== 'folder'));
            if (!is_array($resolved) || empty($resolved['resolved']) || !$resolvedIsFile) {
                return ['error' => 'Remote URL must point to one file work.'];
            }
            $filePath = trim((string) ($resolved['path'] ?? ''), "/\\");
        }
    }

    if ($filePath === '' || str_contains($filePath, '..')) {
        return ['error' => 'Remote URL must contain a file work.'];
    }

    return [
        'url' => $baseUrl . '?' . http_build_query([
            'ajax' => 'snapshot',
            'file' => $filePath,
        ]),
        'path' => $filePath,
    ];
}

function mcpRemotePresentationSanitizeHbs(string $template): string
{
    $sanitized = preg_replace('#<(script|style|form|button|select|textarea)\b[^>]*>[\s\S]*?</\1>#i', '', $template) ?? $template;
    $sanitized = preg_replace('#<input\b[^>]*?/?>#i', '', $sanitized) ?? $sanitized;
    $sanitized = preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $sanitized) ?? $sanitized;
    $sanitized = preg_replace('/\s+style\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $sanitized) ?? $sanitized;
    $sanitized = preg_replace('/\s+(href|src|action|formaction|xlink:href)\s*=\s*(["\'])\s*javascript:[\s\S]*?\2/i', '', $sanitized) ?? $sanitized;
    return trim($sanitized);
}

function mcpRemotePresentationSafetyIssues(string $css, string $js): array
{
    $issues = [];
    if (preg_match('/@import\b|expression\s*\(|url\s*\(\s*["\']?\s*(?:https?:|\/\/|javascript:)/i', $css) === 1) {
        $issues[] = 'style.css contains external or executable CSS.';
    }
    if (preg_match('/<\/style/i', $css) === 1) {
        $issues[] = 'style.css contains an unsafe closing tag.';
    }
    if (preg_match('/\b(?:fetch|XMLHttpRequest|WebSocket|EventSource|importScripts)\b|navigator\s*\.\s*sendBeacon|document\s*\.\s*cookie|\b(?:localStorage|sessionStorage)\b/i', $js) === 1) {
        $issues[] = 'script.js contains network, cookie, or browser-storage access.';
    }
    if (preg_match('/<\/script/i', $js) === 1) {
        $issues[] = 'script.js contains an unsafe closing tag.';
    }

    return $issues;
}

function mcpRemotePresentationCompatibility(array $local, array $remote): array
{
    $matches = [];
    if ($local['extension'] !== '' && $local['extension'] === $remote['extension']) {
        $matches[] = 'same suffix';
    }
    if ($local['mimeType'] !== '' && $local['mimeType'] === $remote['mimeType']) {
        $matches[] = 'same MIME';
    }
    if ($local['kind'] !== '' && $local['kind'] !== 'other' && $local['kind'] === $remote['kind']) {
        $matches[] = 'same work type';
    }

    return [
        'compatible' => $matches !== [],
        'matches' => array_values(array_unique($matches)),
    ];
}

function mcpRemotePresentationPathHasSymlinkComponent(string $rootDir, string $path): bool
{
    $root = realpath($rootDir);
    if (!is_string($root) || !is_dir($root)) {
        return true;
    }
    $normalizedPath = str_replace('\\', '/', $path);
    $normalizedRoot = rtrim(str_replace('\\', '/', $root), '/');
    if (!str_starts_with($normalizedPath, $normalizedRoot . '/')) {
        return true;
    }

    return mcpPathHasSymlinkComponent($root, substr($normalizedPath, strlen($normalizedRoot) + 1));
}

function mcpRemotePresentationLocalState(string $rootDir, string $targetDir, string $targetFile): array
{
    $layoutDir = PoffConfig::fileLayoutDir($targetDir, $targetFile);
    $files = [];
    foreach (['work.hbs', 'style.css', 'script.js'] as $fileName) {
        $path = $layoutDir . DIRECTORY_SEPARATOR . $fileName;
        $safe = !mcpRemotePresentationPathHasSymlinkComponent($rootDir, $path);
        $files[$fileName] = [
            'exists' => $safe && is_file($path),
            'bytes' => $safe && is_file($path) ? (int) (filesize($path) ?: 0) : 0,
        ];
    }

    return [
        'directory' => '.works/' . $targetFile . '.layout',
        'hasPresentation' => count(array_filter($files, static fn(array $file): bool => $file['exists'])) > 0,
        'files' => $files,
    ];
}

function mcpRemotePresentationAtomicWrite(string $rootDir, string $path, string $content): bool
{
    $dir = dirname($path);
    if (mcpRemotePresentationPathHasSymlinkComponent($rootDir, $path)) {
        return false;
    }
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    if (mcpRemotePresentationPathHasSymlinkComponent($rootDir, $path)) {
        return false;
    }
    try {
        $suffix = bin2hex(random_bytes(5));
    } catch (Throwable) {
        $suffix = str_replace('.', '', uniqid('', true));
    }
    $temporary = $path . '.tmp-' . $suffix;
    $writer = $GLOBALS['__poff_mcp_remote_presentation_writer'] ?? null;
    $written = is_callable($writer)
        ? $writer($temporary, $content)
        : @file_put_contents($temporary, $content, LOCK_EX);
    if (!is_int($written) || $written !== strlen($content)) {
        @unlink($temporary);
        return false;
    }
    if (!rename($temporary, $path)) {
        @unlink($temporary);
        return false;
    }

    $afterPublish = $GLOBALS['__poff_remote_presentation_after_publish'] ?? null;
    if (is_callable($afterPublish)) {
        $afterPublish($path);
    }

    return true;
}

function mcpRemotePresentationReadLocalFile(string $rootDir, string $path, int $maxBytes): ?string
{
    if (mcpRemotePresentationPathHasSymlinkComponent($rootDir, $path)) {
        return null;
    }
    if (!is_file($path)) {
        return file_exists($path) ? null : '';
    }
    $stream = @fopen($path, 'rb');
    if (!is_resource($stream)) {
        return null;
    }
    try {
        $stat = fstat($stream);
        if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
            return null;
        }
        $contents = stream_get_contents($stream, max(0, $maxBytes) + 1);
    } finally {
        fclose($stream);
    }
    return is_string($contents) && strlen($contents) <= max(0, $maxBytes)
        ? $contents
        : null;
}

function mcpRemotePresentationRestoreFiles(string $rootDir, array $before): void
{
    foreach ($before as $path => $state) {
        if (!empty($state['exists'])) {
            mcpRemotePresentationAtomicWrite($rootDir, $path, (string) ($state['content'] ?? ''));
        } elseif (!mcpRemotePresentationPathHasSymlinkComponent($rootDir, $path) && is_file($path)) {
            @unlink($path);
        }
    }
}

function mcpRemotePresentationRemoveBackup(string $rootDir, string $backupDir, array $backupPaths): void
{
    foreach ($backupPaths as $path) {
        if (!mcpRemotePresentationPathHasSymlinkComponent($rootDir, $path) && is_file($path)) {
            @unlink($path);
        }
    }
    if (!mcpRemotePresentationPathHasSymlinkComponent($rootDir, $backupDir)) {
        @rmdir($backupDir);
    }
}

/** Read the same bounded files for inspection, replacement and rollback. */
function mcpRemotePresentationReadLayout(string $rootDir, string $layoutDir): ?array
{
    $before = [];
    foreach (['work.hbs', 'style.css', 'script.js', 'template.hbs'] as $fileName) {
        $path = $layoutDir . DIRECTORY_SEPARATOR . $fileName;
        $maxBytes = str_ends_with($fileName, '.hbs')
            ? MCP_REMOTE_PRESENTATION_MAX_HBS_BYTES
            : MCP_REMOTE_PRESENTATION_MAX_ASSET_BYTES;
        $content = mcpRemotePresentationReadLocalFile($rootDir, $path, $maxBytes);
        if ($content === null) {
            return null;
        }
        $before[$path] = ['exists' => is_file($path), 'content' => $content];
    }
    return $before;
}

/** Optimistic concurrency check only. This grants no authority to copy or execute code. */
function mcpRemotePresentationRevision(
    string $rootDir,
    array $target,
    array $before,
    array $remote,
    array $presentation
): ?string {
    $configPath = PoffConfig::fileConfigPath(dirname($target['path']), basename($target['path']));
    $config = mcpRemotePresentationReadLocalFile($rootDir, $configPath, PoffConfig::MAX_FOLDER_CONFIG_BYTES);
    if ($config === null) {
        return null;
    }
    return hash('sha256', serialize([$target, hash('sha256', $config), $before, $remote, $presentation]));
}

function mcpRemotePresentationApply(
    string $rootDir,
    string $targetDir,
    string $targetFile,
    array $presentation,
    array $remote,
    bool $confirmReplace,
    bool $trustRemoteScript,
    array $targetSnapshot,
    ?string $reviewRevision
): array {
    $localState = mcpRemotePresentationLocalState($rootDir, $targetDir, $targetFile);
    if ($localState['hasPresentation'] && !$confirmReplace) {
        return mcpRemotePresentationError('Local work presentation exists. Confirm replacement.', [
            'requiresConfirmation' => true,
            'localPresentation' => $localState,
        ]);
    }

    $layoutDir = PoffConfig::fileLayoutDir($targetDir, $targetFile);
    if (mcpRemotePresentationPathHasSymlinkComponent($rootDir, $layoutDir)) {
        return mcpRemotePresentationError('Local presentation layout path contains a symbolic link.');
    }
    $managed = [
        'work.hbs' => (string) $presentation['workHbs'],
        'style.css' => (string) $presentation['styleCss'],
        'script.js' => (string) $presentation['scriptJs'],
    ];
    $before = mcpRemotePresentationReadLayout($rootDir, $layoutDir);
    if ($before === null) {
        return mcpRemotePresentationError('Existing local presentation file exceeds its safe read limit or is invalid.');
    }
    if ($reviewRevision !== null) {
        $current = mcpRemotePresentationRevision($rootDir, $targetSnapshot, $before, $remote, $presentation);
        if ($current === null || !hash_equals($current, $reviewRevision)) {
            return mcpRemotePresentationError('Presentation or local Work changed. Check the presentation again.', [
                'requiresInspection' => true,
            ]);
        }
    }

    $workId = PoffConfig::storedWorkId($targetDir, $targetFile);
    if ($workId === '') {
        $fileConfig = PoffConfig::ensureFileConfig($targetDir, $targetFile);
        $workId = trim((string) ($fileConfig['id'] ?? ''));
    }
    if ($workId === '') {
        return mcpRemotePresentationError('Could not establish a stable File Work identity before presentation save.');
    }
    $layoutSnapshot = PoffConfig::snapshotManagedLayoutDirectories([$layoutDir]);
    if ($layoutSnapshot === false) {
        return mcpRemotePresentationError('Could not safely snapshot the current presentation before save.');
    }

    $backupPath = '';
    $backupDir = '';
    $backupPaths = [];
    if ($localState['hasPresentation']) {
        try {
            $backupSuffix = bin2hex(random_bytes(4));
        } catch (Throwable) {
            $backupSuffix = substr(hash('sha256', uniqid('', true)), 0, 8);
        }
        $backupName = gmdate('Ymd-His') . '-' . $backupSuffix;
        $worksDir = dirname($layoutDir);
        $backupStageDir = $worksDir . DIRECTORY_SEPARATOR . '.poff-presentation-backup-stage-' . $backupSuffix;
        if (mcpRemotePresentationPathHasSymlinkComponent($rootDir, $worksDir)
            || mcpRemotePresentationPathHasSymlinkComponent($rootDir, $backupStageDir)
            || file_exists($backupStageDir)
            || is_link($backupStageDir)
            || !@mkdir($backupStageDir, 0700)) {
            return mcpRemotePresentationError('Could not safely prepare presentation backup.');
        }
        $backupDir = $layoutDir . '.history' . DIRECTORY_SEPARATOR . $backupName;
        $stagedBackupPaths = [];
        foreach ($before as $path => $state) {
            $backupFile = $backupStageDir . DIRECTORY_SEPARATOR . basename($path);
            if (!empty($state['exists']) && !mcpRemotePresentationAtomicWrite(
                $rootDir,
                $backupFile,
                (string) $state['content']
            )) {
                mcpRemotePresentationRemoveBackup($rootDir, $backupStageDir, $stagedBackupPaths);
                return mcpRemotePresentationError('Could not create presentation backup.');
            }
            if (!empty($state['exists'])) {
                $stagedBackupPaths[] = $backupFile;
            }
        }
        $historyRoot = dirname($backupDir);
        if (mcpRemotePresentationPathHasSymlinkComponent($rootDir, $historyRoot)
            || (!is_dir($historyRoot) && !@mkdir($historyRoot, 0775, true))
            || mcpRemotePresentationPathHasSymlinkComponent($rootDir, $historyRoot)
            || file_exists($backupDir)
            || is_link($backupDir)
            || !@rename($backupStageDir, $backupDir)) {
            mcpRemotePresentationRemoveBackup($rootDir, $backupStageDir, $stagedBackupPaths);
            return mcpRemotePresentationError('Could not publish complete presentation backup.');
        }
        $backupPaths = array_map(
            static fn(string $path): string => $backupDir . DIRECTORY_SEPARATOR . basename($path),
            $stagedBackupPaths
        );
        $backupPath = '.works/' . $targetFile . '.layout.history/' . $backupName;
    }

    $transactionId = PoffLayoutMutationRecovery::begin(
        $rootDir,
        $layoutSnapshot,
        PoffConfig::fileConfigPath($targetDir, $targetFile),
        $workId
    );
    if ($transactionId === '') {
        if ($backupPath !== '') {
            mcpRemotePresentationRemoveBackup($rootDir, $backupDir, $backupPaths);
        }
        return mcpRemotePresentationError('Could not safely prepare presentation recovery before save.');
    }

    $wrapperPath = $layoutDir . DIRECTORY_SEPARATOR . 'template.hbs';
    if (!is_file($wrapperPath)) {
        $defaultWrapper = Worktype::layoutBundleAsset(Worktype::defaultLayoutName(), 'template.hbs');
        if (!is_string($defaultWrapper) || trim($defaultWrapper) === '' || !mcpRemotePresentationAtomicWrite($rootDir, $wrapperPath, $defaultWrapper)) {
            $restored = $transactionId === null
                ? (mcpRemotePresentationRestoreFiles($rootDir, $before) ?? true)
                : PoffLayoutMutationRecovery::recover($rootDir);
            if ($backupPath !== '') {
                mcpRemotePresentationRemoveBackup($rootDir, $backupDir, $backupPaths);
            }
            return mcpRemotePresentationError($restored
                ? 'Could not create local presentation wrapper.'
                : 'Could not create local presentation wrapper; layout recovery is incomplete.');
        }
    }
    foreach ($managed as $fileName => $content) {
        if (!mcpRemotePresentationAtomicWrite($rootDir, $layoutDir . DIRECTORY_SEPARATOR . $fileName, $content)) {
            $restored = $transactionId === null
                ? (mcpRemotePresentationRestoreFiles($rootDir, $before) ?? true)
                : PoffLayoutMutationRecovery::recover($rootDir);
            if ($backupPath !== '') {
                mcpRemotePresentationRemoveBackup($rootDir, $backupDir, $backupPaths);
            }
            return mcpRemotePresentationError($restored
                ? 'Could not replace complete work presentation.'
                : 'Could not replace complete work presentation; layout recovery is incomplete.');
        }
    }

    try {
        $update = PoffConfig::updateFileConfig($targetDir, $targetFile, static function (array $config) use (
            $remote,
            $managed,
            $presentation,
            $trustRemoteScript
        ): array {
            $work = is_array($config['work'] ?? null) ? $config['work'] : [];
            $layout = is_array($work['layout'] ?? null) ? $work['layout'] : [];
            foreach ([
                'template', 'css', 'js', 'sectionTemplate', 'workTemplate', 'worksTemplate',
                'storage', 'directory', 'localDirectory', 'inheritedDirectory', 'sectionDirectory',
                'baseHref', 'sectionBaseHref', 'cssHref', 'jsHref', 'assets', 'files', 'assetCount',
            ] as $legacyKey) {
                unset($layout[$legacyKey]);
            }
            $layout['mode'] = Worktype::filesystemLayoutName();
            $layout['name'] = Worktype::filesystemLayoutName();
            $layout['preset'] = 'custom';
            $work['layout'] = $layout;
            $work['presentationSource'] = [
                'url' => (string) ($remote['url'] ?? ''),
                'title' => (string) ($remote['title'] ?? $remote['path'] ?? 'Remote work'),
                'mimeType' => (string) ($remote['mimeType'] ?? ''),
                'copiedAt' => date('c'),
                'files' => array_keys($managed),
                'scriptExecutionApproved' => trim((string) $presentation['scriptJs']) !== '' && $trustRemoteScript,
            ];
            $config['work'] = $work;
            $config['updatedAt'] = date('c');
            return ['config' => $config];
        }, static fn(string $configPath, array $updatedConfig): bool => PoffLayoutMutationRecovery::markCommitting(
            $rootDir,
            $transactionId,
            $configPath,
            $updatedConfig
        ));
    } catch (Throwable $error) {
        $update = ['error' => $error->getMessage()];
    }
    if (is_string($update['error'] ?? null)) {
        $restored = PoffLayoutMutationRecovery::recover($rootDir);
        if ($backupPath !== '') {
            mcpRemotePresentationRemoveBackup($rootDir, $backupDir, $backupPaths);
        }
        return mcpRemotePresentationError((string) $update['error'] . ($restored ? '' : ' Layout recovery is incomplete.'));
    }
    $afterConfigCommit = $GLOBALS['__poff_remote_presentation_after_config_commit'] ?? null;
    if (is_callable($afterConfigCommit)) {
        $afterConfigCommit();
    }
    $recoveryWarning = null;
    if (!PoffLayoutMutationRecovery::complete($rootDir, $transactionId)
        && !PoffLayoutMutationRecovery::recover($rootDir)) {
        $recoveryWarning = 'Presentation and Work were saved, but recovery journal cleanup failed.';
    }
    $config = is_array($update['config'] ?? null) ? $update['config'] : [];

    return [
        'ok' => true,
        'route' => 'remote-work-presentation',
        'copied' => true,
        'replaced' => $localState['hasPresentation'],
        'backupPath' => $backupPath,
        'warning' => $recoveryWarning,
        'localPresentation' => mcpRemotePresentationLocalState($rootDir, $targetDir, $targetFile),
        'config' => PoffConfig::hydrateConfigLayout($config, $targetDir, $targetFile),
    ];
}

function handleRemoteWorkPresentation(array $opts): array
{
    $rootDir = (string) ($opts['rootDir'] ?? '');
    $input = is_array($opts['input'] ?? null) ? $opts['input'] : [];
    $requestOrigin = is_array($opts['requestOrigin'] ?? null) ? $opts['requestOrigin'] : [];
    $path = trim((string) ($input['path'] ?? ''), "/\\");
    $sourceUrl = trim((string) ($input['url'] ?? ''));
    $action = trim((string) ($input['action'] ?? 'inspect'));
    $access = mcpEditorAccessState($rootDir, $path);
    if (!$access['allowed']) {
        return array_merge(mcpRemotePresentationError('Edit login required.'), $access);
    }
    if ($sourceUrl === '') {
        return mcpRemotePresentationError('Enter a remote work URL.');
    }
    if (!in_array($action, ['inspect', 'copy'], true)) {
        return mcpRemotePresentationError('Unsupported presentation action.');
    }

    $localFile = mcpResolveFileInsideRoot($rootDir, $path);
    if (!is_string($localFile) || !is_file($localFile)) {
        return mcpRemotePresentationError('Local presentation target must be a file work.');
    }
    $targetSnapshot = mcpFileMutationTargetSnapshot($rootDir, $path);
    if (!is_array($targetSnapshot)) {
        return mcpRemotePresentationError('Local presentation target changed or could not be verified.');
    }

    $snapshotTarget = mcpRemotePresentationSnapshotUrl($sourceUrl, $requestOrigin);
    if (isset($snapshotTarget['error'])) {
        return mcpRemotePresentationError((string) $snapshotTarget['error']);
    }
    $snapshotUrl = (string) $snapshotTarget['url'];
    $response = mcpRemoteHttpGet(
        $snapshotUrl,
        ['Accept: application/json'],
        8388608,
        mcpRemotePresentationPrivateAccessAllowed($snapshotUrl, $requestOrigin)
    );
    $status = (int) ($response['status'] ?? 0);
    $body = (string) ($response['body'] ?? '');
    if ($status < 200 || $status >= 300) {
        return mcpRemotePresentationError('Remote work snapshot is unavailable.');
    }
    if ($body === '' || strlen($body) > MCP_REMOTE_PRESENTATION_MAX_RESPONSE_BYTES) {
        return mcpRemotePresentationError('Remote work snapshot is empty or too large.');
    }

    $snapshot = json_decode($body, true);
    $context = is_array($snapshot['context'] ?? null) ? $snapshot['context'] : [];
    $work = is_array($context['work'] ?? null) ? $context['work'] : [];
    $layout = is_array($work['layout'] ?? null) ? $work['layout'] : [];
    $presentation = [
        'workHbs' => mcpRemotePresentationSanitizeHbs((string) ($layout['sectionTemplate'] ?? $layout['defaultSectionTemplate'] ?? '')),
        'styleCss' => (string) ($layout['css'] ?? ''),
        'scriptJs' => (string) ($layout['js'] ?? ''),
    ];
    if ($presentation['workHbs'] === '' || strlen($presentation['workHbs']) > MCP_REMOTE_PRESENTATION_MAX_HBS_BYTES) {
        return mcpRemotePresentationError('Remote work does not expose a reusable work presentation.');
    }
    if (strlen($presentation['styleCss']) > MCP_REMOTE_PRESENTATION_MAX_ASSET_BYTES || strlen($presentation['scriptJs']) > MCP_REMOTE_PRESENTATION_MAX_ASSET_BYTES) {
        return mcpRemotePresentationError('Remote presentation CSS or JS is too large.');
    }

    $remotePath = trim((string) ($snapshot['meta']['path'] ?? $snapshotTarget['path'] ?? ''), "/\\");
    $remote = [
        'title' => trim((string) ($snapshot['meta']['title'] ?? $context['title'] ?? basename($remotePath))),
        'path' => $remotePath,
        'extension' => strtolower(pathinfo($remotePath, PATHINFO_EXTENSION)),
        'mimeType' => strtolower(trim((string) ($context['mimeType'] ?? ''))),
        'kind' => strtolower(trim((string) ($work['type'] ?? $snapshot['kind'] ?? ''))),
        'url' => $sourceUrl,
    ];
    $local = [
        'path' => $path,
        'extension' => strtolower(pathinfo($localFile, PATHINFO_EXTENSION)),
        'mimeType' => strtolower((string) (MediaType::detectMimeType($localFile, basename($localFile)) ?? '')),
        'kind' => strtolower(MediaType::classifyExtension(basename($localFile))),
    ];
    $compatibility = mcpRemotePresentationCompatibility($local, $remote);
    $safetyIssues = mcpRemotePresentationSafetyIssues($presentation['styleCss'], $presentation['scriptJs']);
    $compatible = $compatibility['compatible'] && $safetyIssues === [];
    $targetDir = dirname($localFile);
    $targetFile = basename($localFile);
    $scriptRequiresTrust = trim($presentation['scriptJs']) !== '';

    if ($action === 'copy') {
        if (!$compatible) {
            return mcpRemotePresentationError('Remote work presentation is not safe and compatible.', [
                'matches' => $compatibility['matches'],
                'safetyIssues' => $safetyIssues,
            ]);
        }
        // Existing direct API copies may omit the revision. Never downgrade an
        // invalid precondition to that legacy mode.
        if (array_key_exists('reviewRevision', $input)
            && (!is_string($input['reviewRevision']) || !preg_match('/^[a-f0-9]{64}$/D', $input['reviewRevision']))) {
            return mcpRemotePresentationError('Invalid presentation revision. Check the presentation again.', [
                'requiresInspection' => true,
            ]);
        }
        $trustRemoteScript = ($input['trustRemoteScript'] ?? false) === true;
        if ($scriptRequiresTrust && !$trustRemoteScript) {
            return mcpRemotePresentationError('Explicit approval is required before copying executable remote JavaScript.', [
                'requiresScriptTrust' => true,
            ]);
        }
        try {
            return PoffConfig::withNodeMutationLock($rootDir, static function () use (
                $rootDir,
                $path,
                $targetSnapshot,
                $targetDir,
                $targetFile,
                $presentation,
                $remote,
                $input,
                $trustRemoteScript
            ): array {
                $access = mcpEditorAccessState($rootDir, $path);
                if (!$access['allowed']) {
                    return array_merge(mcpRemotePresentationError('Edit authorization expired or was revoked.'), $access);
                }
                if (!mcpFileMutationTargetMatchesSnapshot($rootDir, $path, $targetSnapshot)) {
                    return mcpRemotePresentationError('Local presentation target moved or changed while the remote presentation was loading.');
                }

                return mcpRemotePresentationApply(
                    $rootDir,
                    $targetDir,
                    $targetFile,
                    $presentation,
                    $remote,
                    ($input['confirmReplace'] ?? false) === true,
                    $trustRemoteScript,
                    $targetSnapshot,
                    $input['reviewRevision'] ?? null
                );
            });
        } catch (Throwable) {
            return mcpRemotePresentationError('Could not lock the local presentation target.');
        }
    }
    $before = mcpRemotePresentationReadLayout($rootDir, PoffConfig::fileLayoutDir($targetDir, $targetFile));
    $revision = $before === null ? null
        : mcpRemotePresentationRevision($rootDir, $targetSnapshot, $before, $remote, $presentation);
    if ($revision === null || !mcpFileMutationTargetMatchesSnapshot($rootDir, $path, $targetSnapshot)) {
        return mcpRemotePresentationError('The local presentation could not be verified. Check it again.');
    }
    return [
        'ok' => true,
        'route' => 'remote-work-presentation',
        'reviewRevision' => $revision,
        'compatible' => $compatible,
        'matches' => $compatibility['matches'],
        'safetyIssues' => $safetyIssues,
        'local' => $local,
        'remote' => $remote,
        'presentation' => $presentation,
        'presentationBytes' => [
            'work.hbs' => strlen($presentation['workHbs']),
            'style.css' => strlen($presentation['styleCss']),
            'script.js' => strlen($presentation['scriptJs']),
        ],
        'scriptRequiresTrust' => $scriptRequiresTrust,
        'localPresentation' => mcpRemotePresentationLocalState($rootDir, $targetDir, $targetFile),
    ];
}
