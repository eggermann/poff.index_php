# Remote Converter Protocol: `poff-converter/1`

Current runtime evidence (30 November 2026): [compiled-runtime-verification.md](compiled-runtime-verification.md) records production/development candidate builds, 72 compiled HTTP checks each and the headed production browser journey. Earlier statements below about missing compiled/browser evidence describe the preceding checkpoint; production/Nginx/native decoder/OS-isolation gates remain.

Status: implementation-backed contract from the current source tree. This document records current behavior, including unsafe or incomplete behavior; it does not describe every current behavior as a recommended policy. New proposals are labeled separately. No protocol-version change is defined here.

## Executive summary

The three documented JSON Node API operations exist today. `converter-offers` publishes provider-side offers, `remote-converters` queries one URL supplied by the authenticated editor, and `convert-offered` executes an offered converter on the provider. They are wired once in `src/mcp/dispatcher.php`, invoked by `src/includes/viewer.php` and `src/mcp/server.php` and embedded by `build/build.php`. They are not missing routes and must not be recreated.

The existing editor already connects provider discovery to selection and conversion. Local execution is a separate `converters` → `convert` flow. Results return to the consumer and are saved through `save-converted-work`; the remote provider does not write into the consumer's filesystem.

Security boundary after the current repair: provider discovery remains public by design but lists only explicitly opted-in capabilities. Offered execution requires a signed, fresh, non-replayed trusted-peer request. Outbound requests reject private/reserved A or AAAA answers and pin the selected public address to the connection; hostname transport requires PHP cURL. Remote conversion requires HTTPS apart from the built-in trusted local converter endpoints.

## Components and full lifecycle

Recipe reconciliation (22 November 2026):

| Recipe phase | Verified implementation / evidence | Remaining work |
| --- | --- | --- |
| Route reconciliation and discovery | Three existing JSON routes in source, standalone router and Builder; routing contract tests | Bundled runtime equivalence is not asserted |
| Work Editor | Existing selection and explicit provider URL; editor regression tests | Full browser interaction with a local provider remains unverified |
| Execution and local save | HMAC peer execution, bounded transport and guarded save modes; converter tests | Controlled local PHP HTTP provider lifecycle is covered; production TLS is not exercised |
| Output validation | Offered MIME and body bounds; save validates optional integer size against actual decoded/downloaded bytes | MIME declaration is not proof of file content; broader malformed response tests remain |
| Operations | Explicit per-definition publication, out-of-band peer credentials, a documented operator rotation/revocation procedure, and private lock slots (2 active conversions per peer, 4 per host) | No key-management UI or handshake; request-rate/body-transfer limits and cross-host quotas remain open |

Controlled provider HTTP integration now covers discovery, selection metadata, signed text and image conversion, validated response, local save, provenance and original-image preservation. Browser selection, production TLS and remaining malformed-response/content-validation gaps still need separate verification.

| Stage | Current implementation | Behavior |
| --- | --- | --- |
| Local catalog | `Converter::definitions()`, `discover()` | Reads `poff/converters`, `converters`, `.converters` in that order; later duplicate IDs win. Ordinary Work capabilities, bundled grains and legacy definitions fill IDs not already found. |
| Compatibility filter | `Converter::matches()` | If MIME is present, MIME matching decides. Otherwise checks kind, literal extension, then MIME inferred from extension. Supports exact MIME and `type/*`. |
| Provider offer | `handleConverterOffers()` | Calls `Converter::offerableFor()`, serializes public metadata and returns protocol `poff-converter/1`. |
| Consumer discovery | `handleRemoteConverters()` | Requires local editor access to the selected source path; posts source MIME/kind/extension to the explicitly supplied `nodeUrl`; validates protocol and filters offers again. |
| Editor selection | `src/includes/viewer/edit/core/config.php`, `src/assets/js/edit/controller.js`, `src/assets/js/edit/panel/inline.js` | Adds compatible remote definitions to the existing converter catalog. The editor labels remote entries with provider identity and stores endpoint/provider converter ID in the selected Work config. |
| Consumer request | `handleConvert()` → `Converter::convert()` → `convertRemote()` | Requires editor access to an in-root source file; checks source MIME and size; reads bytes and posts Base64 source data to the selected provider endpoint. |
| Provider execution | `handleConvertOffered()` → `Converter::convertOffered()` | Resolves a local offered definition, checks offerability, decoded source size, input match and declared output MIME, then runs a local supported engine. It does not install or execute provider code on the consumer. |
| Consumer result validation | `Converter::convertRemote()` | Requires HTTP success, JSON `ok: true`, and output MIME declared by the selected offer; adds consumer-side `generatedBy` provenance. |
| Local storage | `handleSaveConvertedWork()` → `Converter::saveGeneratedWork()` | Requires consumer editor access; validates source path, output MIME/name/body and stores the generated file and metadata beside the source. |

