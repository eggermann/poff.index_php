<?php
declare(strict_types=1);

// Declaration-only composition probe: no Node entrypoint or application build.
$root = dirname(__DIR__);
$facadePath = $root . '/src/includes/Converter.php';
$builder = file_get_contents($root . '/build/build.php');
$start = strpos($builder, '$stripPhp = static function');
$end = strpos($builder, '    };', $start);
if ($start === false || $end === false) throw new RuntimeException('Missing Builder source transform.');
eval(substr($builder, $start, $end + strlen('    };') - $start));
if (($argv[1] ?? '') === 'literal-tags') {
    $fixture = "<?php\nrequire_once __DIR__ . '/not-executed.php';\nfunction converterLiteralFixture(): array { return ['<?php', '?>']; }\n";
    $transformed = $stripPhp($fixture);
    eval($transformed);
    echo json_encode(['values' => converterLiteralFixture(), 'requireRemains' => str_contains($transformed, 'require_once')], JSON_THROW_ON_ERROR);
    exit(0);
}

if (in_array($argv[1] ?? 'source', ['embedded', 'starter'], true)) {
    $facade = file_get_contents($facadePath);
    preg_match_all("~require_once __DIR__ \\. '/(Converter/[^']+\\.php)';~", $facade, $matches);
    $files = array_map(static fn(string $file): string => $root . '/src/includes/' . $file, $matches[1]);
    $files[] = $facadePath;
    $code = '';
    foreach ($files as $file) {
        $source = file_get_contents($file);
        $source = $stripPhp($source);
        $code .= trim($source) . "\n\n";
    }
    eval($code);
} else {
    require_once $facadePath;
}
$reflection = new ReflectionClass(Converter::class);
if (($argv[1] ?? '') === 'starter') {
    $read = $reflection->getMethod('defaultGrainFiles');
    $missing = $read->invoke(null, 'convert-text-editor');
    define('POFF_CONVERTER_STARTERS', ConverterStarterAssets::bundle($root . '/src/includes/worktypes/templates/converter'));
    $packages = [];
    foreach (ConverterStarterAssets::NAMES as $name) {
        $packages[$name] = $read->invoke(null, $name);
    }
    echo json_encode([
        'missing' => $missing,
        'packages' => $packages,
        'customUsesDefault' => $read->invoke(null, 'convert-custom') === $packages['default'],
    ], JSON_THROW_ON_ERROR);
    exit(0);
}
$methods = [];
foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
    $parameters = [];
    foreach ($method->getParameters() as $parameter) {
        $parameters[] = [
            'name' => $parameter->getName(), 'type' => (string) $parameter->getType(),
            'reference' => $parameter->isPassedByReference(),
            'optional' => $parameter->isOptional(),
            'default' => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
        ];
    }
    $methods[$method->getName()] = ['static' => $method->isStatic(), 'return' => (string) $method->getReturnType(), 'parameters' => $parameters];
}
ksort($methods);
echo json_encode([
    'methods' => $methods,
    'constants' => $reflection->getConstants(ReflectionClassConstant::IS_PUBLIC),
    'legacySelection' => Converter::normalizeSelectedConverter(['id' => 'imagemagick-image-jpeg']),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
