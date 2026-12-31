<?php
declare(strict_types=1);

require_once __DIR__ . '/third-party/parsedown/Parsedown.php';

// Parsedown 1.8.0 (erusev/parsedown, 96baaad00f71ba04d76e45b4620f54d3beabd6f7).
// One renderer for public Works and unsaved editor drafts. No file or network access.
final class PoffMarkdown extends Parsedown
{
    public const MAX_BYTES = 262144;
    private const MAX_HTML_BYTES = 2097152;
    private int $htmlBytes = 0;
    private int $depth = 0;
    private int $remaining = 12000;

    private function __construct(private string $path)
    {
        $this->setSafeMode(true);
        $this->setMarkupEscaped(true);
        $this->setUrlsLinked(false);
    }

    public static function matches(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['md', 'markdown'], true);
    }

    public static function render(string $text, string $path): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (strlen($text) > self::MAX_BYTES || substr_count($text, "\n") > 6000
            || substr_count($text, '|') > 6000 || preg_match('/[^\r\n]{16385}/', $text)) {
            throw new LengthException('Markdown preview limit exceeded.');
        }
        // Keep the standalone download usable on PHP hosts without mbstring.
        $html = (new self($path))->text(str_replace("\t", '    ', $text));
        // Parsedown adds separators between top-level blocks outside element().
        if (strlen($html) > self::MAX_HTML_BYTES) {
            throw new LengthException('Markdown preview limit exceeded.');
        }
        return $html;
    }

    protected function element(array $Element)
    {
        if (++$this->depth > 32 || --$this->remaining < 0) {
            throw new LengthException('Markdown preview too complex.');
        }
        try {
            // Reference links can expand many times. Bound siblings as they render,
            // then replace child charges with the enclosing markup counted once.
            $before = $this->htmlBytes;
            $html = parent::element($Element);
            $this->htmlBytes = $before + strlen($html);
            if ($this->htmlBytes > self::MAX_HTML_BYTES) {
                throw new LengthException('Markdown preview limit exceeded.');
            }
            return $html;
        } finally {
            --$this->depth;
        }
    }

    protected function sanitiseElement(array $Element)
    {
        $element = parent::sanitiseElement($Element);
        $name = $element['name'] ?? '';
        if ($name !== 'a' && $name !== 'img') {
            return $element;
        }
        $image = $name === 'img';
        $attr = $image ? 'src' : 'href';
        $url = $this->resolveUrl((string) ($Element['attributes'][$attr] ?? ''), $image);
        if ($url === null) {
            if ($image) {
                return ['text' => (string) ($element['attributes']['alt'] ?? '')];
            }
            unset($element['attributes']['href']);
        } else {
            $element['attributes'][$attr] = $url;
        }
        return $element;
    }

    private function resolveUrl(string $url, bool $image): ?string
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || str_starts_with($url, '/')) {
            return null;
        }
        if (!$image && preg_match('~^(?:https?://|mailto:|#)~i', $url)) {
            return $url;
        }

        // Resolve links from the document folder, never from the server root.
        [$relative, $fragment] = array_pad(explode('#', $url, 2), 2, '');
        $relative = rawurldecode($relative);
        if (strpbrk($relative, ":?\\\0") !== false || $relative === '' || $relative[0] === '/') {
            return null;
        }
        $parts = explode('/', $this->path);
        array_pop($parts);
        foreach (explode('/', $relative) as $part) {
            if ($part === '.' || $part === '') {
                continue;
            }
            if ($part === '..' && $parts) {
                array_pop($parts);
            } elseif ($part[0] === '.') {
                return null;
            } else {
                $parts[] = $part;
            }
        }
        $path = implode('/', $parts);
        if ($image && !preg_match('/\.(?:jpe?g|png|webp|gif|avif)$/i', $path)) {
            return null;
        }
        $href = self::matches($path) ? '?view=1&file=' . rawurlencode($path)
            : './' . implode('/', array_map('rawurlencode', $parts));
        return $href . ($fragment !== '' ? '#' . rawurlencode($fragment) : '');
    }
}