The local consumer's Work Editor also supports preview and bulk conversion paths. Keep those on the existing editor/save logic; do not add a second editor or persistence route.

## Provider discovery

### Request

The consumer derives the catalog endpoint from the provider URL and posts JSON:

```json
{
  "mimeType": "image/tiff",
  "kind": "image",
  "extension": "tif"
}
```

The provider accepts MIME, kind and extension as strings. MIME is lowercased and trimmed. If MIME is present, it has precedence over kind and extension during matching. The operation is not method-restricted by its handler.

### Response

Current successful shape:

```json
{
  "ok": true,
  "route": "converter-offers",
  "protocol": "poff-converter/1",
  "node": {
    "id": "provider-node-id-or-host-fallback",
    "url": "https://provider.example/index.php",
    "endpoint": "https://provider.example/index.php?mcp=1&route=convert-offered"
  },
  "converters": [
    {
      "id": "converter/image-converter",
      "type": "converter",
      "name": "image-converter",
      "label": "Image Converter",
      "description": "...",
      "accepts": ["image/tiff", "image/*"],
      "outputs": ["image/png"],
      "formats": ["png"],
      "defaults": {"format": "png"},
      "ui": {"format": {"type": "select", "options": ["png"]}}
    }
  ]
}
```

The converter serializer intentionally emits descriptive fields only; it omits local folder paths, PHP files and engine implementation details. `node.id` currently comes from the supplied/internal node ID or falls back to the request host; it is not cryptographically authenticated. The consumer currently trusts this returned label for display, but derives the execution endpoint from the URL entered by the editor rather than accepting a provider-supplied execution URL.

Provider publication requires `network.publish: true` in `poff.config.json → work.capabilities.converter` for new Converter Works (`converter.json` for legacy packages) as well as an enabled, locally executable `text-copy`, `trusted-php`, `imagemagick` or `simple-image` engine. A `trusted-php` Work is executable only when the operator has installed its implementation outside the public Node root and activated the stable `(nodeId, workId)` with a matching SHA-256 hash; the Work's PHP files are never loaded or transferred. Provider-supplied `remote-node` engines are not re-published. Disabled definitions are excluded from discovery and execution. The ImageMagick CLI remains disabled for local and provider execution unless the operator sets `POFF_ENABLE_IMAGEMAGICK_CLI=1`; this also applies when the Imagick extension fails. An installed but disabled CLI is not an executable offer. Peer execution requires configured HMAC credentials; see the security section.

Converter folders that have normal `poff.config.json` Work metadata now carry additive `workIdentity: { nodeId, workId }` metadata through local discovery and public offers when Node identity exists. New Converter Works receive a normal Work ID at creation. The legacy `converter/<folder-name>` identifier remains unchanged and continues to be accepted. Bundled grains remain templates, not Works, and are not assigned Work IDs.

The Work Editor now defaults to an empty provider URL and `autoLoadRemote: false`; it queries a provider only after the user changes the URL. A previously selected remote converter retains its provider metadata and remains available for that Work. There is no recursive discovery or central registry lookup in these routes.

### Consumer validation and compatibility

