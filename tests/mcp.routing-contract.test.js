const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');
const root = path.join(__dirname, '..');
const source = fs.readFileSync(path.join(root, 'src/includes/viewer.php'), 'utf8');
const standalone = fs.readFileSync(path.join(root, 'src/mcp/server.php'), 'utf8');
const builder = fs.readFileSync(path.join(root, 'build/build.php'), 'utf8');
const dispatcher = fs.readFileSync(path.join(root, 'src/mcp/dispatcher.php'), 'utf8');
const permissions = fs.readFileSync(path.join(root, 'src/docs/pageoff-node-konzept/permissions-model.md'), 'utf8');

test('three JSON adapters invoke one source-owned dispatcher and Builder embeds it once', () => {
  for (const text of [source, standalone, builder]) {
    expect(text).toContain('mcpDispatchJsonRoute(');
    expect(text).not.toContain('switch ($route)');
  }
  expect(source).toContain("require_once __DIR__ . '/../mcp/dispatcher.php'");
  expect(standalone).toContain("require_once __DIR__ . '/dispatcher.php'");
  expect(builder.split("'/mcp/dispatcher.php'")).toHaveLength(2);
  expect(builder.indexOf("'/mcp/routes/style.php'")).toBeLessThan(builder.indexOf("'/mcp/dispatcher.php'"));
});

test('shared dispatcher inventories exactly the documented JSON routes', () => {
  const routes = [...dispatcher.matchAll(/case '([^']+)':/g)].map(match => match[1]).sort();
  const table = permissions.split('## JSON Node API routes')[1]?.split('**HTTP method')[0] || '';
  const documented = [...table.matchAll(/^\| `([^`]+)` \|/gm)].map(match => match[1]).sort();
  expect(routes).toEqual(documented);
  expect(new Set(routes).size).toBe(routes.length);
});

test('all 63 pre-extraction adapter argument, default, response and status contracts remain identical', () => {
  const result = spawnSync('php', [path.join(__dirname, 'php_json_dispatch_contract.php')], { cwd: root, encoding: 'utf8' });
  expect(result.status).toBe(0);
  expect(result.stderr).toBe('');
  const actual = JSON.parse(result.stdout);
  expect(actual).toEqual(require('./json-dispatch-contract.json'));
  expect(Object.values(actual).reduce((count, routes) => count + Object.keys(routes).length, 0)).toBe(63);
});

test('adapter create overrides, standalone info and error boundaries stay explicit', () => {
  expect(source).toContain("mcpDispatchJsonRoute($route, $rootDir, $mcpUrl, $runtime['poffDir']");
  expect(builder).toContain('mcpDispatchJsonRoute($route, $baseDir, $mcpUrl, mcpPoffDirOverride()');
  expect(standalone).toContain("$runtime['poffDir'], $configPath");
  expect(standalone).toContain('mcpEnsureConfig($configPath, $tree, false)');
  expect(standalone).not.toContain('catch (Throwable $error)');
  for (const text of [source, builder]) {
    expect(text).toContain('register_shutdown_function(static function (): void');
    expect(text).toContain('catch (Throwable $error)');
  }
});

test('method admission precedes decoding; peer execution keeps its larger bounded reader', () => {
  expect(dispatcher.indexOf('mcpEnforceHttpRouteMethod($route)')).toBeLessThan(dispatcher.indexOf('switch ($route)'));
  expect(dispatcher).toContain('mcpReadLimitedRequestData(Converter::MAX_REMOTE_REQUEST_BYTES)');
  expect(dispatcher).not.toContain('call_user_func');
  expect(dispatcher).not.toContain('vendor/autoload');
});

test('all JSON adapters retain structured traversal 413', () => {
  for (const text of [source, standalone, builder]) {
    expect(text).toMatch(/catch \(LengthException\) \{\s*mcpJsonResponse\(\[\s*'ok' => false,\s*'error' => 'Folder exceeds the safe tree limits\.',\s*\], 413\);/);
  }
});
