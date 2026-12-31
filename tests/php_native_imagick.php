<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/includes/worktypes/templates/converter/image-operation.php';

if (PHP_SAPI !== 'cli' || !extension_loaded('imagick')) {
    throw new RuntimeException('Run this probe with the native Imagick extension.');
}

$resources = [Imagick::RESOURCETYPE_MEMORY, Imagick::RESOURCETYPE_MAP, Imagick::RESOURCETYPE_DISK,
    Imagick::RESOURCETYPE_TIME, Imagick::RESOURCETYPE_THREAD, Imagick::RESOURCETYPE_LISTLENGTH];
$limits = static fn(): array => array_map(Imagick::getResourceLimit(...), $resources);
$registry = Imagick::getRegistry('temporary-path');
$original = $limits();
$path = __DIR__ . '/../archive/scan-001.tiff';
$preset = PoffConverterImageOperation::qualityPreset('preview');
$convert = static fn(string $file): ?string => PoffConverterImageOperation::convertWithImagick($file, 'png', $preset);
$valid = static function (?string $png): bool {
    $info = is_string($png) ? getimagesizefromstring($png) : false;
    return $info && $info[0] === 32 && $info[1] === 32 && $info[2] === IMAGETYPE_PNG;
};
$result = [
    'converted' => $valid($convert($path)),
    'restored' => $limits() === $original,
    'missingRejected' => $convert(getcwd() . '/missing.tiff') === null,
    'restoredOnFailure' => $limits() === $original,
];
// Restrict only this short-lived CLI worker. The application must preserve a lower operator ceiling.
if (!Imagick::setResourceLimit(Imagick::RESOURCETYPE_LISTLENGTH, 5)) {
    throw new RuntimeException('Cannot set the fixture sequence ceiling.');
}
$restricted = $limits();
$result['stricterCeiling'] = (float) end($restricted) === 5.0;
$result['convertedAgain'] = $valid($convert($path));
$result['restrictedRestored'] = $limits() === $restricted;
$result['temporaryRegistryUnchanged'] = Imagick::getRegistry('temporary-path') === $registry;
echo json_encode($result, JSON_THROW_ON_ERROR);
