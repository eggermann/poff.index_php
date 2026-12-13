<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/Converter.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/mcp/helpers.php';

final class PoffMismatchedConfigStream
{
    public mixed $context = null;
    private int $position = 0;
    private string $contents = '{"id":"poff_external_config"}';

    public function url_stat(string $path, int $flags): array
    {
        return self::statFor($path, 101);
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $openedPath = $path;
        return true;
    }

    public function stream_stat(): array
    {
        return self::statFor('', 202);
    }

    public function stream_read(int $count): string
    {
        $contents = substr($this->contents, $this->position, $count);
        $this->position += strlen($contents);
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

    private static function statFor(string $path, int $inode): array
    {
        $isDirectory = str_ends_with($path, '/.works');
        $mode = $isDirectory ? 0040000 | 0700 : 0100000 | 0600;
        $values = [1, $inode, $mode, 1, 501, 20, 0, 27, 0, 0, 0, 4096, 1];
        $keys = ['dev', 'ino', 'mode', 'nlink', 'uid', 'gid', 'rdev', 'size', 'atime', 'mtime', 'ctime', 'blksize', 'blocks'];
        $stat = $values;
        foreach ($keys as $index => $key) {
            $stat[$key] = $values[$index];
        }
        return $stat;
    }
}

final class PoffGrowingConfigStream
{
    public mixed $context = null;
    public static int $bytesServed = 0;
    private int $position = 0;
    private string $contents = 'growing stream bytes that exceed the observed size';

    public function url_stat(string $path, int $flags): array
    {
        return self::statFor($path, 303, 16);
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $openedPath = $path;
        return true;
    }

