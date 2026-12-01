<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/render.php';

$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-tree-limit-' . bin2hex(random_bytes(6));
mkdir($directory, 0700);
file_put_contents($directory . DIRECTORY_SEPARATOR . 'first.txt', 'first');
file_put_contents($directory . DIRECTORY_SEPARATOR . 'second.txt', 'second');

$results = [
    'rejected' => false,
    'readRejected' => false,
    'ensureRejected' => false,
    'oversizedReadRejected' => false,
    'oversizedEnsureRejected' => false,
    'oversizedUpdateRejected' => false,
    'oversizedWriteRejected' => false,
    'oversizedFileReadRejected' => false,
    'oversizedFileEnsureRejected' => false,
    'boundedRawReadRejected' => false,
    'boundedViewerReadRejected' => false,
    'defaultViewerTraversalRejected' => false,
    'defaultsBounded' => false,
];

try {
    PoffConfig::buildFirstLevelTree($directory, 1);
} catch (LengthException) {
    $results['rejected'] = true;
}

try {
    PoffConfig::read($directory, 1);
} catch (LengthException) {
    $results['readRejected'] = true;
}

try {
    PoffConfig::ensure($directory, 1);
} catch (LengthException) {
    $results['ensureRejected'] = true;
}

$folderConfigPath = PoffConfig::configPath($directory);
file_put_contents($folderConfigPath, str_repeat(' ', PoffConfig::MAX_FOLDER_CONFIG_BYTES + 1));
try {
    PoffConfig::read($directory);
} catch (LengthException) {
    $results['oversizedReadRejected'] = true;
}
try {
    PoffConfig::ensure($directory);
} catch (LengthException) {
    $results['oversizedEnsureRejected'] = true;
}
$updateCallbackCalled = false;
try {
    PoffConfig::updateFolderConfig($directory, static function (array $config) use (&$updateCallbackCalled): array {
        $updateCallbackCalled = true;
        return ['config' => $config, 'error' => null];
    });
} catch (LengthException) {
    $results['oversizedUpdateRejected'] = !$updateCallbackCalled;
}
$results['oversizedWriteRejected'] = !PoffConfig::writeMetadataJsonAtomically(
    $folderConfigPath,
    ['payload' => str_repeat('x', PoffConfig::MAX_FOLDER_CONFIG_BYTES + 1)]
);

$fileConfigDirectory = $directory . DIRECTORY_SEPARATOR . '.works';
mkdir($fileConfigDirectory, 0700);
file_put_contents($directory . DIRECTORY_SEPARATOR . 'note.txt', 'note');
$fileConfigPath = PoffConfig::fileConfigPath($directory, 'note.txt');
file_put_contents($fileConfigPath, str_repeat(' ', PoffConfig::MAX_FOLDER_CONFIG_BYTES + 1));
try {
    PoffConfig::readFileConfig($directory, 'note.txt');
} catch (LengthException) {
    $results['oversizedFileReadRejected'] = true;
}
try {
    PoffConfig::ensureFileConfig($directory, 'note.txt');
} catch (LengthException) {
    $results['oversizedFileEnsureRejected'] = true;
}
$bytesRead = 0;
try {
    PoffConfig::readStoredConfigFile($fileConfigPath, PoffConfig::MAX_FOLDER_CONFIG_BYTES, $bytesRead);
} catch (LengthException) {
    $results['boundedRawReadRejected'] = true;
}
$viewerConfigCache = [];
$viewerConfigBudget = [];
try {
    cmsReadFolderViewerConfigFile(
        $fileConfigPath,
        $viewerConfigCache,
        8,
        32,
        $viewerConfigBudget
    );
} catch (LengthException) {
    $results['boundedViewerReadRejected'] = true;
}

$boundedDefaults = [
    ['read', 1, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES],
    ['ensure', 1, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES],
    ['updateFolderConfig', 2, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES],
    ['buildFirstLevelTree', 1, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES],
    ['defaultConfig', 1, PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES],
    ['storedWorkId', 2, PoffConfig::MAX_FOLDER_CONFIG_BYTES],
    ['ensureStoredWorkId', 1, PoffConfig::MAX_FOLDER_CONFIG_BYTES],
    ['readFileConfig', 2, PoffConfig::MAX_FOLDER_CONFIG_BYTES],
    ['ensureFileConfig', 2, PoffConfig::MAX_FOLDER_CONFIG_BYTES],
];
$results['defaultsBounded'] = true;
foreach ($boundedDefaults as [$method, $parameterIndex, $expected]) {
    $parameter = (new ReflectionMethod(PoffConfig::class, $method))->getParameters()[$parameterIndex] ?? null;
    if ($parameter === null || $parameter->getDefaultValue() !== $expected) {
        $results['defaultsBounded'] = false;
        break;
    }
}

$wideViewerDirectory = $directory . DIRECTORY_SEPARATOR . 'wide-view';
mkdir($wideViewerDirectory, 0700);
for ($index = 0; $index <= PoffConfig::MAX_FOLDER_DIRECTORY_ENTRIES; $index++) {
    file_put_contents($wideViewerDirectory . DIRECTORY_SEPARATOR . 'item-' . $index, 'x');
}
try {
    buildFolderViewerData('wide-view', $wideViewerDirectory, [], [
        'name' => 'wide-view',
        'title' => 'wide-view',
        'slug' => 'wide-view',
    ]);
} catch (LengthException) {
    $results['defaultViewerTraversalRejected'] = true;
}

try {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
} finally {
    rmdir($directory);
}

echo json_encode($results);
