const fs = require('fs');
const path = require('path');
const { spawnSync } = require('child_process');
const root = path.join(__dirname, '..');
const source = fs.readFileSync(path.join(root, 'src/includes/viewer.php'), 'utf8');
const standalone = fs.readFileSync(path.join(root, 'src/mcp/server.php'), 'utf8');
const builder = fs.readFileSync(path.join(root, 'build/build.php'), 'utf8');
const dispatcher = fs.readFileSync(path.join(root, 'src/mcp/dispatcher.php'), 'utf8');
const httpServer = fs.readFileSync(path.join(root, 'src/mcp/http-server.php'), 'utf8');
const mcpHelpers = fs.readFileSync(path.join(root, 'src/mcp/helpers.php'), 'utf8');
const remoteContentRoute = fs.readFileSync(path.join(root, 'src/mcp/routes/remote-content.php'), 'utf8');
const convertersRoute = fs.readFileSync(path.join(root, 'src/mcp/routes/converters.php'), 'utf8');
const convertRoute = fs.readFileSync(path.join(root, 'src/mcp/routes/convert.php'), 'utf8');
const converterNetworkRoute = fs.readFileSync(path.join(root, 'src/mcp/routes/converter-network.php'), 'utf8');
const createConverterRoute = fs.readFileSync(path.join(root, 'src/mcp/routes/create-converter.php'), 'utf8');
const remotePresentationRoute = fs.readFileSync(path.join(root, 'src/mcp/routes/remote-presentation.php'), 'utf8');
const promptTemplateRoute = fs.readFileSync(path.join(root, 'src/mcp/routes/prompt-template.php'), 'utf8');
const editConfigRoute = fs.readFileSync(path.join(root, 'src/mcp/routes/edit-config.php'), 'utf8');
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

test('all 66 current adapter argument, default, response and status contracts match', () => {
  const result = spawnSync('php', [path.join(__dirname, 'php_json_dispatch_contract.php')], { cwd: root, encoding: 'utf8' });
  expect(result.status).toBe(0);
  expect(result.stderr).toBe('');
  const actual = JSON.parse(result.stdout);
  expect(actual).toEqual(require('./json-dispatch-contract.json'));
  expect(Object.values(actual).reduce((count, routes) => count + Object.keys(routes).length, 0)).toBe(66);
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
  expect(mcpHelpers).toMatch(/function mcpReadLimitedRequestData\(int \$maxBytes\): array\s*\{\s*return mcpReadRequestData\(\$maxBytes\);\s*\}/);
  expect(dispatcher).not.toContain('call_user_func');
  expect(dispatcher).not.toContain('vendor/autoload');
});

test('edit-config receives HTTP method and body from the JSON adapter', () => {
  expect(dispatcher).toContain("'method' => $method");
  expect(dispatcher).toContain("'input' => $method === 'POST' ? mcpReadRequestData() : []");
  expect(editConfigRoute).not.toContain("$_SERVER['REQUEST_METHOD']");
  expect(editConfigRoute).not.toContain('mcpReadRequestData()');
});

test('export-content receives public URL base from its adapters', () => {
  expect(dispatcher).toContain("'baseUrl' => mcpRequestExportBaseUrl(),");
  expect(httpServer).toContain("$resolvedBaseUrl = mcpRequestExportBaseUrl();");
  expect(remoteContentRoute).not.toContain('mcpRequestExportBaseUrl()');
  expect(remoteContentRoute).not.toContain("\$_SERVER['HTTP_HOST']");
  expect(remoteContentRoute).not.toContain("\$_SERVER['SCRIPT_NAME']");
});

test('converters route receives normalized input from each adapter', () => {
  expect(dispatcher).toContain("$converterInput = mcpReadRequestData();");
  expect(dispatcher).toContain("'mimeType' => trim((string) ($converterInput['mimeType'] ?? mcpQueryString('mimeType', '') ?? ''))");
  expect(convertersRoute).not.toContain('mcpReadRequestData()');
  expect(convertersRoute).not.toContain('mcpQueryString(');
  expect(convertRoute).not.toContain('mcpReadRequestData()');
  expect(converterNetworkRoute).not.toContain('mcpReadRequestData()');
  expect(createConverterRoute).not.toContain('mcpReadRequestData()');
  expect(remotePresentationRoute).not.toContain('mcpReadRequestData()');
  expect(dispatcher).toContain("'host' => trim((string) (\$_SERVER['HTTP_HOST'] ?? ''))");
  expect(dispatcher).toContain("'scheme' => cmsRequestScheme(),");
  expect(remotePresentationRoute).not.toContain("\$_SERVER['HTTP_HOST']");
  expect(remotePresentationRoute).not.toContain('cmsRequestScheme()');
  expect(dispatcher).toContain("'nodeUrl' => mcpRequestNodeUrl(),");
  expect(converterNetworkRoute).not.toContain('mcpConverterCurrentNodeUrl');
  expect(converterNetworkRoute).not.toContain('mcpRequestNodeUrl()');
  expect(converterNetworkRoute).not.toContain("\$_SERVER['HTTP_HOST']");
  expect(promptTemplateRoute).not.toContain('mcpReadRequestData()');
  expect(dispatcher).toContain("'input' => mcpReadRequestData(),");
});

test('all JSON adapters retain structured traversal 413', () => {
  for (const text of [source, standalone, builder]) {
    expect(text).toMatch(/catch \(LengthException\) \{\s*mcpJsonResponse\(\[\s*'ok' => false,\s*'error' => 'Folder exceeds the safe tree limits\.',\s*\], 413\);/);
  }
});

test('all JSON adapters preserve shared route failure bodies and statuses', () => {
  for (const text of [source, standalone, builder]) {
    expect(text).toMatch(/catch \(McpRouteFailure \$failure\) \{\s*mcpJsonResponse\(\$failure->payload\(\), \$failure->status\);\s*\}/);
  }
});

test('Core and JSON route operations stay independent of direct HTTP transport', () => {
  const moduleDirectories = ['src/includes/Core', 'src/mcp/routes'];
  for (const relativeDirectory of moduleDirectories) {
    const moduleDirectory = path.join(root, relativeDirectory);
    const moduleFiles = fs.readdirSync(moduleDirectory)
      .filter(fileName => fileName.endsWith('.php'))
      .sort();

    expect(moduleFiles.length).toBeGreaterThan(0);
    for (const fileName of moduleFiles) {
      const source = fs.readFileSync(path.join(moduleDirectory, fileName), 'utf8');
      expect(source).not.toMatch(/\$_(?:GET|POST|REQUEST|SERVER|FILES|COOKIE|SESSION)\b/);
      expect(source).not.toMatch(/\b(?:header|http_response_code)\s*\(/);
      expect(source).not.toMatch(/\b(?:echo|print)\b/);
      expect(source).not.toMatch(/\b(?:mcpJsonError|mcpJsonResponse)\s*\(/);
      expect(source).not.toMatch(/\b(?:mcpRequestNodeUrl|mcpRequestExportBaseUrl|mcpQueryString|mcpRoutePath|mcpReadRequestData)\s*\(/);
    }
  }
});

test('tiny requests fit a small PHP heap even with the larger peer body limit', () => {
  const run = spawnSync('php', ['-n', '-d', 'memory_limit=32M', path.join(__dirname, 'php_request_reader.php')],
    { cwd: root, encoding: 'utf8' });
  expect(run.status).toBe(0);
  expect(run.stdout.trim()).toBe('ok');
});
