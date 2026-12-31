<?php
declare(strict_types=1);

require_once __DIR__ . '/RemoteFeedImport.php';
require_once __DIR__ . '/RemoteNodeAddresses.php';
require_once __DIR__ . '/FilesystemPathPolicy.php';

/** Folder-local moderation. Only admitted references enter the ordinary Work tree. */
final class PoffHost
{
    private const MAX_PENDING = 20;
    private const MAX_EDGES = 100;
    private const RECEIPT_SECONDS = 604800;

    private static function require(bool $condition, string $error = 'Host access denied.', int $status = 403): void
    {
        if (!$condition) {
            throw new DomainException($error, $status);
        }
    }

    private static function folder(string $root, string $path): string
    {
        self::require(strlen($path) <= 4096 && !preg_match('~[\x00-\x1f\\\\]|(?:^|/)\.|//~', $path)
            && trim($path, '/') === $path && !PoffFilesystemPathPolicy::hasSymlinkComponent($root, $path)
            && !PoffFilesystemPathPolicy::crossesNodeBoundary($root, $path));
        $dir = realpath($root . '/' . $path);
        self::require(is_string($dir) && is_dir($dir) && ($dir === $root || str_starts_with($dir, $root . '/'))
            && !is_link(PoffConfig::configPath($dir)) && cmsEditModeAllowedForDirectory($dir, $root));
        return $dir;
    }

