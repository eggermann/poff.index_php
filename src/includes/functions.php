<?php
/**
 * Common functions used throughout the application
 */

/**
 * Extracts a URL from "link"‑type files so we can treat them like normal hyperlinks
 * in the browser sidebar. Supports macOS *.webloc*, Windows *.url*, and Linux *.desktop* files.
 *
 * @param string $filePath  Absolute path to the link file.
 * @return string|null      The extracted URL or null if none was found.
 */
function extractLinkFileUrl(string $filePath): ?string {
    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    if (!in_array($ext, ['webloc', 'url', 'desktop'], true)) {
        return null;
    }

    $maxBytes = 65536;
    $content = cmsReadFilePrefix($filePath, $maxBytes);
    if (!is_string($content) || strlen($content) > $maxBytes || $content === '') {
        return null;
    }

    switch ($ext) {
        case 'webloc':   // macOS .webloc (plist xml)
            if (preg_match('/<key>URL<\/key>\s*<string>([^<]+)<\/string>/i', $content, $m)) {
                return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8'));
            }
            break;

        case 'url':      // Windows Internet Shortcut (.url)
        case 'desktop':  // Linux .desktop
            if (preg_match('/^URL=(.+)$/mi', $content, $m)) {
                return trim($m[1]);
            }
            break;
    }
    return null;
}

/** Read a bounded prefix from one regular, non-symlink file. */
function cmsReadFilePrefix(string $filePath, int $maxBytes): ?string
{
    if ($maxBytes < 0 || is_link($filePath)) {
        return null;
    }

    $handle = @fopen($filePath, 'rb');
    if (!is_resource($handle)) {
        return null;
    }

    try {
        $stat = fstat($handle);
        if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== 0100000) {
            return null;
        }
        $contents = stream_get_contents($handle, $maxBytes + 1);
        return is_string($contents) ? $contents : null;
    } finally {
        fclose($handle);
    }
}
