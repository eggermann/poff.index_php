const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const crypto = require('node:crypto');
const { spawnSync, execFileSync } = require('node:child_process');
const { publishFile } = require('../scripts/deploy/deploy-atomic');

// Opt in with a local Linux image. No pulls, SSH, Docker socket mount or application entrypoints.
const image = process.env.POFF_DEPLOY_TEST_IMAGE;
const digest = bytes => crypto.createHash('sha256').update(bytes).digest('hex');

(image ? test : test.skip)('a code-only rollback preserves later Work edits, Host queue and revocations', async () => {
    const base = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'poff-rollback-')));
    const root = path.join(base, 'public');
    const backupDir = '/fixture/private';
    const remoteFile = '/fixture/public/index.php';
    const localFile = path.join(base, 'upgrade.php');
    const live = path.join(root, 'index.php');
    const env = { ...process.env, POFF_AUTH_STATE_DIR: path.join(base, 'registry'), POFF_TEST_AUTH_BYPASS: '0' };
    const docker = args => execFileSync('docker', args, { encoding: 'utf8', timeout: 15000 }).trim();
    const php = (script, args, input) => JSON.parse(execFileSync('php', [script, root, ...args], {
        cwd: root, env, input: JSON.stringify(input), stdio: ['pipe', 'pipe', 'pipe'], encoding: 'utf8',
    }));
    const host = data => php(path.join(__dirname, 'php_host.php'), [], data);
    const cli = (...args) => php(path.join(__dirname, '../scripts/runtime/auth-credentials.php'), args, {});
    const config = () => JSON.parse(fs.readFileSync(path.join(root, 'poff.config.json')));
    let id;
    try {
        fs.mkdirSync(root);
        const original = '<?php /* synthetic previous release */';
        const upgrade = '<?php /* synthetic next release */';
        fs.writeFileSync(live, original, { mode: 0o640 });
        fs.writeFileSync(localFile, upgrade);
        fs.writeFileSync(path.join(root, '.poff-auth.php'), "<?php return ['passwordHash'=>'fixture-only'];");
        const editor = host({ fixture: 'owner' });
        const hostId = config().id;
        expect(hostId).toBeTruthy();
        const input = (operation, fields = {}) => ({ operation, path: '', hostId, ...fields });
        expect(host({ editor, input: input('configure', { mode: 'CURATED' }) }).mode).toBe('CURATED');
        const curator = host({ editor, input: input('issue') });
        const nodeId = JSON.parse(fs.readFileSync(path.join(root, 'poff.node.json'))).id;
        expect(nodeId).toMatch(/^poff_node_/);
        expect(host({ curator: curator.token, input: input('inspect') }).ok).toBe(true);
        id = docker(['run', '--pull=never', '--rm', '-d', '--network=none', '--read-only',
            '--cap-drop=ALL', '--security-opt=no-new-privileges', '--user', process.getuid() + ':' + process.getgid(),
            '--mount', 'type=bind,source=' + base + ',target=/fixture', image, 'sleep', '90']);
        const ssh = {
            async execCommand(command) {
                const result = spawnSync('docker', ['exec', id, 'sh', '-c', command], { encoding: 'utf8', timeout: 10000 });
                if (result.error) throw result.error;
                if (result.stderr) throw new Error(result.stderr);
                return { code: result.status, stdout: result.stdout };
            },
            async putFile(source, target) {
                expect(path.posix.dirname(target)).toBe(backupDir);
                fs.copyFileSync(source, path.join(base, 'private', path.posix.basename(target)));
            },
        };
        const deploy = params => publishFile(ssh, { remoteFile, backupDir, ...params });
        fs.chmodSync(root, 0o750);
        for (const misplaced of ['/fixture', '/fixture/public']) {
            const dir = misplaced === '/fixture' ? base : root;
            const before = fs.statSync(dir).mode;
            await expect(deploy({ localFile, backupDir: misplaced })).rejects.toThrow('Private staging');
            expect(fs.statSync(dir).mode).toBe(before);
        }
        const css = path.join(base, 'theme.css');
        fs.writeFileSync(css, '/* release */');
        const asset = { localFile: css, releaseRoot: '/fixture/public', backupDir, onlyIfMissing: true,
            remoteFile: '/fixture/public/.layout/assets/theme.css' };
        const theme = path.join(root, '.layout/assets/theme.css');
        await publishFile(ssh, asset);
        fs.writeFileSync(theme, '/* owner edit */');
        await publishFile(ssh, asset);
        expect(fs.readFileSync(theme, 'utf8')).toBe('/* owner edit */');
        fs.symlinkSync('../private', path.join(root, 'alias'));
        await expect(publishFile(ssh, { ...asset, remoteFile: '/fixture/public/alias/asset.css' }))
            .rejects.toThrow('Private staging');
        expect(fs.existsSync(path.join(base, 'private/asset.css'))).toBe(false);
        fs.unlinkSync(path.join(root, 'alias'));
        const restoreFrom = await deploy({ localFile, expectedHash: digest(original) });
        expect(fs.readFileSync(live, 'utf8')).toBe(upgrade);
        expect(fs.statSync(live).mode & 0o777).toBe(0o640);
        expect(fs.statSync(path.join(base, 'private')).mode & 0o777).toBe(0o700);

        const submission = host({ input: input('submit', { kind: 'node', title: 'Later submission',
            url: 'https://publisher.example/', nodeId: 'poff_node_' + 'c'.repeat(32) }) });
        expect(submission.status).toBe('pending');
        expect(cli('revoke', '--id=' + curator.credential.id)).toBe(true);
        const content = path.join(root, 'story.md');
        fs.writeFileSync(content, '# Later edit');
        const metadata = config();
        expect(host({ curator: curator.token, input: input('inspect') }).error).toBeTruthy();
        await expect(deploy({ restoreFrom, expectedHash: digest(original) })).rejects.toThrow('Remote validation');
        expect(fs.readFileSync(live, 'utf8')).toBe(upgrade);

        const undo = await deploy({ restoreFrom, expectedHash: digest(upgrade) });
        expect(fs.readFileSync(live, 'utf8')).toBe(original);
        expect(fs.readFileSync(path.join(base, 'private', path.posix.basename(undo)), 'utf8')).toBe(upgrade);
        expect(fs.readdirSync(path.join(base, 'private')).some(name => name.endsWith('.candidate'))).toBe(false);
        expect(config()).toEqual(metadata);
        expect(fs.readFileSync(theme, 'utf8')).toBe('/* owner edit */');
        expect(config().id).toBe(hostId);
        expect(JSON.parse(fs.readFileSync(path.join(root, 'poff.node.json'))).id).toBe(nodeId);
        expect(fs.readFileSync(content, 'utf8')).toBe('# Later edit');
        expect(host({ curator: curator.token, input: input('inspect') }).error).toBeTruthy();
        expect(host({ editor, input: input('inspect') }).pending).toHaveLength(1);
        expect(host({ receipt: submission.receipt, input: input('withdraw') }).status).toBe('withdrawn');
    } finally {
        try { if (id) docker(['rm', '-f', id]); }
        finally { fs.rmSync(base, { force: true, recursive: true }); }
    }
}, 60000);