    private static function scope(array $config, ?string $nodeId): string
    {
        $host = $config['work']['capabilities']['host'] ?? null;
        $id = $config['id'] ?? null;
        if (!$nodeId || !PoffConfig::isNormalizedWorkId($id) || !is_array($host)
            || !in_array($host['mode'] ?? '', ['OPEN', 'CURATED'], true)
            || ($host['nodeId'] ?? '') !== $nodeId || ($host['workId'] ?? '') !== $id
            || !is_string($host['activation'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $host['activation'])) {
            return '';
        }
        return 'moderate:' . hash('sha256', $nodeId . ':' . $id . ':' . $host['activation']);
    }

    public static function publicInfo(array $config, string $root): array
    {
        $host = $config['work']['capabilities']['host'] ?? null;
        if (!$host || self::scope($config, PoffNodeIdentity::read($root)) === '') {
            return [];
        }
        return ['mode' => $host['mode'], 'id' => $config['id']];
    }

    private static function matches(?array $credential, string $scope, string $path): bool
    {
        return $scope !== '' && ($credential['audience'] ?? '') === 'host'
            && $credential['scopes'] === [$scope] && $credential['paths'] === [$path];
    }

    /** Owner authority comes only from the adapter. An explicit curator token never falls back to a cookie. */
    public static function execute(string $root, array $input, callable $ownerAccess, string $curator, string $receipt): array
    {
        $root = realpath($root) ?: throw new DomainException('Unknown Node.', 403);
        $path = $input['path'] ?? null;
        $op = $input['operation'] ?? null;
        self::require(is_string($path) && in_array($op, [
            'configure', 'inspect', 'issue', 'revoke', 'submit', 'withdraw', 'approve', 'reject', 'remove',
        ], true), 'Invalid Host operation.', 400);
        $dir = self::folder($root, $path);
        $identity = PoffFilesystemPathPolicy::captureIdentity($dir, 'folder');
        self::require($identity !== null);
        $file = PoffConfig::configPath($dir);
        $config = PoffConfig::readStoredConfigFile($file);
        self::require(is_array($config) || !file_exists($file));
        $config ??= [];
        $nodeId = PoffNodeIdentity::read($root);
        $scope = self::scope($config, $nodeId);
        $credentials = new PoffCredentials($root);
        $public = in_array($op, ['submit', 'withdraw'], true);
        $owner = !$public && $curator === '' && $ownerAccess();
        if (!$public && !$owner) {
            self::require(in_array($op, ['inspect', 'approve', 'reject', 'remove'], true)
                && $curator !== '' && self::matches($credentials->validate($curator, 'host'), $scope, $path));
        }
        $id = $config['id'] ?? '';
        if ($op === 'inspect' && $scope === '') {
            return ['mode' => 'OFF', 'hostId' => $id, 'owner' => true];
        }
        self::require(($input['hostId'] ?? null) === $id || $op === 'inspect');
        if ($op === 'configure') {
            $mode = $input['mode'] ?? null;
            self::require(in_array($mode, ['OFF', 'OPEN', 'CURATED'], true), 'Invalid Host mode.', 400);
            self::require($mode === 'OFF' || !in_array('converter', [
                $config['work']['type'] ?? '', $config['work']['template'] ?? '',
            ], true), 'Choose a Folder Work for this Host.', 400);
        } else {
            self::require($scope !== '');
        }

        return PoffConfig::withNodeMutationLock($root, static function () use (
            $root, $path, $dir, $identity, $file, $nodeId, $scope, $id, $credentials, $ownerAccess, $owner, $public,
            $input, $op, $curator, $receipt
        ): array {
            self::require(self::folder($root, $path) === $dir && PoffNodeIdentity::read($root) === $nodeId
                && PoffFilesystemPathPolicy::captureIdentity($dir, 'folder') === $identity);
            $current = PoffConfig::readStoredConfigFile($file);
            self::require(is_array($current) || !file_exists($file));
            $current ??= [];
            self::require(($current['id'] ?? '') === $id && self::scope($current, $nodeId) === $scope);
            if (!$public) {
                self::require($owner ? $ownerAccess() : self::matches($credentials->validate($curator, 'host'), $scope, $path));
            }
            if ($op === 'inspect') {
                $result = self::inspect($current);
                $result['owner'] = $owner;
                if ($owner) {
                    $result['curators'] = array_values(array_filter($credentials->listing() ?? [],
                        static fn(array $row): bool => self::matches($row, $scope, $path)
                            && $row['revokedAt'] === null && $row['expiresAt'] > time()));
                }
                return $result;
            }
            if ($op === 'issue') {
                $issued = $credentials->issue('host', [$scope], [$path]);
                self::require($issued !== null, 'Could not issue a curator credential.', 503);
                return $issued;
            }
            if ($op === 'revoke') {
                $key = $input['credentialId'] ?? null;
                self::require(is_string($key) && self::matches($credentials->validateId($key, 'host'), $scope, $path)
                    && $credentials->revoke($key));
                return ['revoked' => true];
            }

            if ($op === 'configure' && $input['mode'] === 'OFF' && !isset($current['work']['capabilities']['host'])) {
                return ['mode' => 'OFF', 'hostId' => $id];
            }
            $localId = $nodeId ?? PoffNodeIdentity::ensure($root);
            $update = PoffConfig::updateFolderConfig($dir, static function (array $data, ?array $stored) use (
                $op, $input, $id, $localId, $scope, $receipt, $dir
            ): array {
                self::require(($id === '' || $data['id'] === $id) && self::scope($data, $localId) === $scope);
                self::require(PoffConfig::isNormalizedWorkId($data['id'] ?? null));
                // A moderation write must never persist the resolved wrapper and its inherited partials.
                if (array_key_exists('layout', $stored['work'] ?? [])) {
                    $data['work']['layout'] = $stored['work']['layout'];
                } else {
                    unset($data['work']['layout']);
                }
                if ($op === 'configure') {
                    $result = self::configure($data, $localId, $input['mode'], $scope);
                } else {
                    $result = self::moderate($data, $input, $scope, $receipt, $dir);
                }
                $data['updatedAt'] = date('c');
                self::require(strlen(json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)) <= PoffConfig::MAX_FOLDER_CONFIG_BYTES,
                    'Folder metadata limit reached.', 413);
                return ['config' => $data, 'result' => $result];
            });
            self::require(empty($update['error']), 'Could not save the Host.', 503);
            return $update['result'];
        });
    }

