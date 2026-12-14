<?php
declare(strict_types=1);

/** Bounded image operations; caller retains admission, source/MIME and policy. */
final class PoffConverterImageOperation
{
    private const MAX_OUTPUT_BYTES = 104857600;
    private const MAX_PROCESS_OUTPUT_BYTES_PER_DRAIN = 65536;
    private const CLI_PROCESS_TIMEOUT_SECONDS = 30;
    private const MAX_IMAGE_SEQUENCE_LENGTH = 17;
    private const WORKSPACE_PREFIX = 'poff-image-';
    private const WORKSPACE_MAX_AGE_SECONDS = 86400;
    private const WORKSPACE_SCAN_LIMIT = 256;
    private const WORKSPACE_CLEANUP_LIMIT = 8;
    private const WORKSPACE_ENTRY_LIMIT = 2048;
    private const WORKSPACE_DEPTH_LIMIT = 8;
    private static array $workspaceLeases = [];
    private static bool $workspaceShutdownRegistered = false;

    public static function qualityPreset(string $quality): array
    {
        return match (strtolower(trim($quality))) {
            'preview' => ['quality' => 60, 'maxWidth' => 1600],
            'archival' => ['quality' => 95, 'maxWidth' => null],
            'small-web' => ['quality' => 72, 'maxWidth' => 1200],
            default => ['quality' => 82, 'maxWidth' => null],
        };
    }

    public static function findCliBinary(): ?string
    {
        foreach ([
            '/opt/homebrew/bin/magick',
            '/opt/homebrew/bin/convert',
            '/usr/local/bin/magick',
            '/usr/local/bin/convert',
            '/usr/bin/magick',
            '/usr/bin/convert',
        ] as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }
        foreach (['magick', 'convert'] as $binary) {
            $path = trim((string) @shell_exec('command -v ' . escapeshellarg($binary) . ' 2>/dev/null'));
            if ($path !== '') {
                return $path;
            }
        }
        return null;
    }

    public static function cliProcessAvailable(): bool
    {
        return function_exists('proc_open') && function_exists('proc_get_status')
            && function_exists('proc_terminate');
    }

    public static function convertWithImagick(string $path, string $format, array $preset): ?string
    {
        if (!class_exists('Imagick')) {
            return null;
        }
        $previousLimits = [];
        try {
            foreach ([
                'RESOURCETYPE_MEMORY' => 268435456,
                'RESOURCETYPE_MAP' => 536870912,
                'RESOURCETYPE_DISK' => 536870912,
                'RESOURCETYPE_TIME' => 25,
                'RESOURCETYPE_THREAD' => 2,
                'RESOURCETYPE_LISTLENGTH' => self::MAX_IMAGE_SEQUENCE_LENGTH,
            ] as $name => $limit) {
                $constant = 'Imagick::' . $name;
                if (!defined($constant)) {
                    return null;
                }
                $type = constant($constant);
                $previous = Imagick::getResourceLimit($type);
                $previousLimits[$type] = $previous;
                $requestedLimit = $previous > 0 ? min($previous, $limit) : $limit;
                if (!Imagick::setResourceLimit($type, $requestedLimit)) {
                    return null;
                }
                $effectiveLimit = Imagick::getResourceLimit($type);
                if ($effectiveLimit < 1 || $effectiveLimit > $requestedLimit) {
                    return null;
                }
            }
            $image = new Imagick($path . '[0]');
            if ($image->getNumberImages() > 1) {
                $image->setIteratorIndex(0);
            }
            $image->setImageBackgroundColor('white');
            $image = $image->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
            if (!empty($preset['maxWidth'])) {
                $width = (int) $image->getImageWidth();
                if ($width > (int) $preset['maxWidth']) {
                    $image->thumbnailImage((int) $preset['maxWidth'], 0);
                }
            }
            $image->setImageFormat($format === 'jpeg' ? 'jpeg' : $format);
            $image->setImageCompressionQuality((int) $preset['quality']);
            $image->stripImage();
            $blob = $image->getImagesBlob();
            $image->clear();
            return is_string($blob) && $blob !== '' ? $blob : null;
        } catch (Throwable) {
            return null;
        } finally {
            foreach ($previousLimits as $type => $limit) {
                try {
                    Imagick::setResourceLimit($type, $limit);
                } catch (Throwable) {
                    // A stricter limit is safe if the host does not permit restoring it.
                }
            }
        }
    }

