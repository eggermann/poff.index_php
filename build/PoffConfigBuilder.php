<?php

final class PoffConfigBuilder
{
    private const MAX_PROMPT_BYTES = 1048576;

    public static function readSharedWorkPrompt(string $path): array
    {
        $json = !is_link($path) && is_file($path)
            ? file_get_contents($path, false, null, 0, self::MAX_PROMPT_BYTES + 1)
            : false;
        if (!is_string($json) || strlen($json) > self::MAX_PROMPT_BYTES) {
            throw new RuntimeException('Cannot read the shared Work prompt within 1 MiB.');
        }

        $prompt = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        if (!is_string($prompt['lead'] ?? null) || trim($prompt['lead']) === '') {
            throw new RuntimeException('Missing shared Work prompt lead.');
        }
        foreach (['lines', 'fileLines', 'folderLines', 'layoutLines'] as $key) {
            $lines = $prompt[$key] ?? null;
            if (!is_array($lines) || !$lines || !array_is_list($lines)) {
                throw new RuntimeException('Missing shared Work prompt section ' . $key);
            }
            foreach ($lines as $line) {
                if (!is_string($line) || trim($line) === '') {
                    throw new RuntimeException('Invalid shared Work prompt line in ' . $key);
                }
            }
        }
        return $prompt;
    }

    public static function buildClass(string $classContent, array $traitContents): string
    {
        $classContent = self::stripPhpAndRequires($classContent);
        $classContent = preg_replace('/^\s*use\s+PoffConfig[A-Za-z]+Helpers;\s*$/m', '', $classContent);
        $classContent = rtrim((string) $classContent);

        $traitBodies = [];
        foreach ($traitContents as $traitContent) {
            $traitBodies[] = self::extractTraitBody((string) $traitContent);
        }
        $traitBody = trim(implode("\n\n", array_filter($traitBodies, static fn(string $body): bool => $body !== '')));

        if ($traitBody === '') {
            return $classContent;
        }

        $lastBrace = strrpos($classContent, '}');
        if ($lastBrace === false) {
            throw new RuntimeException('Unable to locate the closing brace for PoffConfig.');
        }

        return rtrim(substr($classContent, 0, $lastBrace))
            . "\n\n"
            . $traitBody
            . "\n"
            . substr($classContent, $lastBrace);
    }

    public static function stripPhpAndRequires(string $content): string
    {
        $content = str_replace(['<?php', '?>'], '', $content);
        return (string) preg_replace('/^\s*require_once[^\n]*\n/m', '', $content);
    }

    private static function extractTraitBody(string $traitContent): string
    {
        $traitContent = self::stripPhpAndRequires($traitContent);
        if (!preg_match('/trait\s+\w+\s*\{(.*)\}\s*$/s', $traitContent, $matches)) {
            throw new RuntimeException('Unable to extract helper trait body for PoffConfig build.');
        }

        return trim((string) $matches[1]);
    }
}
