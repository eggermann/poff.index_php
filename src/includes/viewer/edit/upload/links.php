<?php
/**
 * Upload helpers for link entries and iframe policy.
 */

if (!defined('CMS_HTACCESS_FRAME_POLICY_MAX_BYTES')) {
    define('CMS_HTACCESS_FRAME_POLICY_MAX_BYTES', 1048576);
}

function cmsExternalSubmissionSettings(array $config): array
{
    $source = is_array($config['externalSubmissions'] ?? null) ? $config['externalSubmissions'] : [];
    $whitelist = [];
    foreach (is_array($source['whitelist'] ?? null) ? $source['whitelist'] : [] as $entry) {
        if (!is_scalar($entry)) {
            continue;
        }
        $candidate = trim((string) $entry);
        if ($candidate === '') {
            continue;
        }
        $parts = parse_url(str_contains($candidate, '://') ? $candidate : "https://{$candidate}");
        $host = strtolower(trim((string) (is_array($parts) ? ($parts['host'] ?? '') : '')));
        if ($host !== '' && !in_array($host, $whitelist, true)) {
            $whitelist[] = $host;
        }
    }

    return [
        'enabled' => !empty($source['enabled']),
        'whitelistEnabled' => array_key_exists('whitelistEnabled', $source) ? !empty($source['whitelistEnabled']) : true,
        'whitelist' => $whitelist,
        'maxPending' => min(20, max(1, (int) ($source['maxPending'] ?? 5))),
    ];
}

function cmsPendingExternalLinkLimit(array $settings = []): int
{
    return min(20, max(1, (int) ($settings['maxPending'] ?? 5)));
}

function cmsExternalSubmissionUrlAllowed(string $url, array $settings): bool
{
    if (empty($settings['enabled'])) {
        return false;
    }
    if (empty($settings['whitelistEnabled'])) {
        return true;
    }
    $host = strtolower(trim((string) (parse_url($url, PHP_URL_HOST) ?? '')));
    return $host !== '' && in_array($host, $settings['whitelist'] ?? [], true);
}

function cmsCountPendingExternalLinks(array $tree): int
{
    $count = 0;
    foreach ($tree as $item) {
        if (!is_array($item)) {
            continue;
        }
        if (($item['type'] ?? '') !== 'link') {
            continue;
        }
        if ((string) ($item['approvalStatus'] ?? '') !== 'pending') {
            continue;
        }
        $count++;
    }

    return $count;
}

function cmsIsAllowedExternalPoffLink(string $url): bool
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return false;
    }

    $parts = parse_url($trimmed);
    if (!is_array($parts)) {
        return false;
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return false;
    }

    parse_str((string) ($parts['query'] ?? ''), $query);
    $view = (string) ($query['view'] ?? '');
    $path = trim((string) ($query['path'] ?? ''));
    $file = trim((string) ($query['file'] ?? ''));

    if ($view === '1' && ($path !== '' || $file !== '')) {
        return true;
    }

    $fragment = trim((string) ($parts['fragment'] ?? ''));
    if ($fragment === '') {
        return false;
    }

    $hashPath = trim(preg_replace('/^[!\\/]+/', '', $fragment) ?? '', "/\\ \t\n\r\0\x0B");
    return $hashPath !== '';
}

function cmsNormalizeExternalLinkCategories(mixed $value): array
{
    $source = is_array($value)
        ? $value
        : (is_string($value) ? (preg_split('/\r?\n|,/', $value) ?: []) : []);
    $categories = [];
    foreach ($source as $candidate) {
        if (!is_scalar($candidate)) {
            continue;
        }
        $normalized = strtolower(trim((string) $candidate));
        $normalized = substr($normalized, 0, 24);
        if ($normalized === '' || in_array($normalized, $categories, true)) {
            continue;
        }
        $categories[] = $normalized;
        if (count($categories) >= 12) {
            break;
        }
    }
    return $categories;
}

function cmsNormalizeExternalPoffNode(mixed $value, string $pageUrl): array
{
    if (!is_array($value)) {
        return [];
    }
    $pageHost = strtolower((string) (parse_url($pageUrl, PHP_URL_HOST) ?? ''));
    if ($pageHost === '') {
        return [];
    }

    $node = ['protocol' => 'poff-node/1'];
    foreach (['baseUrl', 'workCatalogUrl', 'converterCatalogUrl'] as $key) {
        $url = trim((string) ($value[$key] ?? ''));
        $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? ''));
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host !== $pageHost) {
            continue;
        }
        $node[$key] = $url;
    }
    return count($node) > 1 ? $node : [];
}