    public static function convertWithCli(
        string $path,
        string $format,
        array $preset,
        bool $flattenAlpha = false,
        ?string $binary = null,
        int $timeoutSeconds = self::CLI_PROCESS_TIMEOUT_SECONDS
    ): ?string
    {
        $binary ??= self::findCliBinary();
        if ($binary === null || !self::cliProcessAvailable()) {
            return null;
        }
        $workspace = self::privateWorkspace();
        if ($workspace === null) {
            return null;
        }
        $output = $workspace . DIRECTORY_SEPARATOR . 'output.' . $format;

        $args = [$binary, '-limit', 'memory', '256MiB', '-limit', 'map', '512MiB', '-limit', 'disk', '512MiB', '-limit', 'time', '25', '-limit', 'thread', '2', $path . '[0]', '-auto-orient'];
        if (!empty($preset['maxWidth'])) {
            $args[] = '-resize';
            $args[] = (string) ((int) $preset['maxWidth']) . 'x>';
        }
        if ($flattenAlpha) {
            array_push($args, '-background', 'white', '-alpha', 'remove', '-alpha', 'off');
        }
        $args[] = '-strip';
        $args[] = '-quality';
        $args[] = (string) ((int) $preset['quality']);
        $args[] = $output;
        try {
            $code = self::runCliProcess($args, $timeoutSeconds, [
                'MAGICK_LIST_LENGTH_LIMIT' => (string) self::MAX_IMAGE_SEQUENCE_LENGTH,
                'MAGICK_TEMPORARY_PATH' => $workspace,
            ]);
            $body = $code === 0 ? (self::readOutputFile($output) ?? '') : '';
        } finally {
            self::releasePrivateWorkspace($workspace);
        }
        return $body !== '' ? $body : null;
    }

    /** Read completed CLI output through one identity-checked, byte-bounded handle. */
    public static function readOutputFile(
        string $path,
        int $maxBytes = self::MAX_OUTPUT_BYTES,
        ?int &$bytesRead = null
    ): ?string {
        $bytesRead = 0;
        $limit = max(0, $maxBytes);
        clearstatcache(true, $path);
        $pathStat = @lstat($path);
        if (!is_array($pathStat) || (($pathStat['mode'] ?? 0) & 0170000) !== 0100000
            || (int) ($pathStat['nlink'] ?? 0) !== 1
            || (int) ($pathStat['size'] ?? PHP_INT_MAX) > $limit) {
            return null;
        }
        $stream = @fopen($path, 'rb');
        if (!is_resource($stream)) {
            return null;
        }
        try {
            $openedStat = @fstat($stream);
            if (!is_array($openedStat) || (($openedStat['mode'] ?? 0) & 0170000) !== 0100000
                || (int) ($openedStat['dev'] ?? -1) !== (int) ($pathStat['dev'] ?? -2)
                || (int) ($openedStat['ino'] ?? -1) !== (int) ($pathStat['ino'] ?? -2)
                || (int) ($openedStat['nlink'] ?? 0) !== 1
                || (int) ($openedStat['size'] ?? PHP_INT_MAX) > $limit) {
                return null;
            }
            $contents = @stream_get_contents($stream, $limit + 1);
            if (!is_string($contents)) {
                return null;
            }
            $bytesRead = strlen($contents);
            if ($bytesRead === 0 || $bytesRead > $limit) {
                return null;
            }
            $finalStat = @fstat($stream);
            if (!is_array($finalStat) || (($finalStat['mode'] ?? 0) & 0170000) !== 0100000
                || (int) ($finalStat['dev'] ?? -1) !== (int) ($openedStat['dev'] ?? -2)
                || (int) ($finalStat['ino'] ?? -1) !== (int) ($openedStat['ino'] ?? -2)
                || (int) ($finalStat['nlink'] ?? 0) !== 1
                || (int) ($finalStat['size'] ?? PHP_INT_MAX) !== $bytesRead) {
                return null;
            }
            return $contents;
        } finally {
            fclose($stream);
        }
    }