The consumer requires an exact `protocol` value of `poff-converter/1`; otherwise it returns an error. Malformed individual offer entries are skipped. It validates the derived catalog and execution endpoint, builds a remote definition from each offer, then re-applies MIME/kind/extension matching. It does not validate an authenticated stable provider identity, a capability signature, response content length, or every nested metadata field.

Discovery errors are handler JSON objects such as `{ "ok": false, "route": "remote-converters", "error": "..." }`, commonly sent with HTTP 200 by the existing router. Consumers should rely on `ok` and preserve the editor's actionable error text. The protocol handler has no dedicated HTTP status mapping today.

## Conversion request

The consumer starts from `Converter::buildPayload()`. Current fields include:

```json
{
  "source": {
    "name": "photo.tif",
    "path": "photo.tif",
    "mimeType": "image/tiff",
    "extension": "tif",
    "size": 12345,
    "srcUrl": ""
  },
  "converter": {
    "type": "converter",
    "name": "remote-provider-converter",
    "id": "converter/remote-provider-image-converter",
    "quality": "default",
    "format": "png",
    "node": {
      "id": "provider-node-id",
      "baseUrl": "https://provider.example/index.php",
      "endpoint": "https://provider.example/index.php?mcp=1&route=convert-offered",
      "converterId": "converter/image-converter"
    }
  },
  "target": {
    "folder": "",
    "saveAs": "external-photo.png",
    "mode": "new-hidden-work"
  },
  "requestingNode": {"id": "local", "baseUrl": ""}
}
```

Before remote POST, `convert()` reads the source from inside the consumer Node and adds `source.bodyBase64`. This is the source content encoded as Base64. The current source-size maximum is 100 MiB before encoding. The consumer now sends only the source basename in `source.path`, clears `source.srcUrl`, and clears `target.folder`; this keeps the v1 field shape while omitting the consumer's internal relative path and folder. The provider needs only source metadata/bytes and `target.saveAs` for its current execution path. The requesting Node fields remain for compatibility and do not currently contain a generated public URL by default.

`convertRemote()` replaces the selected converter ID/name with the provider's advertised converter ID, sets `converter.node` to `provider`, then POSTs JSON to `convert-offered`. The provider chooses the converter by its local ID, and independently validates input match and output MIME. Quality, format and converter UI options are passed through in `converter`. After a successful response the consumer restores its local source path for the existing editor/save response; that private path is not sent to the provider.

Format tokens may be built-in values or safe custom identifiers. Custom tokens are executable only for operator-installed `trusted-php` Works or remote selections carrying `formatMimeTypes`; their mapped MIME must be in the PageOff output allowlist and in the capability's declared `outputs`. The consumer validates remote output against that mapping before preview/save. Built-in image/text engines still reject format tokens they do not implement.

The `poff-converter/1` JSON request shape remains unchanged. Transport authentication is additive in HTTP headers: the sender signs a canonical JSON digest with HMAC-SHA256; `convert-offered` accepts POST only, checks a five-minute timestamp window, verifies the configured peer signature and records a one-use nonce. No protocol v2 is introduced.

## Conversion response

Current provider success shape:

```json
{
  "ok": true,
  "type": "converted-work",
  "source": {"path": "private-folder/photo.tif", "mimeType": "image/tiff"},
  "output": {
    "name": "external-photo.png",
    "mimeType": "image/png",
    "kind": "image",
    "size": 23456,
    "bodyBase64": "..."
  },
  "generatedBy": {
    "type": "converter",
    "name": "image-converter",
    "id": "converter/image-converter",
    "node": "provider",
    "engine": "imagemagick",
    "quality": "default",
    "format": "png",
    "convertedAt": "..."
  }
}
```

Provider failures use `{ "ok": false, "error": "..." }`; failure categories are not a stable machine-readable enum. The consumer rejects failed HTTP status, oversized HTTP response bodies, malformed JSON, `ok !== true`, and output MIME not in the selected offer. Catalog responses are streamed up to 1 MiB, conversion JSON responses up to 150,000,000 bytes, and downloaded output up to 100 MiB. Inline Base64 and save payloads are bounded to 100 MiB decoded output (with an encoded-length precheck), and the save path rejects declared output sizes above that cap. If `output.size` is present, it must be a non-negative JSON integer equal to the decoded/downloaded byte count. Provenance fields include selected converter, provider node, endpoint, quality, format and consumer timestamp.

