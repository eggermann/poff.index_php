<?php
require_once __DIR__ . '/../../Core/EnvironmentFile.php';
require_once __DIR__ . '/../../Core/JsonResponseLimit.php';
require_once __DIR__ . '/../../Core/JsonRequestLimit.php';

const CMS_HTTP_TIMEOUT_SECONDS = 300;
const CMS_EDIT_JSON_BODY_MAX_BYTES = 33554432;
if (!defined('CMS_JSON_MAX_RESPONSE_BYTES')) {
    define('CMS_JSON_MAX_RESPONSE_BYTES', 33554432);
}

function cmsJsonResponse(array $payload, int $status = 200): void
{
    header('Content-Type: application/json');
    if (PoffJsonResponseLimit::fits($payload, CMS_JSON_MAX_RESPONSE_BYTES) === false) {
        http_response_code(413);
        echo json_encode([
            'ok' => false,
            'error' => 'Response exceeds the allowed size.',
            'maxBytes' => CMS_JSON_MAX_RESPONSE_BYTES,
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        http_response_code(500);
        echo '{"error":"Failed to encode JSON response."}';
        exit;
    }
    if (strlen($json) > CMS_JSON_MAX_RESPONSE_BYTES) {
        http_response_code(413);
        echo json_encode([
            'ok' => false,
            'error' => 'Response exceeds the allowed size.',
            'maxBytes' => CMS_JSON_MAX_RESPONSE_BYTES,
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }
    http_response_code($status);
    echo $json;
    exit;
}

function cmsReadJsonBody(): array
{
    $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    if (in_array($contentType, ['multipart/form-data', 'application/x-www-form-urlencoded'], true)) {
        return [];
    }

    $raw = file_get_contents('php://input', false, null, 0, CMS_EDIT_JSON_BODY_MAX_BYTES + 1);
    return is_string($raw) ? cmsDecodeEditJsonBody($raw, CMS_EDIT_JSON_BODY_MAX_BYTES) : [];
}

function cmsDecodeEditJsonBody(string $raw, int $maxBytes): array
{
    if (strlen($raw) > max(0, $maxBytes)) {
        return ['__poffRequestTooLarge' => true];
    }
    if ($raw === '') {
        return [];
    }
    if (PoffJsonRequestLimit::exceedsStructureLimit($raw)) {
        return ['__poffRequestTooComplex' => true];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function cmsIsVirtualLayoutPath(string $relativePath): bool
{
    $trimmed = trim($relativePath, "/\\");
    return $trimmed === '.layout' || str_ends_with($trimmed, '/.layout');
}

function cmsIsHiddenSystemEntry(string $entry): bool
{
    if (str_starts_with($entry, '.') && $entry !== '.htaccess') {
        return true;
    }

    return in_array($entry, [
        'poff.config.json',
        'poff.node.json',
        '.poff-node-identity.lock',
        '.poff-node-addresses.json',
        '.poff-node-addresses.lock',
        '.poff-auth.php',
        'auth.config.php',
        '.works',
        '.layout',
        '.DS_Store',
        'Thumbs.db',
        '.git',
        '.idea',
        'node_modules',
        '.edit.allow',
        'edit.allow',
        '.edit.not-allow',
        'edit.not-allow',
        'index.php',
    ], true);
}

function cmsIsHiddenSystemPath(string $relativePath): bool
{
    $normalized = str_replace('\\', '/', $relativePath);
    $segments = explode('/', $normalized);
    $lastIndex = count($segments) - 1;
    foreach ($segments as $index => $segment) {
        if ($segment === '' || ($segment === '.htaccess' && $index === $lastIndex)) {
            continue;
        }
        if (cmsIsHiddenSystemEntry($segment)) {
            return true;
        }
    }

    return false;
}

function cmsVirtualLayoutSubjectPath(string $relativePath): string
{
    $trimmed = trim($relativePath, "/\\");
    if ($trimmed === '.layout') {
        return '';
    }
    if (str_ends_with($trimmed, '/.layout')) {
        return substr($trimmed, 0, -strlen('/.layout'));
    }

    return $trimmed;
}

function cmsCurrentRequestBaseUrl(): string
{
    $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
    $scheme = ($https !== '' && $https !== 'off') ? 'https' : 'http';
    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host === '') {
        return '';
    }

    $scriptName = trim((string) ($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
    $directory = dirname('/' . $scriptName);
    $path = $directory === '/' || $directory === '\\' || $directory === '.' ? '' : $directory;

    return rtrim($scheme . '://' . $host . $path, '/');
}

function cmsLoadEnv(string $rootDir): array
{
    return PoffEnvironmentFile::load($rootDir);
}

function cmsEnvValue(array $env, string $key): ?string
{
    $value = getenv($key);
    if (is_string($value) && $value !== '') {
        return $value;
    }
    return $env[$key] ?? null;
}

function sanitizeRelativePath(string $path): string
{
    return trim(str_replace('\\', '/', $path), '/');
}

function detectFileType(string $path): string
{
    return MediaType::classifyExtension(basename($path));
}