    /** Run decoder without a shell and enforce a hard wall-clock deadline. */
    private static function runCliProcess(array $arguments, int $timeoutSeconds, array $environmentOverrides): ?int
    {
        if (!self::cliProcessAvailable() || $arguments === [] || $timeoutSeconds < 1) {
            return null;
        }
        $processEnvironment = getenv();
        if (!is_array($processEnvironment)) {
            return null;
        }
        foreach ($environmentOverrides as $name => $value) {
            if (!is_string($name) || !is_string($value) || $name === '') {
                return null;
            }
            $processEnvironment[$name] = $value;
        }

        $pipes = [];
        $process = @proc_open(
            $arguments,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            null,
            $processEnvironment,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            return null;
        }

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        foreach ([1, 2] as $pipeIndex) {
            if (isset($pipes[$pipeIndex]) && is_resource($pipes[$pipeIndex])) {
                stream_set_blocking($pipes[$pipeIndex], false);
            }
        }

        $deadline = microtime(true) + $timeoutSeconds;
        $exitCode = null;
        $timedOut = false;
        do {
            foreach ([1, 2] as $pipeIndex) {
                self::discardProcessOutput($pipes[$pipeIndex] ?? null);
            }
            $status = @proc_get_status($process);
            if (!is_array($status)) {
                break;
            }
            if (($status['running'] ?? false) !== true) {
                $exitCode = is_int($status['exitcode'] ?? null) ? $status['exitcode'] : null;
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                @proc_terminate($process, 9);
                break;
            }
            usleep(50000);
        } while (true);

        if ($timedOut) {
            $reapDeadline = microtime(true) + 2;
            do {
                foreach ([1, 2] as $pipeIndex) {
                    self::discardProcessOutput($pipes[$pipeIndex] ?? null);
                }
                $status = @proc_get_status($process);
                if (!is_array($status) || ($status['running'] ?? false) !== true) {
                    if (is_array($status) && is_int($status['exitcode'] ?? null)) {
                        $exitCode = $status['exitcode'];
                    }
                    break;
                }
                usleep(50000);
            } while (microtime(true) < $reapDeadline);
            @proc_terminate($process, 9);
        }

        foreach ([1, 2] as $pipeIndex) {
            if (isset($pipes[$pipeIndex]) && is_resource($pipes[$pipeIndex])) {
                self::discardProcessOutput($pipes[$pipeIndex]);
                fclose($pipes[$pipeIndex]);
            }
        }
        $closedCode = @proc_close($process);
        if ($exitCode === null && is_int($closedCode) && $closedCode >= 0) {
            $exitCode = $closedCode;
        }

        return $timedOut ? null : $exitCode;
    }

    private static function discardProcessOutput(mixed $pipe): void
    {
        if (!is_resource($pipe)) {
            return;
        }
        $remaining = self::MAX_PROCESS_OUTPUT_BYTES_PER_DRAIN;
        while ($remaining > 0 && !feof($pipe)) {
            $chunk = @fread($pipe, min(8192, $remaining));
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $remaining -= strlen($chunk);
        }
    }