Output bytes are returned inline as Base64 in the current path. The consumer save operation permits a fixed list of image/text MIME values and sanitizes the output basename. `new-hidden-work` now fails on any existing target and opens a new file exclusively, preventing source or unrelated file replacement. `replace-generated-work` can replace an existing result only when its sidecar marks it generated from the same source; replacement uses a same-directory temporary file and atomic rename, preserving target permissions and refusing symlink/read-only targets. A not-yet-existing generated result still uses exclusive creation. `temporary-preview-only` is rejected by the save route; the editor continues to handle preview without a save call. `replace-source-file` remains a separate explicit text-like branch requiring the source basename and uses the atomic replacement path. Successful generated output is stored beside the source with `.works/<filename>.config.json`, folder tree metadata, `generatedBy` and a `converted-from` relation.

## Authentication, permissions and network boundary

| Operation | Permission | Network behavior |
| --- | --- | --- |
| `converter-offers` | Public discovery; each definition requires `network.publish: true` and an available local engine | Returns only opted-in, locally executable offers. No caller identity is required to read this public catalog. |
| `remote-converters` | Local editor access to the selected Work | Outbound POST to editor-supplied provider URL; 20-second timeout, redirects disabled, catalog response capped at 1 MiB. |
| `convert` | Local editor access and in-root physical source check | PHP execution limit is set and verified at 30 seconds; outbound POST to selected offer endpoint has its own 30-second timeout, redirects disabled, JSON response capped at 150,000,000 bytes. |
| `convert-offered` | Trusted peer only | Request JSON is capped at 150,000,000 bytes before parsing. Requires HMAC-SHA256 signature, a trusted peer ID, a timestamp within ±300 seconds, a 128-bit nonce, and a nonce not used in the last ten minutes. Execution requires the converter's explicit network publication opt-in and a verified 30-second PHP execution limit. Decoded input and output are capped at 100 MiB. |
| `save-converted-work` | Local editor access and source-in-root check | May GET `downloadUrl` returned by a converter; redirects disabled, 30-second timeout, download capped at 100 MiB. Current main remote path uses inline Base64. |

`Converter::httpRequestPinned()` is the outbound transport for catalog POSTs, conversion POSTs and download GETs. It resolves A and AAAA records, rejects the hostname if any answer is private or reserved, then pins the first accepted answer with cURL `CURLOPT_RESOLVE`. cURL keeps the original hostname for HTTP Host, TLS SNI and certificate verification; proxy use and redirects are disabled. If cURL is unavailable, hostname requests fail closed. Direct IP URLs can use the bounded PHP stream fallback with TLS peer verification. `POFF_ALLOW_PRIVATE_CONVERTER_HOSTS=1` is a development-only escape hatch for local tests. Endpoint validation rejects URL credentials/fragments and unsupported schemes. Discovery permits HTTP for compatibility; remote conversion requires HTTPS except for the built-in trusted local converter endpoints. Response size caps apply while reading, before parsing or saving.

The bundled direct `converter.php` grains (remote image, remote text and text editor) use the same `PoffConverterPeerAuth` HMAC and replay helper as `convert-offered`. Direct HTTP execution rejects unsigned requests with 401, bounds JSON input before decoding, and uses the same out-of-band `POFF_CONVERTER_TRUSTED_PEERS` credentials and replay file. Each grain sets and verifies a 30-second PHP execution limit before reading the request; if the host cannot enforce it, the endpoint returns 503. In addition, the provider operator must explicitly set `POFF_CONVERTER_DIRECT_ENDPOINTS` to a JSON array of enabled IDs, for example `["converter/convert-pageoff-remote-text"]`. The other IDs are `converter/convert-pageoff-remote-image` and `converter/convert-text-editor`. Missing, malformed or non-list configuration disables every direct endpoint; authenticated requests to a disabled endpoint receive 403. Existing direct URLs therefore need this additional operator configuration after updating. The image grain does not fetch `source.srcUrl`, caller URLs or local paths; it requires bounded inline bytes, rejects SVG, and accepts only image bytes whose detected raster MIME matches the declaration. HEIC/HEIF/AVIF use matching ISO-BMFF brands when PHP cannot identify the image MIME. It uses a private temporary directory and sets ImageMagick resource limits. The shared local/offered ImageMagick engines apply the same MIME/header checks. Authenticated execution is capped at two active requests per peer and four per host. Each direct grain reads at most 150,000,001 bytes before authentication, so the per-request body is capped at 150 MB; PageOff does not itself limit concurrent pre-auth connections, aggregate ingress, or request rate. Header detection is not full image decoding.

