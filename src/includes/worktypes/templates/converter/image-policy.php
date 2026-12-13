<?php
declare(strict_types=1);

/** Header preflight only; decoder and OS isolation remain separate controls. */
final class PoffConverterImagePolicy
{
    public const MAX_PIXELS = 40000000;
    public const MAX_EDGE = 32768;

    public static function dimensionsWithinBudget(?array $info): bool
    {
        if ($info === null) {
            return false;
        }
        $width = (int) ($info[0] ?? 0);
        $height = (int) ($info[1] ?? 0);
        return $width > 0 && $height > 0
            && $width <= self::MAX_EDGE && $height <= self::MAX_EDGE
            && $width <= intdiv(self::MAX_PIXELS, $height);
    }
}
