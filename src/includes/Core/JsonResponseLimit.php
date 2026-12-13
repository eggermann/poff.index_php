<?php
declare(strict_types=1);

/**
 * Preflights PageOff's pretty JSON response format without encoding whole arrays.
 * Unsupported values return null so the caller can preserve json_encode behavior.
 */
final class PoffJsonResponseLimit
{
    public static function fits(mixed $value, int $maxBytes): ?bool
    {
        $bytes = 0;
        return self::countValue($value, $bytes, max(0, $maxBytes), 0);
    }

    private static function countValue(mixed $value, int &$bytes, int $maxBytes, int $depth): ?bool
    {
        if ($value === null) {
            return self::addBytes($bytes, 4, $maxBytes);
        }
        if (is_bool($value)) {
            return self::addBytes($bytes, $value ? 4 : 5, $maxBytes);
        }
        if (is_int($value) || is_float($value)) {
            $encoded = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            return is_string($encoded)
                ? self::addBytes($bytes, strlen($encoded), $maxBytes)
                : null;
        }
        if (is_string($value)) {
            return self::countString($value, $bytes, $maxBytes);
        }
        if (is_object($value) || !is_array($value) || $depth >= 512) {
            return null;
        }

        $isList = true;
        $expectedKey = 0;
        foreach ($value as $key => $_) {
            if ($key !== $expectedKey) {
                $isList = false;
                break;
            }
            $expectedKey++;
        }

        if (!self::addBytes($bytes, 1, $maxBytes)) {
            return false;
        }
        if ($value === []) {
            return self::addBytes($bytes, 1, $maxBytes);
        }

        $index = 0;
        foreach ($value as $key => $child) {
            $lineBytes = 1 + (($depth + 1) * 4) + ($index > 0 ? 1 : 0);
            if (!self::addBytes($bytes, $lineBytes, $maxBytes)) {
                return false;
            }
            if (!$isList) {
                $keyResult = self::countString((string) $key, $bytes, $maxBytes);
                if ($keyResult !== true) {
                    return $keyResult;
                }
                if (!self::addBytes($bytes, 2, $maxBytes)) {
                    return false;
                }
            }

            $childResult = self::countValue($child, $bytes, $maxBytes, $depth + 1);
            if ($childResult !== true) {
                return $childResult;
            }
            $index++;
        }

        $closingLineBytes = 1 + ($depth * 4) + 1;
        return self::addBytes($bytes, $closingLineBytes, $maxBytes);
    }

    private static function addBytes(int &$bytes, int $amount, int $maxBytes): bool
    {
        if ($amount < 0 || $amount > $maxBytes - $bytes) {
            return false;
        }
        $bytes += $amount;
        return true;
    }

    private static function countString(string $value, int &$bytes, int $maxBytes): ?bool
    {
        $length = strlen($value);
        if (preg_match('/^[\x00-\x7F]*$/D', $value) === 1
            && strcspn($value, "\"\\\x00..\x1F") === $length) {
            return self::addBytes($bytes, $length + 2, $maxBytes);
        }
        if (!self::addBytes($bytes, 2, $maxBytes)) {
            return false;
        }

        for ($index = 0; $index < $length;) {
            $first = ord($value[$index]);
            if ($first < 0x80) {
                $escapedBytes = match ($first) {
                    0x08, 0x09, 0x0A, 0x0C, 0x0D, 0x22, 0x5C => 2,
                    default => ($first < 0x20 ? 6 : 1),
                };
                if (!self::addBytes($bytes, $escapedBytes, $maxBytes)) {
                    return false;
                }
                $index++;
                continue;
            }

            $continuationCount = match (true) {
                $first >= 0xC2 && $first <= 0xDF => 1,
                $first >= 0xE0 && $first <= 0xEF => 2,
                $first >= 0xF0 && $first <= 0xF4 => 3,
                default => -1,
            };
            if ($continuationCount < 1 || $index + $continuationCount >= $length) {
                return null;
            }

            $second = ord($value[$index + 1]);
            if ($second < 0x80 || $second > 0xBF
                || ($first === 0xE0 && $second < 0xA0)
                || ($first === 0xED && $second > 0x9F)
                || ($first === 0xF0 && $second < 0x90)
                || ($first === 0xF4 && $second > 0x8F)) {
                return null;
            }
            for ($offset = 2; $offset <= $continuationCount; $offset++) {
                $next = ord($value[$index + $offset]);
                if ($next < 0x80 || $next > 0xBF) {
                    return null;
                }
            }

            if (!self::addBytes($bytes, $continuationCount === 3 ? 12 : 6, $maxBytes)) {
                return false;
            }
            $index += $continuationCount + 1;
        }

        return true;
    }
}
