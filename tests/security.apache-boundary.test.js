const fs = require('fs');
const os = require('os');
const path = require('path');
const net = require('net');
const http = require('http');
const { spawn, spawnSync, execFileSync } = require('child_process');

const ROOT = path.resolve(__dirname, '..');
const APACHE = process.env.POFF_APACHE_BIN || '/Applications/MAMP/Library/bin/httpd';
const integration = fs.existsSync(APACHE) ? test : test.skip;

function head(port, target) {
  return new Promise((resolve, reject) => {
    const request = http.request({ host: '127.0.0.1', port, path: target, method: 'HEAD' }, response => {
      response.resume();
      resolve(response.statusCode);
    });
    request.setTimeout(1000, () => request.destroy(new Error('HTTP timeout')));
    request.on('error', reject);
    request.end();
  });
}

async function reservePort() {
  const socket = net.createServer();
  await new Promise(resolve => socket.listen(0, '127.0.0.1', resolve));
  const { port } = socket.address();
  await new Promise(resolve => socket.close(resolve));
  return port;
}

integration('disposable Apache denies private files and handlers while preserving public assets', async () => {
  const temporary = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'poff-apache-boundary-')));
  const documentRoot = path.join(temporary, 'node');
  let server;
  try {
    const installed = spawnSync('php', [path.join(__dirname, 'php_build_node_access_policy.php'), temporary], {
      cwd: ROOT, encoding: 'utf8',
    });
    if (installed.status !== 0) throw new Error(installed.stderr || installed.stdout);
    const denied = [
      'poff.config.json', 'poff.config.toon', 'nested/work.config.json',
      'poff.node.json', 'auth.config.php', '.poff-auth.php', '.poff-node-addresses.json',
      '.poff-node-identity.lock', '.env', '.env.production', '.git/config',
      '.works/note.txt.config.json', '.works/note.layout/script.js',
      'nested/.works/private.txt', '.layout/.secret', 'edit.allow', 'edit.not-allow',
      'other.php', 'nested/index.php', 'converter.PHP', 'worker.cgi', 'worker.pl',
      'worktypes/templates/converter/convert-pageoff-remote-image/converter.php',
      'worker.fcgi', 'worker.phar', 'worker.phps', 'image.php.jpg',
      'poff.config.json.bak', 'auth.config.php.old', 'index.php~', 'notes.txt.bak',
      'notes.txt.tmp', '.pageoff-access-policy-random', '.poff-auth-random',
      'nested/notes.txt.orig', 'nested/editor.swp',
    ];
    const allowed = ['index.php', 'public.txt', 'nested/public.txt', '.layout/style.css',
      '.layout/script.js', '.layout/poff.profile.jpg', '.layout/assets/logo.png', 'nested/.layout/work.hbs', 'work.html'];
    for (const relative of [...denied, ...allowed]) {
      const file = path.join(documentRoot, relative);
      fs.mkdirSync(path.dirname(file), { recursive: true });
      fs.writeFileSync(file, 'synthetic fixture');
    }

    const port = await reservePort();
    const library = path.resolve(path.dirname(APACHE), '..');
    const modules = process.env.POFF_APACHE_MODULES || path.join(library, 'modules');
    const config = path.join(temporary, 'httpd.conf');
    const moduleLines = ['unixd', 'authz_core', 'rewrite'].map(name =>
      `LoadModule ${name}_module "${path.join(modules, `mod_${name}.so`)}"`);
    const user = os.userInfo().username;
    const group = execFileSync('id', ['-gn'], { encoding: 'utf8' }).trim();
    fs.writeFileSync(config, [
      `ServerRoot "${library}"`, ...moduleLines,
      `Listen 127.0.0.1:${port}`, 'ServerName localhost',
      `PidFile "${path.join(temporary, 'httpd.pid')}"`,
      `ErrorLog "${path.join(temporary, 'error.log')}"`,
      `User ${user}`, `Group ${group}`, `DocumentRoot "${documentRoot}"`,
      `<Directory "${documentRoot}">`, 'AllowOverride All', 'Options FollowSymLinks',
      'Require all granted', '</Directory>',
    ].join('\n'));
    const syntax = spawnSync(APACHE, ['-t', '-f', config], { encoding: 'utf8' });
    if (syntax.status !== 0) throw new Error(syntax.stderr);
    server = spawn(APACHE, ['-X', '-f', config], { stdio: 'ignore' });
    let ready = false;
    for (let attempt = 0; attempt < 60; attempt += 1) {
      if (server.exitCode !== null) throw new Error(fs.readFileSync(path.join(temporary, 'error.log'), 'utf8'));
      try { await head(port, '/public.txt'); ready = true; break; } catch { /* Wait for our server only. */ }
      await new Promise(resolve => setTimeout(resolve, 50));
    }
    if (!ready) throw new Error('Disposable Apache did not start.');
    for (const relative of denied) {
      const status = await head(port, `/${relative}`);
      if (status !== 403) throw new Error(`${relative}: expected 403, received ${status}`);
    }
    for (const relative of allowed) {
      const status = await head(port, `/${relative}`);
      if (status !== 200) throw new Error(`${relative}: expected 200, received ${status}`);
    }
  } finally {
    if (server && server.exitCode === null) {
      const exited = new Promise(resolve => server.once('exit', resolve));
      server.kill('SIGTERM');
      await exited;
    }
    fs.rmSync(temporary, { recursive: true, force: true });
    fs.rmSync(`${temporary}-outside`, { force: true });
  }
}, 15000);
