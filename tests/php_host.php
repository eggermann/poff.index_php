<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__ . '/../src/includes/functions.php';
require_once __DIR__ . '/../src/includes/MediaType.php';
require_once __DIR__ . '/../src/includes/Worktype.php';
require_once __DIR__ . '/../src/includes/PoffConfig.php';
require_once __DIR__ . '/../src/includes/viewer/utils.php';
require_once __DIR__ . '/../src/includes/viewer/edit.php';

$root = realpath($argv[1]);
chdir($root);
$request = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
$_SERVER['REQUEST_METHOD'] = $request['method'] ?? 'POST';
$_SERVER['HTTP_SEC_FETCH_SITE'] = $request['site'] ?? 'same-origin';
$_SERVER['HTTP_X_POFF_CURATOR'] = $request['curator'] ?? '';
$_SERVER['HTTP_X_POFF_RECEIPT'] = $request['receipt'] ?? '';
$_SERVER['HTTP_X_POFF_EDITOR_AUTH'] = $request['editor'] ?? '';
if (isset($request['fixture'])) {
    $config = PoffConfig::ensure($root);
    echo json_encode(match ($request['fixture']) {
        'copy' => PoffConfig::reassignWorkIdForCopy(PoffConfig::readStoredConfigFile(PoffConfig::configPath($root))),
        'ensure' => $config,
        'update' => PoffConfig::updateFolderConfig($root, static fn(array $data): array => ['config' => $data]),
        'owner' => (new PoffCredentials($root))->issue('editor', ['editor'])['token'],
        'read' => PoffConfig::read($root),
        'rotate' => PoffNodeIdentity::rotate($root),
        'reset' => cmsResetFolderTarget($root, ''),
        'generic' => PoffConfig::editedCapabilities($config['work'], ['host' => ['mode' => 'OPEN'], 'other' => true]),
        'expiry' => (new PoffCredentials($root, static fn() => time() + 604801))->validate($request['token'], 'host'),
        'descendant' => PoffCredentials::pathAllowed($request['credential'], 'nested'),
        'mcp' => (new PoffCredentials($root))->validate($request['token'], 'mcp'),
        'legacy' => cmsCreateLinkEntry($root, 'Legacy', 'https://owner.example/?view=1&file=one', [
            'pendingApproval' => true, 'externalSubmissionSettings' => ['enabled' => true, 'whitelistEnabled' => false],
        ]),
    }, JSON_THROW_ON_ERROR);
    exit;
}
register_shutdown_function(static function (): void {
    fwrite(STDERR, (string) (http_response_code() ?: 200));
});
cmsHandleHostAction($root, json_encode($request['input'], JSON_THROW_ON_ERROR));
