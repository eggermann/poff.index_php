<?php
declare(strict_types=1);

final class Imagick
{
    public const RESOURCETYPE_MEMORY = 1;
    public const RESOURCETYPE_MAP = 2;
    public const RESOURCETYPE_DISK = 3;
    public const RESOURCETYPE_TIME = 4;
    public const RESOURCETYPE_THREAD = 5;
    public const RESOURCETYPE_LISTLENGTH = 11;
    public const LAYERMETHOD_FLATTEN = 6;

    public static array $limits = [1 => 536870912, 2 => 1073741824, 3 => 1073741824, 4 => 60, 5 => 8, 11 => 100];
    public static bool $ignoreSet = false;
    public static int $constructed = 0;
    public static bool $sequenceLimitApplied = false;

    public static function getResourceLimit(int $type): int
    {
        return self::$limits[$type] ?? 0;
    }

    public static function setResourceLimit(int $type, int $limit): bool
    {
        if (!self::$ignoreSet) {
            self::$limits[$type] = $limit;
        }
        return true;
    }

    public function __construct(string $path)
    {
        self::$constructed++;
        self::$sequenceLimitApplied = self::$limits[self::RESOURCETYPE_LISTLENGTH] === 17;
    }

    public function getNumberImages(): int { return 1; }
    public function setImageBackgroundColor(string $color): bool { return true; }
    public function mergeImageLayers(int $method): self { return $this; }
    public function setImageFormat(string $format): bool { return true; }
    public function setImageCompressionQuality(int $quality): bool { return true; }
    public function stripImage(): bool { return true; }
    public function getImagesBlob(): string { return 'bounded-image'; }
    public function clear(): bool { return true; }
}

require __DIR__ . '/../src/includes/worktypes/templates/converter/image-operation.php';

$originalLimits = Imagick::$limits;
$accepted = PoffConverterImageOperation::convertWithImagick('/tmp/input.jpg', 'webp', ['quality' => 80]);
$acceptedAndRestored = $accepted === 'bounded-image' && Imagick::$limits === $originalLimits;

Imagick::$ignoreSet = true;
Imagick::$constructed = 0;
$ignored = PoffConverterImageOperation::convertWithImagick('/tmp/input.jpg', 'webp', ['quality' => 80]);

echo json_encode([
    'acceptedAndRestored' => $acceptedAndRestored,
    'sequenceLimitApplied' => Imagick::$sequenceLimitApplied,
    'ignoredLimitRejected' => $ignored === null && Imagick::$constructed === 0,
], JSON_UNESCAPED_SLASHES);
