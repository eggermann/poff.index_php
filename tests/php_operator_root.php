<?php
declare(strict_types=1);

// Disposable FastCGI only. The operator sets the data root before dispatch.
$operatorRoot = getenv('POFF_TEST_OPERATOR_ROOT');
if (PHP_SAPI !== 'cgi-fcgi' || !$operatorRoot || realpath($operatorRoot) !== $operatorRoot) {
    throw new RuntimeException('Missing disposable operator root.');
}
define('POFF_BASE_DIR', $operatorRoot);
if (!chdir(dirname($operatorRoot) . '/public')) {
    throw new RuntimeException('Missing disposable working directory.');
}
if (isset($_GET['testRoot'])) {
    register_shutdown_function(static function () use ($operatorRoot): void {
        $categories = new ReflectionMethod(Worktype::class, 'collectSharedCategories');
        file_put_contents(dirname($operatorRoot) . '/operator-report.json', json_encode([
            'separate' => realpath($_SERVER['SCRIPT_FILENAME']) === dirname($operatorRoot) . '/public/index.php',
            'root' => cmsProjectRootDir() === $operatorRoot,
            'layout' => PoffConfig::resolveOriginalLayoutDirectory('album/.layout', cmsProjectRootDir())
                === $operatorRoot . '/album/.layout',
            'categories' => $categories->invoke(null),
            'inherited' => PoffConfig::hydrateConfigLayout([], $operatorRoot . '/album/room')['work']['layout']['inheritedDirectory'] ?? null,
        ], JSON_THROW_ON_ERROR));
    });
}
