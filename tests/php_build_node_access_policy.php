<?php
declare(strict_types=1);

require_once __DIR__ . '/../build/NodeAccessPolicy.php';
require_once __DIR__ . '/../src/includes/viewer/edit/upload/core.php';

if (($argv[1] ?? '') === '--runtime-inputs') {
    $password = bin2hex(random_bytes(24));
    echo json_encode([
        'accessRules' => cmsNodeAccessPolicyApacheRules(),
        'password' => $password,
        'passwordHash' => password_hash($password, PASSWORD_DEFAULT),
    ], JSON_THROW_ON_ERROR);
    exit(0);
}

$keepFixture = isset($argv[1]) && trim((string) $argv[1]) !== '';
$temporaryRoot = $keepFixture
    ? rtrim((string) $argv[1], DIRECTORY_SEPARATOR)
    : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'poff-build-node-policy-' . bin2hex(random_bytes(6));
$nodeRoot = $temporaryRoot . DIRECTORY_SEPARATOR . 'node';
$outsidePath = $temporaryRoot . '-outside';
mkdir($nodeRoot, 0700, true);
file_put_contents($outsidePath, 'outside-policy-marker');

try {
    $customPolicyPath = $nodeRoot . DIRECTORY_SEPARATOR . '.htaccess';
    $customPolicy = "# Existing operator rule\nOptions -Indexes\n";
    file_put_contents($customPolicyPath, $customPolicy);
    BuildNodeAccessPolicy::install($nodeRoot);
    $firstInstall = (string) file_get_contents($customPolicyPath);
    $damagedPolicy = str_replace('Require all denied', 'Require all granted', $firstInstall);
    file_put_contents($customPolicyPath, $damagedPolicy);
    BuildNodeAccessPolicy::install($nodeRoot);
    $secondInstall = (string) file_get_contents($customPolicyPath);
    BuildNodeAccessPolicy::install($nodeRoot);
    $thirdInstall = (string) file_get_contents($customPolicyPath);

    mkdir($nodeRoot . DIRECTORY_SEPARATOR . '.works', 0700, true);
    mkdir($nodeRoot . DIRECTORY_SEPARATOR . '.layout', 0700, true);
    file_put_contents($nodeRoot . DIRECTORY_SEPARATOR . 'poff.config.json', '{"title":"private-config"}');
    file_put_contents($nodeRoot . DIRECTORY_SEPARATOR . 'nested.config.toon', 'private-config');
    file_put_contents($nodeRoot . DIRECTORY_SEPARATOR . '.works' . DIRECTORY_SEPARATOR . 'note.txt.config.json', '{"title":"private-work"}');
    file_put_contents($nodeRoot . DIRECTORY_SEPARATOR . '.layout' . DIRECTORY_SEPARATOR . 'style.css', 'body{}');
    file_put_contents($nodeRoot . DIRECTORY_SEPARATOR . 'public.txt', 'public-content');
    file_put_contents($nodeRoot . DIRECTORY_SEPARATOR . 'index.php', '<?php echo "index";');
    file_put_contents($nodeRoot . DIRECTORY_SEPARATOR . 'other.php', '<?php echo "private";');
    mkdir($nodeRoot . DIRECTORY_SEPARATOR . 'nested', 0700, true);
    file_put_contents($nodeRoot . DIRECTORY_SEPARATOR . 'nested' . DIRECTORY_SEPARATOR . 'index.php', '<?php echo "private";');

    $linkRoot = $temporaryRoot . DIRECTORY_SEPARATOR . 'linked-node';
    mkdir($linkRoot, 0700);
    $linkedPolicyPath = $linkRoot . DIRECTORY_SEPARATOR . '.htaccess';
    $linkedPolicyCreated = symlink($outsidePath, $linkedPolicyPath);
    $linkedPolicyRejected = false;
    try {
        BuildNodeAccessPolicy::install($linkRoot);
    } catch (RuntimeException) {
        $linkedPolicyRejected = true;
    }

    echo json_encode([
        'customRulesPreserved' => str_contains($firstInstall, $customPolicy),
        'metadataDenied' => str_contains($firstInstall, 'Require all denied')
            && str_contains($firstInstall, '\\.config\\.(?:json|toon)'),
        'privateWorksDenied' => str_contains($firstInstall, 'RewriteRule (^|/)\\.works'),
        'phpExecutionDenied' => str_contains($firstInstall, 'RewriteRule ^(?!index\\.php$).+\\.(?:php[0-9]?|phtml|phar)'),
        'policyInstalledBeforeCustomRules' => strpos($firstInstall, '# BEGIN PAGEOFF NODE ACCESS POLICY') < strpos($firstInstall, '# Existing operator rule'),
        'managedPolicyRepaired' => str_contains($secondInstall, 'Require all denied')
            && !str_contains($secondInstall, 'Require all granted'),
        'policyInstallIdempotent' => $secondInstall === $thirdInstall,
        'linkedPolicyRejected' => $linkedPolicyCreated && $linkedPolicyRejected && is_link($linkedPolicyPath),
        'outsidePolicyUnchanged' => file_get_contents($outsidePath) === 'outside-policy-marker',
        'runtimePolicyUsesSharedRules' => str_starts_with(cmsDefaultHtaccessContents(), cmsNodeAccessPolicyApacheRules()),
    ], JSON_UNESCAPED_SLASHES);
} finally {
    if ($keepFixture) {
        exit(0);
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($temporaryRoot, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if ($entry->isLink() || !$entry->isDir()) {
            @unlink($entry->getPathname());
        } else {
            @rmdir($entry->getPathname());
        }
    }
    @rmdir($temporaryRoot);
    @unlink($outsidePath);
}
