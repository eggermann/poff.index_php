<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/worktypes/templates/converter/image-operation.php';

final class PoffImageOutputGrowthStream
{
    public mixed $context = null;
    public static int $bytesServed = 0;
    private int $position = 0;
    private string $contents = 'output that grew after its size was observed';

    public function url_stat(string $path, int $flags): array
    {
        return self::statFor($path, 901, 16);
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $openedPath = $path;
        return true;
    }

    public function stream_stat(): array
    {
        $size = $this->position === 0 ? 16 : strlen($this->contents);
        return self::statFor('', 901, $size);
    }

    public function stream_read(int $count): string
    {
        $boundedCount = min($count, max(0, 17 - $this->position));
        $contents = substr($this->contents, $this->position, $boundedCount);
        $this->position += strlen($contents);
        self::$bytesServed += strlen($contents);
        return $contents;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen($this->contents);
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    private static function statFor(string $path, int $inode, int $size): array
    {
        $isDirectory = str_ends_with($path, '/directory');
        $mode = $isDirectory ? 0040000 | 0700 : 0100000 | 0600;
        $values = [1, $inode, $mode, 1, 501, 20, 0, $size, 0, 0, 0, 4096, 1];
        $keys = ['dev', 'ino', 'mode', 'nlink', 'uid', 'gid', 'rdev', 'size', 'atime', 'mtime', 'ctime', 'blksize', 'blocks'];
        $stat = $values;
        foreach ($keys as $index => $key) {
            $stat[$key] = $values[$index];
        }
        return $stat;
    }
}

$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-image-output-' . bin2hex(random_bytes(8));
mkdir($temporaryDirectory, 0700);
try {
    $exactPath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'exact.bin';
    file_put_contents($exactPath, str_repeat('x', 16));
    $exactBytesRead = 0;
    $exactAccepted = PoffConverterImageOperation::readOutputFile($exactPath, 16, $exactBytesRead) === str_repeat('x', 16)
        && $exactBytesRead === 16;

    $linkTarget = $temporaryDirectory . DIRECTORY_SEPARATOR . 'target.bin';
    $linkPath = $temporaryDirectory . DIRECTORY_SEPARATOR . 'linked.bin';
    file_put_contents($linkTarget, 'linked output');
    symlink($linkTarget, $linkPath);
    $linkedRejected = PoffConverterImageOperation::readOutputFile($linkPath, 32) === null;

    $growthBytesRead = 0;
    $growthRejected = false;
    if (stream_wrapper_register('poffimage', PoffImageOutputGrowthStream::class)) {
        try {
            $growthRejected = PoffConverterImageOperation::readOutputFile(
                'poffimage://node/output.png',
                16,
                $growthBytesRead
            ) === null;
        } finally {
            stream_wrapper_unregister('poffimage');
        }
    }

    echo json_encode([
        'exactBoundaryAccepted' => $exactAccepted,
        'linkedOutputRejected' => $linkedRejected,
        'growthRejected' => $growthRejected,
        'growthBytesRead' => $growthBytesRead,
        'growthBytesServed' => PoffImageOutputGrowthStream::$bytesServed,
    ]);
} finally {
    foreach (glob($temporaryDirectory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
        @unlink($path);
    }
    @rmdir($temporaryDirectory);
}