    private static function configure(array &$data, string $nodeId, string $mode, string $scope): array
    {
        if ($mode === 'OFF') {
            self::require(!self::pending($data), 'Review pending submissions before disabling the Host.', 409);
            unset($data['work']['capabilities']['host'], $data['hostInbox']);
        } else {
            if ($scope === '') {
                unset($data['hostInbox']);
            }
            $data['work']['capabilities']['host'] = [
                'mode' => $mode, 'nodeId' => $nodeId, 'workId' => $data['id'],
                'activation' => $scope !== '' ? $data['work']['capabilities']['host']['activation'] : bin2hex(random_bytes(16)),
            ];
        }
        return ['mode' => $mode, 'hostId' => $data['id']];
    }

    private static function pending(array $data): array
    {
        $items = $data['hostInbox']['pending'] ?? [];
        self::require(is_array($items) && count($items) <= self::MAX_PENDING);
        return array_filter($items, static fn(array $item): bool => ($item['expiresAt'] ?? 0) > time());
    }

    private static function inspect(array $data): array
    {
        $edges = [];
        foreach ($data['tree'] ?? [] as $item) {
            if (($item['hostWorkId'] ?? '') === $data['id'] && isset($item['hostEntryId'])) {
                $edges[] = ['id' => $item['hostEntryId'], 'title' => $item['title'], 'url' => $item['pageLink']];
            }
        }
        return ['mode' => $data['work']['capabilities']['host']['mode'], 'hostId' => $data['id'],
            'pending' => array_values(self::pending($data)), 'entries' => $edges];
    }

    private static function reference(array $input, string $localId): array
    {
        $node = PoffNodeIdentity::normalizeId($input['nodeId'] ?? '');
        $kind = $input['kind'] ?? '';
        $work = $input['workId'] ?? '';
        $url = PoffRemoteNodeAddresses::normalizeUrl($input['url'] ?? '');
        $host = (string) parse_url($url, PHP_URL_HOST);
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        self::require($node !== '' && $node !== $localId && in_array($kind, ['node', 'file', 'folder'], true)
            && ($kind === 'node' ? $work === '' : PoffConfig::isNormalizedWorkId($work))
            && $title !== '' && strlen($title) <= 120 && !preg_match('/[<>\x00-\x1f\x7f]/', $title)
            && $url !== '' && strlen($url) <= 1024 && str_contains($host, '.')
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && !preg_match('/(?:^|\.)(?:localhost|local|internal|[0-9]+)\.?$/iD', $host),
            'Expected a title, a public HTTPS Node address and stable reference IDs.', 400);
        return ['title' => $title, 'kind' => $kind, 'nodeId' => $node, 'workId' => $work, 'url' => $url];
    }

