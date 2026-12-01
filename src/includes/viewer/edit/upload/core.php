<?php
/**
 * Upload core helpers.
 */

require_once __DIR__ . '/../../../Core/RemoteFeedImport.php';
require_once __DIR__ . '/../../../node-access-policy.php';

function cmsUploadStoredItem(string $name, array $extra = []): array
{
    return array_merge([
        'name' => $name,
        'path' => $name,
    ], $extra);
}

function cmsUploadErrorResult(string $message): array
{
    return [
        'stored' => [],
        'errors' => [$message],
    ];
}

function cmsUploadStoredResult(string $name, array $extra = []): array
{
    return [
        'stored' => [cmsUploadStoredItem($name, $extra)],
        'errors' => [],
    ];
}

function cmsEnsureUploadDirectory(string $targetDir, string $errorMessage = 'Failed to create target directory.'): ?array
{
    if (is_dir($targetDir) || (mkdir($targetDir, 0755, true) || is_dir($targetDir))) {
        return null;
    }

    return cmsUploadErrorResult($errorMessage);
}

function cmsCollectUploadedEntries(array $files): array
{
    $entries = [];
    $names = $files['name'] ?? [];
    $tmpNames = $files['tmp_name'] ?? [];
    $errors = $files['error'] ?? [];
    $sizes = $files['size'] ?? [];
    $types = $files['type'] ?? [];

    if (!is_array($names) || !is_array($tmpNames) || !is_array($errors)) {
        return [];
    }

    foreach ($names as $index => $name) {
        $tmpName = (string) ($tmpNames[$index] ?? '');
        $error = (int) ($errors[$index] ?? UPLOAD_ERR_NO_FILE);
        if ($tmpName === '' || $error !== UPLOAD_ERR_OK) {
            continue;
        }

        $entries[] = [
            'name' => (string) $name,
            'tmp_name' => $tmpName,
            'error' => $error,
            'size' => (int) ($sizes[$index] ?? 0),
            'type' => (string) ($types[$index] ?? ''),
        ];
    }

    return $entries;
}

