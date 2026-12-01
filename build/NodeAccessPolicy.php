<?php

require_once __DIR__ . '/../src/includes/node-access-policy.php';

final class BuildNodeAccessPolicy
{
    private const BEGIN_MARKER = '# BEGIN PAGEOFF NODE ACCESS POLICY';
    private const END_MARKER = '# END PAGEOFF NODE ACCESS POLICY';

    public static function install(string $directory): void
    {
        $root = realpath($directory);
        if (!is_string($root) || $root === '' || !is_dir($root)) {
            throw new RuntimeException("Invalid Node output directory: $directory");
        }

        $policyPath = $root . DIRECTORY_SEPARATOR . '.htaccess';
        if (is_link($policyPath) || (file_exists($policyPath) && !is_file($policyPath))) {
            throw new RuntimeException("Refusing unsafe Node access policy target: $policyPath");
        }

        $existing = is_file($policyPath) ? file_get_contents($policyPath) : '';
        if (!is_string($existing)) {
            throw new RuntimeException("Failed to read Node access policy: $policyPath");
        }

        $policy = self::BEGIN_MARKER . "\n"
            . cmsNodeAccessPolicyApacheRules() . "\n"
            . self::END_MARKER . "\n";
        $beginPosition = strpos($existing, self::BEGIN_MARKER);
        if ($beginPosition !== false) {
            $endPosition = strpos($existing, self::END_MARKER, $beginPosition + strlen(self::BEGIN_MARKER));
            if (substr_count($existing, self::BEGIN_MARKER) !== 1
                || substr_count($existing, self::END_MARKER) !== 1
                || $endPosition === false) {
                throw new RuntimeException("Malformed managed Node access policy: $policyPath");
            }

            $customContents = substr($existing, 0, $beginPosition)
                . substr($existing, $endPosition + strlen(self::END_MARKER));
            $nextContents = $policy . ltrim($customContents, "\r\n");
        } else {
            $nextContents = $existing === ''
                ? $policy
                : $policy . "\n" . ltrim($existing, "\r\n");
        }
        if ($nextContents === $existing) {
            return;
        }

        $temporaryPath = tempnam($root, '.pageoff-access-policy-');
        if (!is_string($temporaryPath)) {
            throw new RuntimeException("Failed to allocate Node access policy temp file in: $root");
        }

        try {
            if (file_put_contents($temporaryPath, $nextContents) === false || !chmod($temporaryPath, 0644)) {
                throw new RuntimeException("Failed to write Node access policy: $policyPath");
            }
            if (is_link($policyPath) || !rename($temporaryPath, $policyPath)) {
                throw new RuntimeException("Failed to install Node access policy: $policyPath");
            }
        } finally {
            if (is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
    }
}
