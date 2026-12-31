const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawnSync } = require('child_process');
test('MCP request and actual registered callbacks enforce independent audience, scopes and paths', () => {
  const base = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'poff-mcp-scopes-')));
  const root = path.join(base, 'node'); fs.mkdirSync(root);
  try {
    const p = spawnSync('php', [path.join(__dirname, 'php_mcp_scoped_credentials.php'), root], { encoding: 'utf8' });
    if (p.status !== 0 || p.stderr) throw new Error(p.stderr || p.stdout);
    expect(JSON.parse(p.stdout).checks.length).toBeGreaterThan(20);
  } finally { fs.rmSync(base, { recursive: true, force: true }); }
}, 10000);

test('live Streamable JSON requests keep scopes and revocation independent of the legacy server token', async () => {
  const http = require('http');
  const net = require('net');
  const { spawn } = require('child_process');
  const base = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'poff-mcp-live-auth-')));
  const root = path.join(base, 'node'); fs.mkdirSync(root); fs.mkdirSync(path.join(root, 'works'));
  fs.writeFileSync(path.join(root, 'works/note.txt'), 'scoped note');
  const hash = spawnSync('php', ['-r', 'echo password_hash("fixture-password", PASSWORD_DEFAULT);'], { encoding: 'utf8' });
  fs.writeFileSync(path.join(root, '.poff-auth.php'), `<?php return ['passwordHash'=>'${hash.stdout}'];\n`);
  const env = { ...process.env, MCP_JSON: '1', POFF_TEST_AUTH_BYPASS: '0', POFF_MCP_NODE_ROOT: root,
    POFF_AUTH_STATE_DIR: path.join(base, 'private-state'), POFF_MCP_ALLOWED_ORIGINS: '["https://editor.example.test"]' };
  delete env.POFF_BASE;
  // Deliberately retain a valid shared legacy secret in the listener environment:
  // a scoped request must not inherit its authority.
  const legacy = require('crypto').createHmac('sha256', hash.stdout).update(require('crypto').createHash('sha1').update(root).digest('hex') + '|' + hash.stdout).digest('hex');
  env.POFF_MCP_EDITOR_AUTH_TOKEN = legacy;
  const operator = (...args) => {
    const p = spawnSync('php', [path.join(__dirname, '../scripts/runtime/auth-credentials.php'), root, ...args], { env, encoding: 'utf8' });
    if (p.status !== 0 || p.stderr) throw new Error(p.stderr || p.stdout);
    return JSON.parse(p.stdout);
  };
  const read = operator('issue', '--scopes=read', '--paths=works');
  const write = operator('issue', '--scopes=write');
  const editor = operator('issue', '--audience=editor');
  const reservation = net.createServer(); await new Promise(resolve => reservation.listen(0, '127.0.0.1', resolve));
  const port = reservation.address().port; await new Promise(resolve => reservation.close(resolve)); env.POFF_MCP_PORT = String(port);
  let server, stderr = '';
  function request(token, method, params = {}, headers = {}, query = '') {
    return new Promise((resolve, reject) => {
      const body = JSON.stringify({ jsonrpc: '2.0', id: 1, method, params });
      const r = http.request({ hostname: '127.0.0.1', port, path: '/mcp' + query, method: 'POST', headers: {
        Accept: 'application/json, text/event-stream', 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(body),
        ...(token ? { Authorization: `Bearer ${token}` } : {}), ...headers,
      } }, response => { let out = ''; response.on('data', x => { out += x; }); response.on('end', () => {
        let data; try { data = JSON.parse(out); } catch { data = out; }
        resolve({ status: response.statusCode, connection: response.headers.connection,
          retryAfter: response.headers['retry-after'], data });
      }); });
      r.setTimeout(5000, () => r.destroy(new Error('MCP request timed out'))); r.on('error', reject); r.end(body);
    });
  }
  // Synchronize two local clients at the HTTP handshake without a timing delay.
  async function checkAdmission() {
    const { once } = require('events');
    const body = JSON.stringify({ jsonrpc: '2.0', id: 2, method: 'tools/list', params: {} });
    const clients = new Map();
    async function start() {
      const client = http.request({ hostname: '127.0.0.1', port, path: '/mcp', method: 'POST', agent: false,
        headers: { Accept: 'application/json, text/event-stream', 'Content-Type': 'application/json',
          'Content-Length': Buffer.byteLength(body), Expect: '100-continue', Authorization: 'Bearer ' + read.token } });
      clients.set(client, null);
      client.setTimeout(3000, () => client.destroy(new Error('Local MCP handshake timed out')));
      // Client cancellation can emit ECONNRESET after the handshake.
      client.on('error', error => clients.set(client, error));
      const accepted = once(client, 'continue');
      client.flushHeaders();
      await accepted;
      return client;
    }
    try {
      const first = await start();
      const second = await start();
      expect(await request(read.token, 'tools/list')).toMatchObject({ status: 503, retryAfter: '1', connection: 'close' });
      const closed = new Promise(resolve => second.once('close', resolve));
      second.destroy();
      await closed;
      if (clients.get(second) && clients.get(second).code !== 'ECONNRESET') throw clients.get(second);
      expect((await request(read.token, 'tools/list')).status).toBe(200);
      if (clients.get(first)) throw clients.get(first);
      const result = once(first, 'response');
      first.end(body);
      const [response] = await result;
      let content = '';
      for await (const chunk of response) content += chunk;
      expect(response.statusCode).toBe(200);
      expect(JSON.parse(content).result.tools).toHaveLength(9);
    } finally {
      for (const client of clients.keys()) client.destroy();
    }
  }
  try {
    server = spawn('php', [path.join(__dirname, '../src/mcp/http-server.php')], { env, stdio: ['ignore', 'ignore', 'pipe'] });
    server.stderr.on('data', x => { stderr += x; });
    let ready = false;
    for (let i = 0; i < 80; i++) {
      if (server.exitCode !== null) throw new Error(stderr || 'MCP listener exited');
      try { await request('', 'ping'); ready = true; break; } catch { await new Promise(resolve => setTimeout(resolve, 50)); }
    }
    expect(ready).toBe(true);
    const unauthorized = await request('', 'ping');
    expect(unauthorized.status).toBe(401);
    expect(unauthorized.connection).toBe('close');
    const initialized = await request(read.token, 'initialize', { protocolVersion: '2025-03-26', capabilities: {}, clientInfo: { name: 'credential-regression', version: '1' } });
    if (initialized.status !== 200) throw new Error(JSON.stringify(initialized));
    expect(initialized.data.result.serverInfo.name).toBe('poff-mcp');
    await checkAdmission();
    const listing = await request(read.token, 'tools/list');
    expect(listing.data.result.tools).toHaveLength(9);
    const converters = await request(read.token, 'tools/call', { name: 'converters', arguments: { path: 'works/note.txt' } });
    expect(converters.data.result.isError).toBe(false);
    const denied = await request(read.token, 'tools/call', { name: 'create', arguments: { dest: 'must-not-exist' } });
    expect(denied.data.result.isError).toBe(true);
    expect(fs.existsSync(path.join(root, 'poff/must-not-exist'))).toBe(false);
    const created = await request(write.token, 'tools/call', { name: 'create', arguments: { dest: 'explicit-write' } });
    expect(created.data.result.isError).toBe(false);
    expect(fs.existsSync(path.join(root, 'poff/explicit-write'))).toBe(true);
    expect((await request(editor.token, 'tools/list')).status).toBe(401);
    expect((await request(read.token, 'tools/list', {}, { Origin: 'https://other.example.test' })).status).toBe(403);
    expect((await request('', 'tools/list', {}, {}, '?authToken=' + read.token)).status).toBe(401);
    operator('revoke', '--id=' + read.credential.id);
    expect((await request(read.token, 'tools/list')).status).toBe(401);
    expect((await request(write.token, 'tools/list')).status).toBe(200);
  } finally {
    if (server && server.exitCode === null) {
      const stopped = new Promise(resolve => server.once('exit', resolve)); server.kill('SIGTERM'); await stopped;
    }
    fs.rmSync(base, { recursive: true, force: true });
  }
}, 20000);