Provider-supplied converter PHP/JS is never installed or evaluated by the consumer; local ImageMagick/text conversion runs on the provider itself. Public discovery does not grant execution permission. Existing definitions are unpublished unless their Work capability metadata (or legacy `converter.json`) contains:

```json
{
  "network": { "publish": true }
}
```

Operator-installed `trusted-php` implementations also run only on the Node that owns the Work, including when invoked through a signed `convert-offered` request. Their registry is configured through `POFF_CONVERTER_TRUSTED_IMPLEMENTATIONS`, keyed by `<nodeId>:<workId>` with an absolute private `path` and its SHA-256. The Work metadata's `execution.file` must match the private filename. PageOff rejects paths inside the public Node root, checks the hash, reads the file once and evaluates only those verified bytes. Each implementation returns a callable accepting source/options and returning output bytes plus MIME; PageOff enforces the format's MIME contract and 100 MiB result cap. See `converter-architecture.md` for the configuration example and return shape. Changing the implementation requires an operator hash update.

The provider configures `POFF_CONVERTER_TRUSTED_PEERS` as a JSON object mapping peer IDs to shared secrets of at least 32 bytes, for example `{"consumer-node":"<random-secret>"}`. The consumer configures `POFF_CONVERTER_PEER_CREDENTIALS` as a JSON object keyed by provider Node ID, with its local peer ID, provider origin and the same secret, for example `{"provider-node":{"peerId":"consumer-node","origin":"https://provider.example","secret":"<random-secret>"}}`. PageOff matches both the catalog Node ID and the request origin to this entry, so an arbitrary catalog cannot borrow another peer's key by claiming its Node ID. The operator provisions both sides out of band; PageOff does not transmit or expose the secret. Generate secrets with a cryptographically secure random generator and use HTTPS for remote conversion.

Signature headers are `X-Poff-Node-Id`, `X-Poff-Timestamp`, `X-Poff-Nonce`, and `X-Poff-Signature`. The signature is HMAC-SHA256 over the UTF-8 string `poff-converter/1\nPOST\nconvert-offered\n{timestamp}\n{nonce}\n{sha256(canonical-json)}`. Canonical JSON is `json_encode(payload, JSON_UNESCAPED_SLASHES)`. The receiver uses constant-time comparison and a locked replay file in a private temporary directory; `POFF_CONVERTER_REPLAY_FILE` may point to an operator-managed persistent file. Missing credentials fail closed. Remote conversion requires HTTPS, except for the built-in trusted local converter PHP endpoints. `POFF_ALLOW_PRIVATE_CONVERTER_HOSTS=1` remains intended only for local development endpoint validation and does not disable the HTTPS requirement. `poff-converter/1` JSON payload shapes and route names remain unchanged; authentication is additive HTTP metadata.

Remaining limitations: peer-key overlap/revocation is operator-managed through the procedure below; there is no key-management UI or handshake. Ingress rate limit, aggregate transfer limit, and cross-host quota also remain open; each request still has its own bounded body size, and catalog reads are public by design. Local lock slots do not cover deployments whose requests execute on different hosts. The transport pins one validated address per request, so other public addresses from the same DNS answer are not retried if that address is unavailable. Authentication protects execution from untrusted callers; endpoint allowlisting remains an operator-level policy for trusted providers.