function cmsCreateLinkEntry(string $targetDir, string $label, string $linkUrl, array $options = []): array
{
    $target = trim($linkUrl);
    if ($target === '') {
        return cmsUploadErrorResult('Enter a link URL.');
    }

    $scheme = strtolower((string) parse_url($target, PHP_URL_SCHEME));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return cmsUploadErrorResult('Link URLs must start with http:// or https://.');
    }

    $pendingApproval = !empty($options['pendingApproval']);
    $externalSettings = is_array($options['externalSubmissionSettings'] ?? null)
        ? $options['externalSubmissionSettings']
        : [];
    if ($pendingApproval && empty($externalSettings['enabled'])) {
        return cmsUploadErrorResult('This node does not accept external work submissions.');
    }
    if ($pendingApproval && !cmsIsAllowedExternalPoffLink($target)) {
        return cmsUploadErrorResult('Only links from another Poff system are allowed. Use a viewer URL with ?view=1&path=..., ?view=1&file=..., or a hash route like #/work-name.');
    }
    if ($pendingApproval && !cmsExternalSubmissionUrlAllowed($target, $externalSettings)) {
        return cmsUploadErrorResult('This Poff node is not on this host\'s external-work whitelist.');
    }

    $baseUrl = cmsNormalizeRemoteBaseUrl($target);

    $dirError = cmsEnsureUploadDirectory($targetDir);
    if ($dirError !== null) {
        return $dirError;
    }

    $categories = cmsNormalizeExternalLinkCategories($options['categories'] ?? []);
    $poffNode = cmsNormalizeExternalPoffNode($options['poffNode'] ?? [], $target);
    $now = date('c');
    $configPath = PoffConfig::configPath($targetDir);
    $dirPath = dirname($configPath);
    $dirError = cmsEnsureUploadDirectory($dirPath, 'Failed to create config directory.');
    if ($dirError !== null) {
        return $dirError;
    }

    $update = PoffConfig::updateFolderConfig(
        $targetDir,
        static function (array $config) use (
            $pendingApproval,
            $target,
            $label,
            $categories,
            $poffNode,
            $externalSettings,
            $baseUrl,
            $now
        ): array {
            $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];

            if ($pendingApproval && isset($config['work']['capabilities']['host'])) {
                return ['config' => $config, 'error' => 'Submit a direct reference through this Host.'];
            }
            if ($pendingApproval) {
                foreach ($tree as &$existingItem) {
                    if (
                        !is_array($existingItem)
                        || empty($existingItem['externalSubmission'])
                        || trim((string) ($existingItem['linkUrl'] ?? '')) !== $target
                    ) {
                        continue;
                    }
                    $existingItem['title'] = trim($label) !== '' ? trim($label) : (string) ($existingItem['title'] ?? $existingItem['name'] ?? 'Poff node');
                    $existingItem['categories'] = $categories;
                    $existingItem['work'] = array_merge(
                        is_array($existingItem['work'] ?? null) ? $existingItem['work'] : [],
                        ['type' => 'link', 'categories' => $categories]
                    );
                    if ($poffNode !== []) {
                        $existingItem['poffNode'] = $poffNode;
                    }
                    $existingItem['modifiedAt'] = $now;
                    $existingName = (string) ($existingItem['name'] ?? 'poff-node');
                    $existingPendingApproval = (string) ($existingItem['approvalStatus'] ?? '') !== 'approved';
                    unset($existingItem);

                    $config['tree'] = $tree;
                    $config['treeHash'] = hash('sha256', json_encode($tree));
                    $config['updatedAt'] = $now;
                    return [
                        'config' => $config,
                        'error' => null,
                        'stored' => [
                            'name' => $existingName,
                            'linkUrl' => $target,
                            'baseUrl' => $baseUrl !== '' ? $baseUrl : $target,
                            'pendingApproval' => $existingPendingApproval,
                            'updatedRegistration' => true,
                        ],
                    ];
                }
                unset($existingItem);
            }

            if ($pendingApproval && cmsCountPendingExternalLinks($tree) >= cmsPendingExternalLinkLimit($externalSettings)) {
                return ['config' => $config, 'error' => 'Too many external links are waiting for approval in this folder.'];
            }

            $baseName = cmsUploadSafeName($label);
            if ($baseName === '') {
                $host = (string) (parse_url($target, PHP_URL_HOST) ?? '');
                $path = (string) (parse_url($target, PHP_URL_PATH) ?? '');
                $baseName = cmsUploadSafeName(trim($host . ' ' . basename($path)));
            }
            if ($baseName === '') {
                $baseName = 'poff-link';
            }

            $existingNames = [];
            foreach ($tree as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $name = trim((string) ($item['name'] ?? ''));
                if ($name !== '') {
                    $existingNames[$name] = true;
                }
            }

            $name = $baseName;
            $suffix = 2;
            while (isset($existingNames[$name])) {
                $name = $baseName . '-' . $suffix;
                $suffix++;
            }

            $treeItem = [
                'name' => $name,
                'title' => trim($label) !== '' ? trim($label) : $name,
                'slug' => class_exists('PoffConfig') ? PoffConfig::slugify($name) : $name,
                'type' => 'link',
                'kind' => 'link',
                'path' => $name,
                'linkUrl' => $target,
                'baseUrl' => $baseUrl !== '' ? $baseUrl : $target,
                'visible' => !$pendingApproval,
                'modifiedAt' => $now,
            ];
            if ($categories !== [] || $poffNode !== []) {
                $treeItem['categories'] = $categories;
                $treeItem['work'] = [
                    'type' => 'link',
                    'categories' => $categories,
                ];
            }
            if ($poffNode !== []) {
                $treeItem['poffNode'] = $poffNode;
            }
            if ($pendingApproval) {
                $treeItem['externalSubmission'] = true;
                $treeItem['approvalStatus'] = 'pending';
                $treeItem['submittedAt'] = $now;
            }
            $tree[] = $treeItem;
            $config['tree'] = $tree;
            $config['treeHash'] = hash('sha256', json_encode($tree));
            $config['updatedAt'] = $now;

            return [
                'config' => $config,
                'error' => null,
                'stored' => [
                    'name' => $name,
                    'linkUrl' => $target,
                    'baseUrl' => $baseUrl !== '' ? $baseUrl : $target,
                    'pendingApproval' => $pendingApproval,
                ],
            ];
        }
    );

    if (($update['error'] ?? null) !== null) {
        return cmsUploadErrorResult((string) $update['error']);
    }

    $stored = is_array($update['stored'] ?? null) ? $update['stored'] : [];
    if (!$pendingApproval) {
        $htaccessDir = trim((string) ($options['htaccessDir'] ?? ''));
        cmsEnsureHtaccessFrameAncestorForUrl($htaccessDir !== '' ? $htaccessDir : $targetDir, $target);
    }

    $name = trim((string) ($stored['name'] ?? ''));
    unset($stored['name']);
    return cmsUploadStoredResult($name, $stored);
}

