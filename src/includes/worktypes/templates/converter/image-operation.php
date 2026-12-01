<?php
declare(strict_types=1);

/** Bounded image operations; caller retains admission, source/MIME and policy. */
final class PoffConverterImageOperation
{
    private const MAX_OUTPUT_BYTES = 104857600;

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

    public static function convertWithImagick(string $path, string $format, array $preset): ?string
    {
        if (!class_exists('Imagick')) {
            return null;
        }
        $previousLimits = [];
        try {
            foreach (['RESOURCETYPE_MEMORY' => 268435456, 'RESOURCETYPE_MAP' => 536870912, 'RESOURCETYPE_DISK' => 536870912, 'RESOURCETYPE_TIME' => 25, 'RESOURCETYPE_THREAD' => 2] as $name => $limit) {
                $constant = 'Imagick::' . $name;
                if (!defined($constant)) {
                    return null;
                }
                $type = constant($constant);
                $previous = Imagick::getResourceLimit($type);
                $previousLimits[$type] = $previous;
                if (!Imagick::setResourceLimit($type, $previous > 0 ? min($previous, $limit) : $limit)) {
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

    public static function convertWithCli(string $path, string $format, array $preset, bool $flattenAlpha = false, ?string $binary = null): ?string
    {
        $binary ??= self::findCliBinary();
        if ($binary === null || !function_exists('exec')) {
            return null;
        }
        $workspace = self::privateWorkspace();
        if ($workspace === null) {
            return null;
        }
        $output = $workspace . DIRECTORY_SEPARATOR . 'output.' . $format;

        $args = [escapeshellarg($binary), '-limit', 'memory', '256MiB', '-limit', 'map', '512MiB', '-limit', 'disk', '512MiB', '-limit', 'time', '25', '-limit', 'thread', '2', escapeshellarg($path . '[0]'), '-auto-orient'];
        if (!empty($preset['maxWidth'])) {
            $args[] = '-resize';
            $args[] = escapeshellarg((string) ((int) $preset['maxWidth']) . 'x>');
        }
        if ($flattenAlpha) {
            array_push($args, '-background', 'white', '-alpha', 'remove', '-alpha', 'off');
        }
        $args[] = '-strip';
        $args[] = '-quality';
        $args[] = escapeshellarg((string) ((int) $preset['quality']));
        $args[] = escapeshellarg($output);
        $cmd = implode(' ', $args) . ' 2>/dev/null';
        try {
            @exec($cmd, $unused, $code);
            $size = $code === 0 && is_file($output) ? @filesize($output) : false;
            $body = is_int($size) && $size > 0 && $size <= self::MAX_OUTPUT_BYTES
                ? (string) file_get_contents($output) : '';
        } finally {
            @unlink($output);
            @rmdir($workspace);
        }
        return $body !== '' ? $body : null;
    }

    public static function privateWorkspace(): ?string
    {
        try {
            $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'poff-image-' . bin2hex(random_bytes(16));
        } catch (Throwable) {
            return null;
        }
        if (!@mkdir($path, 0700) || is_link($path)) {
            return null;
        }
        $mode = @fileperms($path);
        if (!is_int($mode) || ($mode & 0077) !== 0) {
            @rmdir($path);
            return null;
        }
        return $path;
    }
}
