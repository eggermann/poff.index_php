<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';

$action = $argv[1] ?? '';
$dir = $argv[2] ?? '';
$fileName = $argv[3] ?? '';
$payload = isset($argv[4]) ? json_decode((string) $argv[4], true) : null;

switch ($action) {
    case 'presentation-boundary':
        if (is_string($payload['nodeRoot'] ?? null)) {
            define('POFF_BASE_DIR', $payload['nodeRoot']);
        }
        $config = PoffConfig::hydrateConfigLayout(
            ['work' => ['layout' => $payload['layout'] ?? null]],
            $dir,
            $fileName !== '' ? $fileName : null
        );
        echo json_encode([
            'layout' => $config['work']['layout'],
            'templateMap' => PoffConfig::resolveInheritedTemplateMap($dir),
        ], JSON_THROW_ON_ERROR);
        exit(0);
    case 'persist-folder-short':
        $layoutWrites = 0;
        $GLOBALS['__poff_managed_layout_writer'] = static function (string $path, string $contents) use (&$layoutWrites): int|false {
            $layoutWrites++;
            if ($layoutWrites === 2) {
                return file_put_contents($path, substr($contents, 0, max(1, intdiv(strlen($contents), 2))), LOCK_EX);
            }
            return file_put_contents($path, $contents, LOCK_EX);
        };
        try {
            PoffConfig::persistLayoutFiles($dir, null, $payload ?? [], 'works');
            echo json_encode(['saved' => true], JSON_UNESCAPED_SLASHES);
        } catch (Throwable $error) {
            echo json_encode(['saved' => false, 'error' => $error->getMessage()], JSON_UNESCAPED_SLASHES);
        }
        exit(0);
    case 'ensure-folder':
        echo json_encode(PoffConfig::ensure($dir), JSON_UNESCAPED_SLASHES);
        exit(0);
    case 'ensure-file':
        echo json_encode(PoffConfig::ensureFileConfig($dir, $fileName), JSON_UNESCAPED_SLASHES);
        exit(0);
    case 'persist-folder':
        echo json_encode(PoffConfig::persistLayoutFiles($dir, null, $payload ?? [], 'works'), JSON_UNESCAPED_SLASHES);
        exit(0);
    case 'persist-file':
        echo json_encode(PoffConfig::persistLayoutFiles($dir, $fileName, $payload ?? [], 'work'), JSON_UNESCAPED_SLASHES);
        exit(0);
    case 'persist-original':
        try {
            echo json_encode([
                'target' => PoffConfig::persistOriginalLayoutFiles($dir, is_array($payload) ? $payload : []),
            ], JSON_UNESCAPED_SLASHES);
        } catch (Throwable $error) {
            echo json_encode(['error' => $error->getMessage()], JSON_UNESCAPED_SLASHES);
        }
        exit(0);
    case 'resolve-target':
        echo json_encode(cmsResolveTarget($dir, $fileName), JSON_UNESCAPED_SLASHES);
        exit(0);
    case 'resolve-work-template':
        $work = is_array($payload['work'] ?? null) ? $payload['work'] : [];
        $kind = is_string($payload['kind'] ?? null) ? (string) $payload['kind'] : 'folder';
        $mime = is_string($payload['mime'] ?? null) && trim((string) $payload['mime']) !== '' ? (string) $payload['mime'] : null;
        $resolvedFileName = is_string($payload['fileName'] ?? null) && trim((string) $payload['fileName']) !== ''
            ? (string) $payload['fileName']
            : null;
        echo json_encode(PoffConfig::resolveWorkTemplateState($dir, $work, $kind, $mime, $resolvedFileName), JSON_UNESCAPED_SLASHES);
        exit(0);
    case 'directory-empty':
        echo json_encode(['empty' => PoffConfig::isDirectoryEmpty($dir)], JSON_UNESCAPED_SLASHES);
        exit(0);
    case 'read-safe-layout':
        $maxBytes = is_array($payload) && is_int($payload['maxBytes'] ?? null) ? $payload['maxBytes'] : null;
        echo json_encode([
            'contents' => PoffConfig::readSafeLayoutFileContents($dir, $fileName, $maxBytes),
        ], JSON_UNESCAPED_SLASHES);
        exit(0);
    case 'scan-assets':
        [$assets, $files] = PoffConfig::scanLayoutAssets($dir);
        echo json_encode(['assets' => $assets, 'files' => $files], JSON_UNESCAPED_SLASHES);
        exit(0);
}

fwrite(STDERR, "Unknown action: {$action}\n");
exit(1);