### Operator procedure: rotating a peer key

The current implementation has one secret per trusted peer ID. To overlap old and new credentials, use a new peer ID; there is no multi-key lookup for one ID.

1. Generate a new random secret of at least 32 bytes using a cryptographically secure generator. Use a distinct secret for every peer ID; the provider rejects a credential map that assigns the same secret to multiple peer IDs. Transfer it over the operator's trusted channel; never put it into Converter definitions, URLs, logs or public Node metadata.
2. Add the new peer ID and secret to the provider's `POFF_CONVERTER_TRUSTED_PEERS` while retaining the old peer entry. Apply the environment change to every provider process serving the endpoint.
3. Update the consumer's entry for that provider in `POFF_CONVERTER_PEER_CREDENTIALS` to the new peer ID and secret, keeping the verified provider origin. Apply it to every consumer process. Test a small authorized conversion with controlled non-private input.
4. After all consumers have switched and in-flight requests have finished, remove the old peer ID from every provider process. Do not retain an old key merely to accommodate the five-minute signature window: removing it revokes new authentication immediately on updated processes.
5. If a key is compromised, revoke it first. Availability may be interrupted until replacement credentials are installed. No handshake or automatic peer enrollment is implemented.

A regression authenticates the old peer, accepts a distinct replacement peer during overlap, rejects the old peer after its provider entry is removed, and rejects the replacement after its entry is removed. It exercises configuration changes in one PHP process; applying environment updates consistently across every serving process remains an operator/deployment responsibility.

### Operator procedure: replay storage and resource limits

Without an override, replay state lives in `<sys_get_temp_dir()>/pageoff-converter-replay-<hostname-hash>/nonces.json`; the directory is checked as private, and accepting processes on that host serialize updates with `flock`. The file is capped at 2 MiB and 5,000 active nonce records; capacity exhaustion fails closed. This default is host-local and provides no cross-host replay protection. For multiple accepting hosts, set `POFF_CONVERTER_REPLAY_FILE` to one private, persistent file outside public content, writable only by the PHP service account, with a private containing directory. All accepting processes must share the same file and honor its locks. Network-filesystem/cross-host lock semantics are unverified, so this setting alone does not establish distributed replay safety. Do not clear or rotate away the store while signed requests can still be fresh. Maintain synchronized clocks; requests outside the ±300-second window are rejected. Nonces are retained for ten minutes after acceptance because a request first accepted with a timestamp five minutes ahead can remain valid for ten minutes in total.

A controlled regression starts two independent PHP CLI workers together against one replay file with the same peer ID and nonce; exactly one accepts the nonce. This verifies local multi-process file-lock behavior, not lock semantics on a network filesystem or across separate hosts. Production storage and shared-host behavior still require deployment verification.

After HMAC verification, `PoffConverterPeerAuth` holds lock-file slots in a mode-0700 host-local temp directory during execution: at most two concurrent conversions per peer and four per host. These limits apply to `convert-offered` and the three direct PHP grains; process exit releases locks automatically. They begin after PHP has read and authenticated the request, so they do not bound concurrent pre-auth connections, aggregate body transfer, request rate, or work spread across hosts. Direct grains cap each body at 150 MB; `convert-offered` caps it at the same size. Operators still need ingress rate/aggregate-body limits and suitable process isolation. Trusting a peer authorizes that peer to invoke its published converters repeatedly; an ingress header alone is not proof of identity before PageOff verifies HMAC.

## Single-file and runtime packaging

- `viewer.php` and `src/mcp/server.php` invoke the shared source dispatcher, which explicitly includes the handlers and constructs typed route arguments. The standalone adapter computes default info without persisting `poff.config.toon`; other handlers retain their scoped side effects. Do not run it against real Node data as a test entrypoint.
- `build/build.php` embeds that same dispatcher and handler source into the single-file artifact. Static routing tests and the 63-case inert-handler characterization probe verify wiring and intentional adapter differences; declaration-only composition verifies PHP imports/literals. These checks do not establish full compiled-request equivalence.
- `src/mcp/http-server.php` is a separate optional Streamable-MCP transport and does not expose these converter-network JSON routes as MCP tools. Remote conversion must continue to work without that transport.
- Converter JSON/PHP/template/style grains are runtime sidecars mirrored by `FileCopier`; they are not all compiled into the single PHP file. Builder inclusion and sidecar copy must be tested independently.

