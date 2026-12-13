<?php
declare(strict_types=1);

/** Count JSON values before json_decode can expand them into PHP arrays. */
final class PoffJsonRequestLimit
{
    public const MAX_NODES = 100000;
    public const MAX_DEPTH = 128;

    public static function exceedsStructureLimit(
        string $json,
        int $maxNodes = self::MAX_NODES,
        int $maxDepth = self::MAX_DEPTH
    ): bool {
        $nodes = 0;
        $depth = 0;
        $inString = false;
        $escaped = false;
        $inPrimitive = false;
        $length = strlen($json);

        for ($index = 0; $index < $length; $index++) {
            $character = $json[$index];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === '"') {
                    $inString = false;
                }
                continue;
            }

            if ($character === '"') {
                $nodes++;
                $inString = true;
                $inPrimitive = false;
            } elseif ($character === '[' || $character === '{') {
                $nodes++;
                $depth++;
                $inPrimitive = false;
                if ($depth > $maxDepth) {
                    return true;
                }
            } elseif ($character === ']' || $character === '}') {
                $depth = max(0, $depth - 1);
                $inPrimitive = false;
            } elseif (str_contains(" \t\r\n,:", $character)) {
                $inPrimitive = false;
            } elseif (!$inPrimitive) {
                $nodes++;
                $inPrimitive = true;
            }

            if ($nodes > $maxNodes) {
                return true;
            }
        }

        return false;
    }
}
