<?php
declare(strict_types=1);

/** Shared host-address classification for outbound URL checks. */
final class PoffPublicHostPolicy
{
    /**
     * Classify localhost and private/reserved resolved addresses.
     * Callers must still use the pinned HTTP transport before connecting.
     */
    public static function isPrivate(string $host): bool
    {
        if ($host === '') {
            return true;
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return true;
        }

        $ips = gethostbynamel($host);
        if (!is_array($ips) || $ips === []) {
            $ips = [$host];
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $isPublic = filter_var(
                    $ip,
                    FILTER_VALIDATE_IP,
                    FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
                );
                if ($isPublic === false) {
                    return true;
                }
                continue;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                $normalized = strtolower($ip);
                if (
                    $normalized === '::1'
                    || str_starts_with($normalized, 'fe80:')
                    || str_starts_with($normalized, 'fc')
                    || str_starts_with($normalized, 'fd')
                ) {
                    return true;
                }
                $isPublic = filter_var(
                    $ip,
                    FILTER_VALIDATE_IP,
                    FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
                );
                if ($isPublic === false) {
                    return true;
                }
            }
        }

        return false;
    }
}
