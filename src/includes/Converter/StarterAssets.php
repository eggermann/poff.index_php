<?php
declare(strict_types=1);

/** UI files only. Installing a Work must never copy executable implementations or credentials. */
final class ConverterStarterAssets
{
    public const NAMES = ['default', 'convert-pageoff-remote-image', 'convert-pageoff-remote-text', 'convert-text-editor'];
    public const FILES = ['template.hbs', 'work.hbs', 'external.hbs', 'style.css', 'script.js'];
    public const MAX_BYTES = 2097152;

    public static function bundle(string $directory): array
    {
        $bundle = [];
        foreach (self::NAMES as $name) {
            foreach (self::FILES as $file) {
                $path = $directory . '/' . $name . '/' . $file;
                if (is_link($directory . '/' . $name) || is_link($path) || !is_file($path)) {
                    throw new RuntimeException("Missing or unsafe Converter starter asset: $name/$file");
                }
                $contents = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
                if (!is_string($contents) || strlen($contents) > self::MAX_BYTES) {
                    throw new RuntimeException("Unreadable or oversized Converter starter asset: $name/$file");
                }
                $bundle[$name][$file] = $contents;
            }
        }
        return $bundle;
    }
}