function cmsSetFolderVisibleState(string $parentDir, string $folderName, bool $visible): bool
{
    $name = cmsUploadSafeName($folderName);
    if ($name === '' || !is_dir($parentDir)) {
        return false;
    }

    try {
        $update = PoffConfig::updateFolderConfig(
            $parentDir,
            static function (array $config) use ($name, $visible): array {
                $tree = is_array($config['tree'] ?? null) ? $config['tree'] : [];
                $changed = false;
                $found = false;
                foreach ($tree as &$item) {
                    if (!is_array($item) || (string) ($item['name'] ?? '') !== $name) {
                        continue;
                    }
                    $found = true;
                    if (!array_key_exists('visible', $item) || (bool) $item['visible'] !== $visible) {
                        $item['visible'] = $visible;
                        $changed = true;
                    }
                    break;
                }
                unset($item);

                if (!$found) {
                    return ['config' => $config, 'error' => 'Destination folder is no longer listed in its Parentfolder.'];
                }
                if ($changed) {
                    $config['tree'] = $tree;
                    $config['treeHash'] = hash('sha256', json_encode($tree));
                    $config['updatedAt'] = date('c');
                }

                return ['config' => $config, 'error' => null];
            }
        );
    } catch (Throwable) {
        return false;
    }

    return ($update['error'] ?? null) === null;
}

function cmsNormalizeRemoteBaseUrl(string $url): string
{
    $trimmed = trim($url);
    if ($trimmed === '') {
        return '';
    }

    $parts = parse_url($trimmed);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return rtrim($trimmed, '/');
    }

    $normalized = $parts['scheme'] . '://' . $parts['host'];
    if (isset($parts['port'])) {
        $normalized .= ':' . $parts['port'];
    }
    $path = trim((string) ($parts['path'] ?? ''), '/');
    if ($path !== '') {
        $normalized .= '/' . $path;
    }

    return rtrim($normalized, '/');
}

function cmsExternalFrameAncestorOrigin(string $url): string
{
    $trimmed = trim($url);
    if ($trimmed === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $trimmed) === 1) {
        return '';
    }

    $parts = parse_url($trimmed);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])
        || isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }

    $scheme = strtolower((string) $parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return '';
    }

    $host = strtolower((string) $parts['host']);
    $unwrappedHost = trim($host, '[]');
    $isIpAddress = filter_var($unwrappedHost, FILTER_VALIDATE_IP) !== false;
    if (!$isIpAddress && preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*\.?$/iD', $host) !== 1) {
        return '';
    }
    if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
        return '';
    }

    $originHost = str_contains($unwrappedHost, ':') ? '[' . $unwrappedHost . ']' : $unwrappedHost;
    $origin = $scheme . '://' . $originHost;
    if (isset($parts['port'])) {
        $origin .= ':' . $parts['port'];
    }

    return $origin;
}