    public function stream_stat(): array
    {
        $size = $this->position === 0 ? 16 : strlen($this->contents);
        return self::statFor('', 303, $size);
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
        $isDirectory = str_ends_with($path, '/.works');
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

$baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-config-symlink-' . bin2hex(random_bytes(8));
$rootDir = $baseDir . DIRECTORY_SEPARATOR . 'node';
$outsideDir = $baseDir . DIRECTORY_SEPARATOR . 'outside';
mkdir($rootDir, 0700, true);
mkdir($outsideDir, 0700, true);
file_put_contents($rootDir . DIRECTORY_SEPARATOR . 'note.txt', 'metadata target');
$outsideConfig = $outsideDir . DIRECTORY_SEPARATOR . 'outside.json';
$outsideAuth = $outsideDir . DIRECTORY_SEPARATOR . 'outside-auth.php';
$outsideLayoutDir = $outsideDir . DIRECTORY_SEPARATOR . 'layout';
$outsideLayoutFile = $outsideDir . DIRECTORY_SEPARATOR . 'outside-script.js';
$authExecutionMarker = $outsideDir . DIRECTORY_SEPARATOR . 'auth-was-required.txt';
$outsideContents = json_encode([
    'title' => 'outside-secret-marker',
    'createdAt' => 'outside-created-at',
    'treeHash' => 'outside-tree-hash',
    'tree' => [],
]);
file_put_contents($outsideConfig, $outsideContents);
mkdir($outsideLayoutDir, 0700);
file_put_contents($outsideLayoutFile, 'outside-layout-marker');
file_put_contents($outsideAuth, "<?php file_put_contents(" . var_export($authExecutionMarker, true) . ", 'executed'); return ['passwordHash' => 'outside-hash'];\n");

try {
    $rootConfigLink = $rootDir . DIRECTORY_SEPARATOR . 'poff.config.json';
    symlink($outsideConfig, $rootConfigLink);
    try {
        PoffConfig::ensure($rootDir);
        $folderResult = [];
        $rootConfigEnsureFailureReported = false;
    } catch (RuntimeException) {
        $folderResult = [];
        $rootConfigEnsureFailureReported = true;
    }
    $directLinkedWriteAccepted = PoffConfig::writeMetadataJsonAtomically($rootConfigLink, [
        'title' => 'direct-write-secret-marker',
    ]);
    $rootLinkSafe = is_link($rootConfigLink)
        && $directLinkedWriteAccepted === false
        && file_get_contents($outsideConfig) === $outsideContents
        && ($folderResult['title'] ?? '') !== 'outside-secret-marker';
    unlink($rootConfigLink);

    $worksDir = $rootDir . DIRECTORY_SEPARATOR . '.works';
    mkdir($worksDir, 0700);
    $fileConfigLink = $worksDir . DIRECTORY_SEPARATOR . 'note.txt.config.json';
    symlink($outsideConfig, $fileConfigLink);
    try {
        PoffConfig::ensureFileConfig($rootDir, 'note.txt');
        $fileResult = [];
        $fileConfigEnsureFailureReported = false;
    } catch (RuntimeException) {
        $fileResult = [];
        $fileConfigEnsureFailureReported = true;
    }
    $fileLinkSafe = is_link($fileConfigLink)
        && file_get_contents($outsideConfig) === $outsideContents
        && ($fileResult['title'] ?? '') !== 'outside-secret-marker';
    unlink($fileConfigLink);
    rmdir($worksDir);

    $outsideWorks = $outsideDir . DIRECTORY_SEPARATOR . 'works';
    mkdir($outsideWorks, 0700);
    $worksLink = $rootDir . DIRECTORY_SEPARATOR . '.works';
    symlink($outsideWorks, $worksLink);
    try {
        PoffConfig::ensureFileConfig($rootDir, 'note.txt');
        $fileResultThroughLinkedWorks = [];
        $worksDirectoryEnsureFailureReported = false;
    } catch (RuntimeException) {
        $fileResultThroughLinkedWorks = [];
        $worksDirectoryEnsureFailureReported = true;
    }
    $worksDirectorySafe = is_link($worksLink)
        && !is_file($outsideWorks . DIRECTORY_SEPARATOR . 'note.txt.config.json')
        && ($fileResultThroughLinkedWorks['title'] ?? '') !== 'outside-secret-marker';
    unlink($worksLink);

    $mcpConfigLink = $rootDir . DIRECTORY_SEPARATOR . 'poff.config.toon';
    symlink($outsideConfig, $mcpConfigLink);
    $mcpResult = mcpEnsureConfig($mcpConfigLink, []);
    $mcpLinkSafe = is_link($mcpConfigLink)
        && file_get_contents($outsideConfig) === $outsideContents
        && ($mcpResult['config']['title'] ?? '') !== 'outside-secret-marker'
        && is_string($mcpResult['error'] ?? null);
    unlink($mcpConfigLink);

    $authConfigLink = $rootDir . DIRECTORY_SEPARATOR . '.poff-auth.php';
    symlink($outsideConfig, $authConfigLink);
    $authWriteAccepted = cmsWriteAuthConfig($authConfigLink, 'password-hash-marker');
    $authLinkSafe = is_link($authConfigLink)
        && $authWriteAccepted === false
        && file_get_contents($outsideConfig) === $outsideContents;
    unlink($authConfigLink);

    symlink($outsideAuth, $authConfigLink);
    $loadedLinkedAuthConfig = cmsLoadAuthConfig($rootDir);
    $authRequireSafe = is_link($authConfigLink)
        && empty($loadedLinkedAuthConfig['configured'])
        && !is_file($authExecutionMarker);
    unlink($authConfigLink);

    $converterConfigLink = $rootDir . DIRECTORY_SEPARATOR . 'converter-work.config.json';
    symlink($outsideConfig, $converterConfigLink);
    $converterWrite = new ReflectionMethod(Converter::class, 'writeJson');
    $converterWrite->setAccessible(true);
    $converterWriteAccepted = $converterWrite->invoke(null, $converterConfigLink, ['id' => 'changed']);
    $converterLinkSafe = is_link($converterConfigLink)
        && $converterWriteAccepted === false
        && file_get_contents($outsideConfig) === $outsideContents;
    unlink($converterConfigLink);

    $layoutDir = $rootDir . DIRECTORY_SEPARATOR . '.layout';
    mkdir($layoutDir, 0700);
    $layoutTemplate = $layoutDir . DIRECTORY_SEPARATOR . 'template.hbs';
    file_put_contents($layoutTemplate, 'before-layout-update');
    chmod($layoutTemplate, 0640);
    PoffConfig::writeManagedLayoutFiles($layoutDir, ['template.hbs' => 'after-layout-update']);
    $layoutModePreserved = (fileperms($layoutTemplate) & 0777) === 0640
        && file_get_contents($layoutTemplate) === 'after-layout-update';
    $previousUmask = umask(0027);
    PoffConfig::writeManagedLayoutFiles($layoutDir, ['public-new.css' => 'body{}']);
    umask($previousUmask);
    $newLayoutModeRespectsUmask = (fileperms($layoutDir . DIRECTORY_SEPARATOR . 'public-new.css') & 0777) === 0640;
    $layoutFileLink = $layoutDir . DIRECTORY_SEPARATOR . 'script.js';
    symlink($outsideLayoutFile, $layoutFileLink);
    PoffConfig::writeManagedLayoutFiles($layoutDir, ['script.js' => 'changed-layout-marker']);
    $layoutFileLinkSafe = is_link($layoutFileLink)
        && file_get_contents($outsideLayoutFile) === 'outside-layout-marker';
    file_put_contents($layoutDir . DIRECTORY_SEPARATOR . 'template.hbs', 'local-layout-marker');
    $layoutAssetLink = $layoutDir . DIRECTORY_SEPARATOR . 'outside.txt';
    symlink($outsideLayoutFile, $layoutAssetLink);
    $hydratedLayout = PoffConfig::hydrateConfigLayout([
        'work' => ['type' => 'folder', 'layout' => []],
    ], $rootDir);
    $hydratedLayoutJson = json_encode($hydratedLayout);
    $layoutReadSafe = is_string($hydratedLayoutJson)
        && !str_contains($hydratedLayoutJson, 'outside-layout-marker')
        && !str_contains($hydratedLayoutJson, 'outside.txt');
    unlink($layoutAssetLink);
    unlink($layoutFileLink);

    $worksDir = $rootDir . DIRECTORY_SEPARATOR . '.works';
    mkdir($worksDir, 0700);
    $layoutDirectoryLink = $worksDir . DIRECTORY_SEPARATOR . 'note.txt.layout';
    symlink($outsideLayoutDir, $layoutDirectoryLink);
    PoffConfig::writeManagedLayoutFiles($layoutDirectoryLink, ['template.hbs' => 'outside-layout-marker']);
    $layoutDirectoryLinkSafe = is_link($layoutDirectoryLink)
        && !is_file($outsideLayoutDir . DIRECTORY_SEPARATOR . 'template.hbs');
    unlink($layoutDirectoryLink);

    PoffConfig::ensure($rootDir);
    $normalConfigPath = $rootDir . DIRECTORY_SEPARATOR . 'poff.config.json';
    $normalConfig = json_decode((string) file_get_contents($normalConfigPath), true);
    $atomicWriteValid = is_array($normalConfig)
        && !glob($rootDir . DIRECTORY_SEPARATOR . '.poff-config-*');
    $inodeMismatchRejected = stream_wrapper_register('poffstat', PoffMismatchedConfigStream::class)
        && PoffConfig::readStoredConfigFile('poffstat://node/.works/race.config.json') === null;
    if (in_array('poffstat', stream_get_wrappers(), true)) {
        stream_wrapper_unregister('poffstat');
    }
    $growthBytesRead = 0;
    $growthRejected = false;
    if (stream_wrapper_register('poffgrow', PoffGrowingConfigStream::class)) {
        try {
            PoffConfig::readStoredConfigFile(
                'poffgrow://node/.works/growth.config.json',
                16,
                $growthBytesRead
            );
        } catch (LengthException) {
            $growthRejected = true;
        } finally {
            stream_wrapper_unregister('poffgrow');
        }
    }
    $growthReadBounded = $growthRejected
        && $growthBytesRead === 17
        && PoffGrowingConfigStream::$bytesServed === 17;

    echo json_encode([
        'rootConfigLinkSafe' => $rootLinkSafe,
        'rootConfigEnsureFailureReported' => $rootConfigEnsureFailureReported,
        'fileConfigLinkSafe' => $fileLinkSafe,
        'fileConfigEnsureFailureReported' => $fileConfigEnsureFailureReported,
        'worksDirectoryLinkSafe' => $worksDirectorySafe,
        'worksDirectoryEnsureFailureReported' => $worksDirectoryEnsureFailureReported,
        'mcpConfigLinkSafe' => $mcpLinkSafe,
        'authConfigLinkSafe' => $authLinkSafe,
        'authRequireSafe' => $authRequireSafe,
        'converterConfigLinkSafe' => $converterLinkSafe,
        'layoutModePreserved' => $layoutModePreserved,
        'newLayoutModeRespectsUmask' => $newLayoutModeRespectsUmask,
        'layoutFileLinkSafe' => $layoutFileLinkSafe,
        'layoutReadSafe' => $layoutReadSafe,
        'layoutDirectoryLinkSafe' => $layoutDirectoryLinkSafe,
        'inodeMismatchRejected' => $inodeMismatchRejected,
        'concurrentGrowthReadBounded' => $growthReadBounded,
        'growthReadRejected' => $growthRejected,
        'growthBytesRead' => $growthBytesRead,
        'growthBytesServed' => PoffGrowingConfigStream::$bytesServed,
        'atomicWriteValid' => $atomicWriteValid,
    ], JSON_UNESCAPED_SLASHES);
} finally {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($baseDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isLink() || !$entry->isDir()) {
            @unlink($entry->getPathname());
        } else {
            @rmdir($entry->getPathname());
        }
    }
    @rmdir($baseDir);
}