function cmsStoreUploadEntries(string $targetDir, array $entries): array
{
    $stored = [];
    $errors = [];

    $dirError = cmsEnsureUploadDirectory($targetDir);
    if ($dirError !== null) {
        return $dirError;
    }

    foreach ($entries as $entry) {
        $name = cmsUploadSafeName((string) ($entry['name'] ?? ''));
        $tmpName = (string) ($entry['tmp_name'] ?? '');
        if ($name === '' || $tmpName === '') {
            $errors[] = 'Invalid upload entry.';
            continue;
        }
        if (PoffRemoteFeedImport::isUnsafePublicServerFilename($name)) {
            $errors[] = 'Server-executable, active-content, or server-configuration files cannot be uploaded into a public Work.';
            continue;
        }

        $targetPath = $targetDir . DIRECTORY_SEPARATOR . $name;
        if (is_link($targetPath)) {
            $errors[] = 'Refusing to replace a linked upload target: ' . $name . '.';
            continue;
        }
        if (!is_uploaded_file($tmpName) && !is_file($tmpName)) {
            $errors[] = 'Upload source missing for ' . $name . '.';
            continue;
        }

        // Finish bytes privately before replacing a public Work. Concurrent
        // readers see a complete old/new file, never an in-progress copy.
        $temporaryPath = @tempnam($targetDir, '.poff-upload-');
        if (!is_string($temporaryPath) || realpath(dirname($temporaryPath)) !== realpath($targetDir)) {
            if (is_string($temporaryPath)) {
                @unlink($temporaryPath);
            }
            $errors[] = 'Failed to allocate upload storage for ' . $name . '.';
            continue;
        }
        $existingMode = is_file($targetPath) ? @fileperms($targetPath) : false;
        $mode = is_int($existingMode) ? ($existingMode & 0666) : (0666 & ~umask());
        try {
            $ok = is_uploaded_file($tmpName)
                ? move_uploaded_file($tmpName, $temporaryPath)
                : @copy($tmpName, $temporaryPath);
            $ok = $ok && @chmod($temporaryPath, $mode)
                && !is_link($targetPath)
                && (!file_exists($targetPath) || (is_file($targetPath) && is_writable($targetPath)))
                && @rename($temporaryPath, $targetPath);
        } finally {
            if (is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
        if (!$ok) {
            $errors[] = 'Failed to store ' . $name . '.';
            continue;
        }

        $stored[] = cmsUploadStoredItem($name);
    }

    return [
        'stored' => $stored,
        'errors' => $errors,
    ];
}

function cmsCreateBlankFile(string $targetDir, string $fileName, string $contents = ''): array
{
    $name = cmsUploadSafeName($fileName);
    if ($name === '') {
        return cmsUploadErrorResult('Invalid file name.');
    }
    $isGeneratedDefaultHtaccess = strtolower($name) === '.htaccess' && trim($contents) === '';
    if (PoffRemoteFeedImport::isUnsafePublicServerFilename($name) && !$isGeneratedDefaultHtaccess) {
        return cmsUploadErrorResult('Server-executable, active-content, or server-configuration files cannot be created in a public Work.');
    }

    $dirError = cmsEnsureUploadDirectory($targetDir);
    if ($dirError !== null) {
        return $dirError;
    }

    $targetPath = $targetDir . DIRECTORY_SEPARATOR . $name;
    if ($name === '.htaccess' && trim($contents) === '') {
        $contents = cmsDefaultHtaccessContents();
    }
    $handle = @fopen($targetPath, 'xb');
    if (!is_resource($handle)) {
        return cmsUploadErrorResult('Failed to create blank file.');
    }
    $written = 0;
    $contentsLength = strlen($contents);
    while ($written < $contentsLength) {
        $chunkLength = @fwrite($handle, substr($contents, $written));
        if (!is_int($chunkLength) || $chunkLength < 1) {
            fclose($handle);
            @unlink($targetPath);
            return cmsUploadErrorResult('Failed to create blank file.');
        }
        $written += $chunkLength;
    }
    $flushed = @fflush($handle);
    fclose($handle);
    if (!$flushed) {
        @unlink($targetPath);
        return cmsUploadErrorResult('Failed to create blank file.');
    }

    return cmsUploadStoredResult($name);
}

function cmsDefaultHtaccessContents(): string
{
    return cmsNodeAccessPolicyApacheRules() . "\n\n" . <<<'HTACCESS'
# Poff iframe policy
# External link origins are added to frame-ancestors when a link is saved.

<IfModule mod_headers.c>
    Header always set X-Frame-Options "SAMEORIGIN"
    Header always set Content-Security-Policy "frame-ancestors 'self';"
</IfModule>
HTACCESS;
}

function cmsCreateFolder(string $targetDir, string $folderName): array
{
    $name = cmsUploadSafeName($folderName);
    if ($name === '') {
        return cmsUploadErrorResult('Invalid folder name.');
    }

    $targetPath = $targetDir . DIRECTORY_SEPARATOR . $name;
    if (is_file($targetPath)) {
        return cmsUploadErrorResult('A file with that name already exists.');
    }
    if (is_dir($targetPath)) {
        return cmsUploadErrorResult('Folder already exists.');
    }
    $dirError = cmsEnsureUploadDirectory($targetDir);
    if ($dirError !== null) {
        return $dirError;
    }
    if (!mkdir($targetPath, 0755, true) && !is_dir($targetPath)) {
        return cmsUploadErrorResult('Failed to create folder.');
    }

    return cmsUploadStoredResult($name);
}

function cmsUploadSafeName(string $name): string
{
    $name = trim($name);
    $name = str_replace(["\0", '/', '\\'], '-', $name);
    $name = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $name) ?? '';
    $name = trim($name, '-');
    return $name;
}
