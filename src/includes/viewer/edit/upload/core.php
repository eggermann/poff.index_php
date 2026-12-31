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

function cmsUploadTemporaryLeasePath(string $temporaryPath): string
{
    return $temporaryPath . '.lease';
}

function cmsUploadTemporaryLeaseRecord(string $temporaryPath): ?string
{
    // A successful SAPI upload may have replaced the reserved inode. Rebind
    // the lease and check the published byte count against the current file.
    clearstatcache(false, $temporaryPath);
    $stat = @lstat($temporaryPath);
    if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
        return null;
    }
    $record = json_encode([
        'schemaVersion' => 1,
        'temporaryName' => basename($temporaryPath),
        'device' => (int) ($stat['dev'] ?? -1),
        'inode' => (int) ($stat['ino'] ?? -1),
    ], JSON_UNESCAPED_SLASHES);
    return is_string($record) && (int) ($stat['dev'] ?? -1) >= 0 && (int) ($stat['ino'] ?? -1) >= 0
        ? $record
        : null;
}

function cmsUploadOpenTemporaryLease(string $temporaryPath)
{
    $record = cmsUploadTemporaryLeaseRecord($temporaryPath);
    if (!is_string($record)) {
        return false;
    }
    $leasePath = cmsUploadTemporaryLeasePath($temporaryPath);
    // Protect the interval between creating the lease and locking it. Recovery
    // checks this short-lived stage lock before it tries to claim a new lease.
    $stage = @fopen($temporaryPath, 'rb');
    if (!is_resource($stage)) {
        return false;
    }
    try {
        if (!@flock($stage, LOCK_EX | LOCK_NB)) {
            return false;
        }
        $lease = @fopen($leasePath, 'x+b');
        $locked = is_resource($lease) && @flock($lease, LOCK_EX | LOCK_NB);
    } finally {
        fclose($stage);
    }
    if (!$locked || !@chmod($leasePath, 0600)) {
        if (is_resource($lease)) {
            @flock($lease, LOCK_UN);
            fclose($lease);
            if (!is_link($leasePath)) {
                @unlink($leasePath);
            }
        }
        return false;
    }
    if (fwrite($lease, $record) !== strlen($record) || !fflush($lease)) {
        @flock($lease, LOCK_UN);
        fclose($lease);
        if (!is_link($leasePath)) {
            @unlink($leasePath);
        }
        return false;
    }
    return $lease;
}

function cmsUploadUpdateTemporaryLease($lease, string $temporaryPath): bool
{
    if (!is_resource($lease)) {
        return false;
    }
    $record = cmsUploadTemporaryLeaseRecord($temporaryPath);
    if (!is_string($record) || !@ftruncate($lease, 0) || !rewind($lease)) {
        return false;
    }
    return fwrite($lease, $record) === strlen($record) && fflush($lease);
}

function cmsUploadReleaseTemporaryLease(string $temporaryPath, $lease): void
{
    $leasePath = cmsUploadTemporaryLeasePath($temporaryPath);
    if (!is_link($leasePath) && is_file($leasePath)) {
        @unlink($leasePath);
    }
    if (is_resource($lease)) {
        @flock($lease, LOCK_UN);
        fclose($lease);
    }
}