## Known gaps and prioritized repair backlog

1. **P0 Endpoint policy — implemented:** validate every A/AAAA answer, reject private/reserved destinations, pin the selected address to each outbound connection, reject URL credentials/fragments, restrict schemes, disable redirects/proxies and retain controlled local test support. Keep tests for mixed public/private answers and a hostname pinned to a deterministic local test server.
2. **P1 Payload/privacy — implemented:** inline requests omit consumer-relative paths, source URL and destination folder; network reads, serialized requests, HTTP responses and decoded/saved results have byte limits. Persistence rejects malformed or mismatched declared sizes before writing, and malformed remote outputs are rejected before preview. Deterministic boundary regressions verify the outbound JSON encoder accepts an exact limit and rejects an over-limit payload, and local/offered/direct execution fails closed when PHP cannot enforce its timeout.
3. **P1 Peer operations — documented with remaining limits:** peer-key rotation and persistent replay storage procedures are documented. There is no handshake UI or distributed per-peer rate/compute quota; keys remain provisioned out of band and operators must apply ingress limits or restrict network reachability.
4. **P1 Work Editor — implemented:** the provider URL defaults empty and auto-load is disabled by default, so opening an ordinary Work does not query a remote catalog. Changing the URL explicitly loads offers; `autoLoadRemote` is an opt-in. `tests/edit-panel-inline.test.js` verifies no default call, URL-change loading and opt-in loading. The full editor journey is not covered by a real browser integration test.
5. **P1 Persistence:** save-mode collision rules, preview rejection and declared output-size equality are covered. Size may be omitted; if provided, it must be a non-negative JSON integer equal to decoded/downloaded byte length. Add broader write-failure coverage.
6. **P1 Compatibility tests:** mocked discovery → selected offer → remote result → local generated-work save is now covered as one flow; signed sender, provider auth, replay/expiry, DNS pinning and persistence also have focused regressions. A local PHP HTTP provider now exercises discovery and signed execution through the normal bounded transport, then local save and provenance. It uses the development-only private-host flag and trusted local endpoint path; production HTTPS and browser UI are not covered. No live public endpoint is used in tests.
7. **P2 Docs/build:** architecture, workplan, routing and extension baselines are updated. Keep JSON API routing in source and Builder; no production `npm run build` without separate authorization.

## Test evidence and limits

Existing deterministic tests live mainly in `tests/mcp.create.test.js`, `tests/edit-auth-menu.test.js`, `tests/edit-panel-inline.test.js`, `tests/converter-preview.test.js`, `tests/php_converter_routes.php`, and `tests/mcp.routing-contract.test.js`. They cover catalog discovery, matching, provider execution using HTTP mocks, generated result metadata, remote selection UI, preview behavior and source/Builder route names. At the 27 November 2026 review, the MCP suite passed 265/265 tests; the inline editor suite passed 23/23; the preview suite passed 1/1; and routing contract tests passed 3/3. No live production endpoint is a valid regression fixture.


## Consolidation update — 29 November 2026

Local and signed offered requests now share `Converter::executeOwnerOperation()` for explicit owner engines, using the same text/image functions and existing private trusted-PHP executor. Peer admission, publication, source bytes and provenance remain boundary-specific; `remote-node` remains outbound transport, and unknown owner engines fail closed. The JSON shape and `poff-converter/1` version remain unchanged.

Known raster dimensions are capped at 40,000,000 pixels and 32,768 per edge before expensive decode where PHP can report them; shared policy covers local/offered/direct images and supported result validation. Unknown ISO-BMFF dimensions and native decoder behavior still require host policy. Imagick now selects frame zero on read like the CLI; the extension runtime remains unverified. Local editor conversions share host slots (2 per Node, 4 host/account including peer work); pre-auth ingress, queued requests and cross-host quotas remain operator concerns.