    private static function moderate(array &$data, array $input, string $scope, string $receipt, string $dir): array
    {
        $op = $input['operation'];
        $host = $data['work']['capabilities']['host'];
        $pending = self::pending($data);
        $key = $input['id'] ?? '';
        $result = [];
        if ($op === 'submit') {
            $item = self::reference($input, $host['nodeId']);
            $recent = array_filter($data['hostInbox']['acceptedAt'] ?? [], static fn(int $at): bool => $at > time() - 900);
            self::require(count($recent) < 20, 'Host submission limit reached. Try again later.', 429);
            foreach ($pending as $other) {
                self::require($other['nodeId'] !== $item['nodeId'] || $other['workId'] !== $item['workId'],
                    'Reference already submitted.', 409);
            }
            $recent[] = time();
            $data['hostInbox']['acceptedAt'] = array_values($recent);
            $proof = bin2hex(random_bytes(32));
            $key = hash('sha256', $scope . ':' . $proof);
            if ($host['mode'] === 'CURATED') {
                self::checkCapacity($data, $item);
                self::require(count($pending) < self::MAX_PENDING, 'Host inbox full.', 429);
                $pending[$key] = $item + ['id' => $key, 'expiresAt' => time() + self::RECEIPT_SECONDS];
                $result = ['status' => 'pending', 'receipt' => $proof];
            } else {
                self::mount($data, $item, $key);
                $result = ['status' => 'approved'];
            }
        } elseif ($op === 'remove') {
            self::require(is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key));
            $matches = array_keys(array_filter($data['tree'], static fn($entry): bool =>
                ($entry['hostWorkId'] ?? '') === $data['id'] && ($entry['hostEntryId'] ?? '') === $key));
            self::require(count($matches) === 1);
            $entry = $data['tree'][$matches[0]];
            $name = $entry['name'];
            self::require(($entry['path'] ?? '') === $name && basename($name) === $name
                && !file_exists($dir . '/' . $name) && !is_link($dir . '/' . $name)
                && (!empty($entry['externalWork']) || !empty($entry['externalNode'])));
            PoffConfig::unmountTreeEntry($data, $matches[0]);
            $result = ['status' => 'removed'];
        } else {
            if ($op === 'withdraw') {
                self::require(preg_match('/^[a-f0-9]{64}$/D', $receipt) === 1);
                $key = hash('sha256', $scope . ':' . $receipt);
            }
            self::require(is_string($key) && isset($pending[$key]));
            if ($op === 'approve') {
                self::mount($data, self::reference($pending[$key], $host['nodeId']), $key);
            }
            unset($pending[$key]);
            $result = ['status' => match ($op) {
                'withdraw' => 'withdrawn', 'approve' => 'approved', 'reject' => 'rejected',
            }];
        }
        $data['hostInbox']['pending'] = $pending;
        return $result;
    }

    private static function checkCapacity(array $data, array $item): void
    {
        $tree = $data['tree'];
        $count = 0;
        foreach ($tree as $edge) {
            if (($edge['hostWorkId'] ?? '') === $data['id']) {
                $count++;
            }
            self::require(($edge['type'] ?? '') === 'parentlink' || ($edge['remoteNodeId'] ?? '') !== $item['nodeId']
                || ($edge['remoteWorkId'] ?? '') !== $item['workId'], 'Reference already mounted.', 409);
        }
        self::require($count < self::MAX_EDGES && count($tree) < PoffConfig::MAX_FOLDER_TREE_ITEMS,
            'Host capacity reached.', 409);
    }

    private static function mount(array &$data, array $item, string $key): void
    {
        self::checkCapacity($data, $item);
        $tree = $data['tree'];
        // Keep user-supplied labels out of paths. No remote fetch, feed sync or imported code.
        $name = 'entry-' . substr($key, 0, 24);
        self::require(!in_array($name, array_column($tree, 'name'), true));
        $node = $item['nodeId'];
        if ($item['kind'] === 'node') {
            $entry = ['type' => 'folder', 'externalNode' => true, 'remoteNodeId' => $node,
                'pageLink' => $item['url'], 'visible' => true];
        } else {
            $ref = ['remoteNodeId' => $node, 'remoteWorkId' => $item['workId']];
            $entry = PoffRemoteFeedImport::normalizeTreeEntries(['source' => ['nodeId' => $node], 'items' => [[
                'name' => $name, 'path' => $name, 'type' => $item['kind'], 'workId' => $item['workId'],
                'pageLink' => PoffRemoteNodeAddresses::workUrl([$node => $item['url']], $ref),
            ]]], '', $node, $tree)[0];
            unset($entry['remoteFeedUrl'], $entry['remoteFeedNodeId']);
        }
        $entry['path'] = $entry['name'] = $name;
        $entry['title'] = $item['title'];
        $entry['hostWorkId'] = $data['id'];
        $entry['hostEntryId'] = $key;
        $data['tree'][] = $entry;
        $data['treeHash'] = hash('sha256', json_encode($data['tree']));
    }
}