function cmsAppendFrameAncestorToPolicy(string $policyLine, string $origin): string
{
    if ($origin === '' || strpos($policyLine, 'frame-ancestors') === false) {
        return $policyLine;
    }

    return preg_replace_callback(
        '/(frame-ancestors\s+)([^;"]+)(;?)/i',
        static function (array $matches) use ($origin): string {
            $sources = preg_split('/\s+/', trim((string) ($matches[2] ?? ''))) ?: [];
            if (in_array('*', $sources, true) || in_array("'none'", $sources, true)) {
                $sources = ["'self'"];
            }
            if (!in_array($origin, $sources, true)) {
                $sources[] = $origin;
            }
            $directive = (string) ($matches[1] ?? 'frame-ancestors ') . implode(' ', $sources);
            return $directive . ((string) ($matches[3] ?? '') === ';' ? ';' : '');
        },
        $policyLine,
        1
    ) ?? $policyLine;
}

function cmsUnsetXFrameOptionsForExternalEmbed(array &$lines): bool
{
    $updated = false;
    foreach ($lines as $index => $line) {
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        if (preg_match('/^Header\s+(?:always\s+)?(?:set|append|add|merge|setifempty)\s+X-Frame-Options\b/i', $trimmed) !== 1) {
            continue;
        }
        $lines[$index] = '    Header always unset X-Frame-Options';
        $updated = true;
    }
    return $updated;
}

function cmsEnsureHtaccessFrameAncestorForUrl(string $targetDir, string $url): void
{
    $origin = cmsExternalFrameAncestorOrigin($url);
    if ($origin === '') {
        return;
    }

    $dirError = cmsEnsureUploadDirectory($targetDir);
    if ($dirError !== null) {
        return;
    }

    $htaccessPath = rtrim($targetDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '.htaccess';
    if (is_link($htaccessPath) || (file_exists($htaccessPath) && !is_file($htaccessPath))) {
        return;
    }
    $contents = '';
    if (is_file($htaccessPath)) {
        $handle = @fopen($htaccessPath, 'rb');
        if (!is_resource($handle)) {
            return;
        }
        try {
            $stat = fstat($handle);
            if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
                return;
            }
            $contents = stream_get_contents($handle, CMS_HTACCESS_FRAME_POLICY_MAX_BYTES + 1);
        } finally {
            fclose($handle);
        }
        if (!is_string($contents) || strlen($contents) > CMS_HTACCESS_FRAME_POLICY_MAX_BYTES) {
            return;
        }
    }
    if (trim($contents) === '') {
        $contents = cmsDefaultHtaccessContents();
    }

    $lines = preg_split("/\r\n|\n|\r/", $contents) ?: [];
    $updated = false;
    foreach ($lines as $index => $line) {
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        if (stripos($line, 'Header always set Content-Security-Policy') === false || stripos($line, 'frame-ancestors') === false) {
            continue;
        }
        $nextLine = cmsAppendFrameAncestorToPolicy($line, $origin);
        if ($nextLine !== $line) {
            $lines[$index] = $nextLine;
        }
        $updated = true;
        break;
    }

    $xFrameOptionsUpdated = cmsUnsetXFrameOptionsForExternalEmbed($lines);

    if (!$updated) {
        $block = [
            '',
            '# Allow embedding by this Node and linked external client origins',
            '<IfModule mod_headers.c>',
            '    Header always unset X-Frame-Options',
            '    Header always set Content-Security-Policy "frame-ancestors \'self\' ' . $origin . ';"',
            '</IfModule>',
        ];
        $contents = rtrim($contents);
        $contents .= ($contents === '' ? '' : PHP_EOL) . implode(PHP_EOL, $block) . PHP_EOL;
    } else {
        if (!$xFrameOptionsUpdated) {
            $lines[] = '<IfModule mod_headers.c>';
            $lines[] = '    Header always unset X-Frame-Options';
            $lines[] = '</IfModule>';
        }
        $contents = implode(PHP_EOL, $lines);
        if ($contents !== '' && !str_ends_with($contents, PHP_EOL)) {
            $contents .= PHP_EOL;
        }
    }

    $temporaryPath = @tempnam($targetDir, '.poff-htaccess-');
    if (!is_string($temporaryPath) || $temporaryPath === '') {
        return;
    }
    $existingPermissions = is_file($htaccessPath) ? @fileperms($htaccessPath) : false;
    $permissions = is_int($existingPermissions)
        ? ($existingPermissions & 0666)
        : (0666 & ~umask());
    $written = @file_put_contents($temporaryPath, $contents, LOCK_EX);
    $ok = $written === strlen($contents)
        && @chmod($temporaryPath, $permissions)
        && !is_link($htaccessPath)
        && @rename($temporaryPath, $htaccessPath);
    if (!$ok) {
        @unlink($temporaryPath);
    }
}