    private static function workspaceRoot(): ?string
    {
        $temporaryRoot = realpath(sys_get_temp_dir());
        if (!is_string($temporaryRoot) || $temporaryRoot === '' || !is_dir($temporaryRoot)) {
            return null;
        }
        $root = rtrim($temporaryRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . '.poff-image-workspaces-' . self::effectiveUserId();
        $created = false;
        if (!is_dir($root)) {
            $created = @mkdir($root, 0700);
            if (!$created && !is_dir($root)) {
                return null;
            }
        }
        if (is_link($root) || !is_dir($root)) {
            return null;
        }
        if ($created) {
            @chmod($root, 0700);
        }
        clearstatcache(true, $root);
        $stat = @lstat($root);
        $resolvedRoot = realpath($root);
        if (!is_array($stat)
            || (($stat['mode'] ?? 0) & 0170000) !== 0040000
            || (($stat['mode'] ?? 0) & 0777) !== 0700
            || (int) ($stat['uid'] ?? -1) !== self::effectiveUserId()
            || !is_string($resolvedRoot)
            || dirname($resolvedRoot) !== rtrim($temporaryRoot, DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $resolvedRoot;
    }

    public static function privateWorkspace(): ?string
    {
        self::cleanupAbandonedWorkspaces();
        $workspaceRoot = self::workspaceRoot();
        if (!is_string($workspaceRoot)) {
            return null;
        }
        try {
            $path = rtrim($workspaceRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
                . self::WORKSPACE_PREFIX . bin2hex(random_bytes(16));
        } catch (Throwable) {
            return null;
        }
        if (!@mkdir($path, 0700) || is_link($path)) {
            return null;
        }
        @chmod($path, 0700);
        $mode = @fileperms($path);
        if (!is_int($mode) || ($mode & 0777) !== 0700) {
            @rmdir($path);
            return null;
        }
        $leasePath = $path . DIRECTORY_SEPARATOR . '.lease';
        $lease = @fopen($leasePath, 'x+b');
        if (!is_resource($lease) || !@chmod($leasePath, 0600) || !@flock($lease, LOCK_EX | LOCK_NB)) {
            if (is_resource($lease)) {
                fclose($lease);
            }
            @unlink($leasePath);
            @rmdir($path);
            return null;
        }
        self::$workspaceLeases[$path] = $lease;
        if (!self::$workspaceShutdownRegistered) {
            self::$workspaceShutdownRegistered = true;
            register_shutdown_function(static function (): void {
                foreach (array_keys(self::$workspaceLeases) as $ownedPath) {
                    self::releasePrivateWorkspace($ownedPath);
                }
            });
        }
        return $path;
    }

    private static function releasePrivateWorkspace(string $path): void
    {
        if (!isset(self::$workspaceLeases[$path]) || !is_resource(self::$workspaceLeases[$path])) {
            return;
        }
        $lease = self::$workspaceLeases[$path];
        $released = self::withWorkspaceCleanupLock(static function (string $workspaceRoot) use ($path, $lease): bool {
            if (!self::isPrivateWorkspacePath($path, $workspaceRoot)) {
                unset(self::$workspaceLeases[$path]);
                @flock($lease, LOCK_UN);
                fclose($lease);
                return true;
            }
            $entryBudget = self::WORKSPACE_ENTRY_LIMIT;
            $leasePath = $path . DIRECTORY_SEPARATOR . '.lease';
            if (!self::removeWorkspaceContents($path, 0, $entryBudget, $leasePath)) {
                @touch($path, time() - self::WORKSPACE_MAX_AGE_SECONDS - 1);
                return false;
            }
            unset(self::$workspaceLeases[$path]);
            @flock($lease, LOCK_UN);
            fclose($lease);
            @unlink($leasePath);
            @rmdir($path);
            return true;
        });
        if ($released !== true && isset(self::$workspaceLeases[$path])) {
            @touch($path, time() - self::WORKSPACE_MAX_AGE_SECONDS - 1);
            unset(self::$workspaceLeases[$path]);
            @flock($lease, LOCK_UN);
            fclose($lease);
        }
    }

    private static function cleanupAbandonedWorkspaces(): void
    {
        self::withWorkspaceCleanupLock(static function (string $workspaceRoot): void {
            $removed = self::sweepWorkspaceParent(
                $workspaceRoot,
                self::WORKSPACE_SCAN_LIMIT,
                self::WORKSPACE_CLEANUP_LIMIT
            );
            $temporaryRoot = realpath(sys_get_temp_dir());
            if (is_string($temporaryRoot) && $temporaryRoot !== $workspaceRoot
                && $removed < self::WORKSPACE_CLEANUP_LIMIT) {
                // Reclaim bounded residue created by older releases directly in the system temp root.
                self::sweepWorkspaceParent(
                    $temporaryRoot,
                    self::WORKSPACE_SCAN_LIMIT,
                    self::WORKSPACE_CLEANUP_LIMIT - $removed
                );
            }
        });
    }

    private static function sweepWorkspaceParent(string $parent, int $scanLimit, int $removeLimit): int
    {
        $iterator = @opendir($parent);
        if (!is_resource($iterator)) {
            return 0;
        }
        $scanned = 0;
        $removed = 0;
        $cutoff = time() - self::WORKSPACE_MAX_AGE_SECONDS;
        try {
            while (($name = readdir($iterator)) !== false) {
                if ($scanned >= $scanLimit || $removed >= $removeLimit) {
                    break;
                }
                $scanned++;
                if (!preg_match('/^' . preg_quote(self::WORKSPACE_PREFIX, '/') . '[a-f0-9]{32}$/D', $name)) {
                    continue;
                }
                $path = $parent . DIRECTORY_SEPARATOR . $name;
                $stat = @lstat($path);
                if (!is_array($stat)
                    || (($stat['mode'] ?? 0) & 0170000) !== 0040000
                    || (($stat['mode'] ?? 0) & 0777) !== 0700
                    || (int) ($stat['uid'] ?? -1) !== self::effectiveUserId()
                    || (int) ($stat['mtime'] ?? PHP_INT_MAX) >= $cutoff
                    || !self::isPrivateWorkspacePath($path, $parent)) {
                    continue;
                }

                $leasePath = $path . DIRECTORY_SEPARATOR . '.lease';
                $lease = null;
                $leaseStat = @lstat($leasePath);
                if (is_array($leaseStat)) {
                    if ((($leaseStat['mode'] ?? 0) & 0170000) !== 0100000
                        || (($leaseStat['mode'] ?? 0) & 0777) !== 0600
                        || (int) ($leaseStat['nlink'] ?? 0) !== 1
                        || (int) ($leaseStat['uid'] ?? -1) !== self::effectiveUserId()) {
                        continue;
                    }
                    $lease = @fopen($leasePath, 'c+b');
                    $openedStat = is_resource($lease) ? @fstat($lease) : false;
                    if (!is_resource($lease)
                        || !is_array($openedStat)
                        || (int) ($openedStat['dev'] ?? -1) !== (int) ($leaseStat['dev'] ?? -2)
                        || (int) ($openedStat['ino'] ?? -1) !== (int) ($leaseStat['ino'] ?? -2)
                        || !@flock($lease, LOCK_EX | LOCK_NB)) {
                        if (is_resource($lease)) {
                            fclose($lease);
                        }
                        continue;
                    }
                }

                $entryBudget = self::WORKSPACE_ENTRY_LIMIT;
                if (self::removeWorkspaceContents($path, 0, $entryBudget, $leasePath)) {
                    if (is_resource($lease)) {
                        @flock($lease, LOCK_UN);
                        fclose($lease);
                    }
                    @unlink($leasePath);
                    if (@rmdir($path)) {
                        $removed++;
                    }
                } else {
                    @touch($path, time() - self::WORKSPACE_MAX_AGE_SECONDS - 1);
                    if (is_resource($lease)) {
                        @flock($lease, LOCK_UN);
                        fclose($lease);
                    }
                }
            }
        } finally {
            closedir($iterator);
        }
        return $removed;
    }

    private static function withWorkspaceCleanupLock(callable $callback): mixed
    {
        $workspaceRoot = self::workspaceRoot();
        if (!is_string($workspaceRoot)) {
            return null;
        }
        $lockPath = $workspaceRoot . DIRECTORY_SEPARATOR . '.cleanup.lock';
        if (is_link($lockPath)) {
            return null;
        }
        $lock = @fopen($lockPath, 'c+b');
        if (!is_resource($lock)) {
            return null;
        }
        @chmod($lockPath, 0600);
        if (!@flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }
        try {
            return $callback($workspaceRoot);
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function isPrivateWorkspacePath(string $path, string $workspaceRoot): bool
    {
        if (is_link($path) || !preg_match('/^' . preg_quote(self::WORKSPACE_PREFIX, '/') . '[a-f0-9]{32}$/D', basename($path))) {
            return false;
        }
        $stat = @lstat($path);
        $resolvedPath = realpath($path);
        return is_array($stat)
            && (($stat['mode'] ?? 0) & 0170000) === 0040000
            && (($stat['mode'] ?? 0) & 0777) === 0700
            && (int) ($stat['uid'] ?? -1) === self::effectiveUserId()
            && is_string($resolvedPath)
            && dirname($resolvedPath) === rtrim($workspaceRoot, DIRECTORY_SEPARATOR);
    }

    private static function removeWorkspaceContents(
        string $directory,
        int $depth,
        int &$entryBudget,
        string $leasePath
    ): bool {
        if ($depth > self::WORKSPACE_DEPTH_LIMIT || $entryBudget <= 0) {
            return false;
        }
        $iterator = @opendir($directory);
        if (!is_resource($iterator)) {
            return false;
        }
        try {
            while (($name = readdir($iterator)) !== false) {
                if ($name === '.' || $name === '..' || $directory . DIRECTORY_SEPARATOR . $name === $leasePath) {
                    continue;
                }
                if (--$entryBudget < 0) {
                    return false;
                }
                $path = $directory . DIRECTORY_SEPARATOR . $name;
                $stat = @lstat($path);
                if (!is_array($stat)) {
                    continue;
                }
                $type = ($stat['mode'] ?? 0) & 0170000;
                if ($type === 0040000) {
                    if (!self::removeWorkspaceContents($path, $depth + 1, $entryBudget, $leasePath)
                        || !@rmdir($path)) {
                        return false;
                    }
                } elseif ($type === 0100000 || $type === 0120000) {
                    if (!@unlink($path)) {
                        return false;
                    }
                } else {
                    return false;
                }
            }
        } finally {
            closedir($iterator);
        }
        return true;
    }

    private static function effectiveUserId(): int
    {
        return function_exists('posix_geteuid') ? (int) posix_geteuid() : (int) getmyuid();
    }

}
