<?php
declare(strict_types=1);

final class PoffEnvironmentFile
{
    private const MAX_FILE_BYTES = 1048576;
    private const MAX_ENTRIES = 256;

    public static function load(string $rootDir): array
    {
        $resolvedRoot = realpath($rootDir);
        if (!is_string($resolvedRoot) || $resolvedRoot === '' || !is_dir($resolvedRoot)) {
            return [];
        }

        $path = $resolvedRoot . DIRECTORY_SEPARATOR . '.env';
        $pathState = @lstat($path);
        if (!is_array($pathState) || (($pathState['mode'] ?? 0) & 0170000) !== 0100000) {
            return [];
        }

        $stream = @fopen($path, 'rb');
        if (!is_resource($stream)) {
            return [];
        }

        $env = [];
        $bytesRead = 0;
        try {
            $streamState = @fstat($stream);
            if (!is_array($streamState)
                || (($streamState['mode'] ?? 0) & 0170000) !== 0100000
                || (int) ($streamState['dev'] ?? -1) !== (int) ($pathState['dev'] ?? -2)
                || (int) ($streamState['ino'] ?? -1) !== (int) ($pathState['ino'] ?? -2)
                || (int) ($streamState['size'] ?? self::MAX_FILE_BYTES + 1) > self::MAX_FILE_BYTES) {
                return [];
            }

            while (($line = fgets($stream, self::MAX_FILE_BYTES + 1)) !== false) {
                $bytesRead += strlen($line);
                if ($bytesRead > self::MAX_FILE_BYTES) {
                    return [];
                }

                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                $parts = explode('=', $line, 2);
                if (count($parts) !== 2) {
                    continue;
                }

                $key = trim($parts[0]);
                if ($key === '') {
                    continue;
                }
                if (!array_key_exists($key, $env) && count($env) >= self::MAX_ENTRIES) {
                    return [];
                }

                $env[$key] = trim(trim($parts[1]), " \t\n\r\0\x0B\"'");
            }

            $finalState = @fstat($stream);
            if (!is_array($finalState)
                || (int) ($finalState['size'] ?? -1) !== $bytesRead
                || $bytesRead > self::MAX_FILE_BYTES) {
                return [];
            }
        } finally {
            fclose($stream);
        }

        return $env;
    }
}
