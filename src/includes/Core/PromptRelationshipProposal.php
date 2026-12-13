<?php
declare(strict_types=1);

final class PoffPromptRelationshipProposal
{
    public const MAX_PROPOSALS = 3;
    public const MAX_URL_BYTES = 2048;
    public const MAX_MOUNT_PATH_BYTES = 512;

    public static function normalize(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $proposals = [];
        foreach (array_slice($value, 0, self::MAX_PROPOSALS) as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }

            $mode = strtolower(trim((string) ($candidate['mode'] ?? '')));
            if (!in_array($mode, ['follow', 'mount', 'mount-node'], true)) {
                continue;
            }

            $url = trim((string) ($candidate['url'] ?? ''));
            if ($url === ''
                || strlen($url) > self::MAX_URL_BYTES
                || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
                continue;
            }

            $parts = parse_url($url);
            if (!is_array($parts)
                || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
                || trim((string) ($parts['host'] ?? '')) === ''
                || isset($parts['user'])
                || isset($parts['pass'])
                || isset($parts['fragment'])) {
                continue;
            }

            $proposal = [
                'mode' => $mode,
                'url' => $url,
            ];
            if ($mode === 'mount') {
                $mountPath = trim((string) ($candidate['mountPath'] ?? ''), "/\\");
                $segments = preg_split('#[\\\\/]#', $mountPath) ?: [];
                if ($mountPath === ''
                    || strlen($mountPath) > self::MAX_MOUNT_PATH_BYTES
                    || preg_match('/[\x00-\x1f\x7f]/', $mountPath) === 1
                    || in_array('.', $segments, true)
                    || in_array('..', $segments, true)) {
                    continue;
                }
                $proposal['mountPath'] = $mountPath;
            }

            $proposals[] = $proposal;
        }

        return $proposals;
    }
}