Normal Work copies receive new identity and reset publication; legacy definition copies also reset publication. Work copy does not carry known operator Auth/ENV/Node state or private implementation activation. Moves keep stable references and registry binding. The controlled two-root HTTP test now uses normal text/image/trusted Work metadata, covers moved identity, preview/save/replacement, wrong credentials/stale references, and verifies no consumer PHP/private catalog leakage. It uses a local test route shape and does not prove production HTTPS or actual Apache routing through the single-file artifact.

New offers should point at the owning Node's HTTPS `index.php?mcp=1&route=convert-offered`. Managed Apache denies legacy non-root `converter.php` URLs, including the image-grain path tested in a disposable installation. Migrate legacy clients to an operator-enabled owner Work/JSON route; do not add a PHP allow rule or assume enabling `POFF_CONVERTER_DIRECT_ENDPOINTS` overrides webserver denial. Direct grains retain HMAC/replay/POST/enablement/time/slot guards for separately configured legacy deployments. Operator setup and residual isolation gates are in converter-architecture.md.

Five-loop verification checkpoint: required MCP suite 340/340, focused related suites 35/35, changed PHP lint 8/8 and diff check passed. This is controlled source/test evidence; no deployed Node, normal distribution build or production TLS was tested/changed. This historical checkpoint preceded the user-resumed discovery slice below; direct-adapter/runtime gates remain in converter-architecture.md.


User-resumed verification: dedicated/bundled catalogs stream a maximum of 5,000 entries before adapting sorted definitions. Work identity enumeration is bounded to 5,000 raw entries total/per directory, depth 24, 8 MiB per config and 32 MiB aggregate metadata; parsed metadata is reused only within that enumeration. Length-limit failures return structured HTTP 413 through viewer, standalone and Builder adapters, without a partial catalog. Disposable regression coverage includes standalone rejection without config/identity writes and freshness after moves/visibility changes. No protocol version or request/response shape changed.

The HTTP provider fixture now also registers an operator-private image callable, in addition to private text. Local and signed remote invocation return identical PNG bytes from TIFF, and local generated metadata records the selected private image Work identity. Private paths/hashes remain absent from offers and PHP stays on the provider. This is controlled localhost source-handler evidence, not native Imagick, production TLS or OS sandbox verification.


Resumed final source evidence: MCP **340/340**, focused related suites **43/43 across 11 suites**, consolidation-touched PHP lint **11/11**, and clean diff check after restoring test fixtures. Source consolidation meets the Recipe acceptance with documented runtime/release gates retained. These counts do not imply production HTTPS, single-file artifact equivalence, full editor-browser verification or OS isolation.


## Architecture simplification contract

Three JSON entrypoints share src/mcp/dispatcher.php with unchanged poff-converter/1 and intentional adapter info/context differences. The canonical catalog retains separate stable Works when legacy IDs/names collide; legacy definitions() keeps its associative compatibility view. Offers remain a public filtered projection, not execution authority. Per-operation search/metadata/identity checks share bounds and do not persist an index or initialize identities. Malformed/wrong-node offers are ignored; ambiguous provider pairs and an explicit expected-Node mismatch fail discovery. Stable execution requires matching returned owning Work provenance; absent/different identity fails before preview/save. Legacy clients omitting the pair remain compatible.

Local/offered owners and retained guarded grains reuse image-operation.php/text-operation.php; historical text document styles and direct image alpha/dimension behavior have byte-parity tests. New instances of the historical templates are ordinary unpublished local image/text Works, with no executable PHP or default provider. Draft payload scripts preserve selected provider/identity and only contribute content/options. Direct PHP adapters cannot resolve Work pairs and return actionable JSON migration errors for supplied pairs; old signed/explicitly enabled ID-only clients retain their flow. Managed Apache continues to deny their URLs. See architecture-simplification.md for setup, no-write dry-run, idempotent field migration, rollback and release gates. No recursive remote discovery, transparent proxy, new protocol or credential coupling was introduced.