/** Remove only abandoned private upload temporaries whose locked lease proves file identity. */
function cmsUploadRecoverTemporaryFiles(string $targetDir): bool
{
    if (is_link($targetDir) || !is_dir($targetDir)) {
        return false;
    }
    $directory = @opendir($targetDir);
    if (!is_resource($directory)) {
        return false;
    }
    $seen = 0;
    try {
        while (($name = readdir($directory)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $seen++;
            if ($seen > 5000) {
                return false;
            }
            if (preg_match('/^(\.poff-upload-[A-Za-z0-9]{6,32})(?:\.lease)?$/D', $name, $match) !== 1) {
                continue;
            }

            $temporaryPath = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . $match[1];
            $leasePath = cmsUploadTemporaryLeasePath($temporaryPath);
            clearstatcache();
            if (is_link($temporaryPath) || is_link($leasePath)) {
                return false;
            }
            $leaseInfo = @lstat($leasePath);
            if ($leaseInfo === false) {
                // A crash before lease creation leaves an unproven temp; preserve it.
                continue;
            }
            if (($leaseInfo['mode'] & 0170000) !== 0100000) {
                return false;
            }
            if (is_file($temporaryPath)) {
                $stage = @fopen($temporaryPath, 'rb');
                if (is_resource($stage)) {
                    $initializing = !@flock($stage, LOCK_EX | LOCK_NB);
                    fclose($stage);
                    if ($initializing) {
                        continue;
                    }
                }
            }
            $lease = @fopen($leasePath, 'rb');
            if (!is_resource($lease)) {
                // Another writer may have published and removed its lease since readdir().
                clearstatcache();
                if (!file_exists($leasePath) && !is_link($leasePath)
                    && !file_exists($temporaryPath) && !is_link($temporaryPath)) {
                    continue;
                }
                return false;
            }
            $leaseStat = fstat($lease);
            if (!is_array($leaseStat) || (($leaseStat['mode'] ?? 0) & 0170000) !== 0100000) {
                fclose($lease);
                return false;
            }
            if (!@flock($lease, LOCK_EX | LOCK_NB)) {
                fclose($lease);
                continue;
            }

            // A lock on an unlinked file does not protect a new lease at the same path.
            clearstatcache();
            $currentLease = @lstat($leasePath);
            $temporaryExists = file_exists($temporaryPath) || is_link($temporaryPath);
            if ($currentLease === false && !$temporaryExists && !is_link($leasePath)) {
                fclose($lease);
                continue;
            }
            if (!is_array($currentLease) || $currentLease['dev'] !== $leaseStat['dev']
                || $currentLease['ino'] !== $leaseStat['ino']) {
                fclose($lease);
                return false;
            }
            rewind($lease);
            $contents = stream_get_contents($lease, 513);
            $record = is_string($contents) ? json_decode($contents, true) : null;
            $validRecord = is_array($record)
                && ($record['schemaVersion'] ?? null) === 1
                && ($record['temporaryName'] ?? null) === $match[1]
                && is_int($record['device'] ?? null)
                && is_int($record['inode'] ?? null);
            $temporaryStat = $temporaryExists ? @lstat($temporaryPath) : false;
            if (!$validRecord
                || ($temporaryExists
                    && (!is_array($temporaryStat)
                        || (($temporaryStat['mode'] ?? 0) & 0170000) !== 0100000
                        || (int) ($temporaryStat['dev'] ?? -1) !== $record['device']
                        || (int) ($temporaryStat['ino'] ?? -1) !== $record['inode']))) {
                @flock($lease, LOCK_UN);
                fclose($lease);
                return false;
            }
            if ($temporaryExists && !@unlink($temporaryPath)) {
                @flock($lease, LOCK_UN);
                fclose($lease);
                return false;
            }
            clearstatcache(true, $temporaryPath);
            if (file_exists($temporaryPath) || is_link($temporaryPath)
                || is_link($leasePath) || !@unlink($leasePath)) {
                @flock($lease, LOCK_UN);
                fclose($lease);
                return false;
            }
            @flock($lease, LOCK_UN);
            fclose($lease);
            clearstatcache(true, $leasePath);
            if (file_exists($leasePath) || is_link($leasePath)) {
                return false;
            }
        }
    } finally {
        closedir($directory);
    }
    return true;
}

function cmsEnsureUploadDirectory(string $targetDir, string $errorMessage = 'Failed to create target directory.'): ?array
{
    if (is_dir($targetDir) || (mkdir($targetDir, 0755, true) || is_dir($targetDir))) {
        return null;
    }

    return cmsUploadErrorResult($errorMessage);
}

function cmsUploadParserErrorMessage(int $error): string
{
    return match ($error) {
        UPLOAD_ERR_INI_SIZE => 'Upload exceeded the server upload size limit.',
        UPLOAD_ERR_FORM_SIZE => 'Upload exceeded the form upload size limit.',
        UPLOAD_ERR_PARTIAL => 'Upload was incomplete.',
        UPLOAD_ERR_NO_TMP_DIR => 'Server upload temporary directory is unavailable.',
        UPLOAD_ERR_CANT_WRITE => 'Server failed to write the uploaded file.',
        UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the upload.',
        default => 'Upload failed while receiving the file.',
    };
}

/** Report PHP multipart parser failures without treating partial temp files as valid uploads. */
function cmsCollectUploadParserErrors(array $files): array
{
    $errors = $files['error'] ?? [];
    if (!is_array($errors)) {
        return [];
    }

    $messages = [];
    foreach ($errors as $error) {
        $error = (int) $error;
        if (in_array($error, [UPLOAD_ERR_OK, UPLOAD_ERR_NO_FILE], true)) {
            continue;
        }
        $messages[] = cmsUploadParserErrorMessage($error);
    }
    return $messages;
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
    $nameCounts = [];

    foreach ($entries as $entry) {
        $candidateName = cmsUploadSafeName((string) ($entry['name'] ?? ''));
        if ($candidateName !== '') {
            $nameCounts[$candidateName] = ($nameCounts[$candidateName] ?? 0) + 1;
        }
    }

    $dirError = cmsEnsureUploadDirectory($targetDir);
    if ($dirError !== null) {
        return $dirError;
    }
    if (!cmsUploadRecoverTemporaryFiles($targetDir)) {
        return cmsUploadErrorResult('Could not inspect private upload staging.');
    }

    foreach ($entries as $entry) {
        $name = cmsUploadSafeName((string) ($entry['name'] ?? ''));
        $tmpName = (string) ($entry['tmp_name'] ?? '');
        if ($name === '' || $tmpName === '') {
            $errors[] = 'Invalid upload entry.';
            continue;
        }
        if (($nameCounts[$name] ?? 0) > 1) {
            $errors[] = 'Multiple upload names resolve to the same public filename: ' . $name . '.';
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
        $sourceState = @stat($tmpName);
        if (!is_array($sourceState) || (($sourceState['mode'] ?? 0) & 0170000) !== 0100000) {
            $errors[] = 'Upload source could not be inspected for ' . $name . '.';
            continue;
        }
        $expectedBytes = (int) ($sourceState['size'] ?? -1);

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
        $temporaryLease = cmsUploadOpenTemporaryLease($temporaryPath);
        if (!is_resource($temporaryLease)) {
            @unlink($temporaryPath);
            $errors[] = 'Failed to protect upload staging for ' . $name . '.';
            continue;
        }
        $existingMode = is_file($targetPath) ? @fileperms($targetPath) : false;
        $mode = is_int($existingMode) ? ($existingMode & 0666) : (0666 & ~umask());
        try {
            if (is_uploaded_file($tmpName)) {
                $ok = move_uploaded_file($tmpName, $temporaryPath);
            } else {
                $copy = $GLOBALS['__poff_upload_copy'] ?? null;
                $ok = is_callable($copy)
                    ? $copy($tmpName, $temporaryPath)
                    : @copy($tmpName, $temporaryPath);
            }
            $ok = $ok && cmsUploadUpdateTemporaryLease($temporaryLease, $temporaryPath);
            $temporaryState = $ok ? @stat($temporaryPath) : false;
            $ok = $ok && is_array($temporaryState)
                && (($temporaryState['mode'] ?? 0) & 0170000) === 0100000
                && (int) ($temporaryState['size'] ?? -2) === $expectedBytes
                && @chmod($temporaryPath, $mode)
                && !is_link($targetPath)
                && (!file_exists($targetPath) || (is_file($targetPath) && is_writable($targetPath)))
                && (function () use ($temporaryPath, $targetPath): bool {
                    $beforePublish = $GLOBALS['__poff_upload_before_publish'] ?? null;
                    if (is_callable($beforePublish)) {
                        $beforePublish($temporaryPath, $targetPath);
                    }
                    return @rename($temporaryPath, $targetPath);
                })();
        } finally {
            if (is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
            cmsUploadReleaseTemporaryLease($temporaryPath, $temporaryLease);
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
    if (!cmsUploadRecoverTemporaryFiles($targetDir)) {
        return cmsUploadErrorResult('Could not inspect private upload staging.');
    }

    $targetPath = $targetDir . DIRECTORY_SEPARATOR . $name;
    if (file_exists($targetPath) || is_link($targetPath)) {
        return cmsUploadErrorResult('Failed to create blank file.');
    }
    if ($name === '.htaccess' && trim($contents) === '') {
        $contents = cmsDefaultHtaccessContents();
    }
    $temporaryPath = @tempnam($targetDir, '.poff-upload-');
    if (!is_string($temporaryPath) || realpath(dirname($temporaryPath)) !== realpath($targetDir)) {
        if (is_string($temporaryPath)) {
            @unlink($temporaryPath);
        }
        return cmsUploadErrorResult('Failed to create blank file.');
    }
    $temporaryLease = cmsUploadOpenTemporaryLease($temporaryPath);
    if (!is_resource($temporaryLease)) {
        @unlink($temporaryPath);
        return cmsUploadErrorResult('Failed to protect blank-file staging.');
    }

    $published = false;
    try {
        $handle = @fopen($temporaryPath, 'wb');
        if (!is_resource($handle)) {
            return cmsUploadErrorResult('Failed to create blank file.');
        }
        $written = 0;
        $contentsLength = strlen($contents);
        $writeOk = true;
        try {
            while ($written < $contentsLength) {
                $chunkLength = @fwrite($handle, substr($contents, $written, 65536));
                if (!is_int($chunkLength) || $chunkLength < 1) {
                    $writeOk = false;
                    break;
                }
                $written += $chunkLength;
            }
            $flushed = @fflush($handle);
            $handleStat = @fstat($handle);
        } finally {
            fclose($handle);
        }
        $temporaryStat = @lstat($temporaryPath);
        $mode = 0666 & ~umask();
        if (!$writeOk || !$flushed || !is_array($handleStat)
            || (int) ($handleStat['size'] ?? -1) !== $contentsLength
            || !is_array($temporaryStat)
            || (($temporaryStat['mode'] ?? 0) & 0170000) !== 0100000
            || (int) ($temporaryStat['size'] ?? -1) !== $contentsLength
            || !@chmod($temporaryPath, $mode)
            || !cmsUploadUpdateTemporaryLease($temporaryLease, $temporaryPath)) {
            return cmsUploadErrorResult('Failed to create blank file.');
        }

        $beforePublish = $GLOBALS['__poff_blank_file_before_publish'] ?? null;
        if (is_callable($beforePublish) && $beforePublish($temporaryPath, $targetPath) === false) {
            return cmsUploadErrorResult('Failed to create blank file.');
        }
        if (file_exists($targetPath) || is_link($targetPath) || !@link($temporaryPath, $targetPath)) {
            return cmsUploadErrorResult('Failed to create blank file.');
        }
        $published = true;
    } finally {
        if (is_file($temporaryPath)) {
            @unlink($temporaryPath);
        }
        cmsUploadReleaseTemporaryLease($temporaryPath, $temporaryLease);
    }

    return $published
        ? cmsUploadStoredResult($name)
        : cmsUploadErrorResult('Failed to create blank file.');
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
    if ($name === '' || PoffRemoteFeedImport::isReservedWorkName($name)) {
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
