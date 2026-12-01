# Converter Architecture

Current runtime evidence (30 November 2026): [compiled-runtime-verification.md](compiled-runtime-verification.md) records production/development candidate builds, 72 compiled HTTP checks each and the headed production browser journey. Earlier statements below about missing compiled/browser evidence describe the preceding checkpoint; production/Nginx/native decoder/OS-isolation gates remain.

Audit status: source tree on branch `dev`, checked 29 November 2026. This document records implemented behavior separately from remaining architecture work. Converter IDs, `poff-converter/1`, JSON Node API routes, filesystem packages and the single-file build remain compatibility contracts.

## Current source authority

The Architecture Simplification pass is documented in [architecture-simplification.md](architecture-simplification.md), including current call graph, ten facade modules, identity-safe catalogs/editor/templates/results, shared grain operations and operator-reviewed idempotent migration. New installations of the three historical grains are ordinary unpublished local owner Works without hostname/direct-PHP dependencies. Existing explicit legacy configuration and guarded entrypoints remain compatibility boundaries; uninstalled remote templates show setup state. The source/Builder JSON switch now lives once in src/mcp/dispatcher.php; info/context differences remain. Explicit Work identity is never accepted by fixed-name direct endpoints; use signed root JSON execution. Historical checkpoints and budget notes below do not govern current AUTO behavior.

## Historical Phase 1 audit matrix

This table records the pre-simplification checkpoint. The current implemented contract and verification are in [architecture-simplification.md](architecture-simplification.md); partial discovery, separate grain transforms and duplicated JSON dispatch described in this historical section have since been consolidated.

| Area | Status | Current evidence and limit |
| --- | --- | --- |
| Converter as normal Work | IMPLEMENTED WITH LIMITS | `create-converter` creates a visible `converters/<name>` Work with normal `poff.config.json`, `work.type=converter`, stable Work ID, `work.capabilities.converter` capability metadata and `.layout`. Normal Work navigation, rendering, metadata and layout editing apply. Capability discovery adapts these Works into the existing converter catalog. |
| Stable identity | IMPLEMENTED WITH LIMITS | New Converter Work folders get normal Work IDs; catalogs/offers and editor selection carry `workIdentity: {nodeId, workId}` when Node identity exists. Requests carrying the pair resolve exactly one owner definition by identity and fail closed on stale/ambiguous references. New Work capability metadata stores additive `stableId`, preserving its legacy-compatible `converter/<name>` ID across folder moves. Old packages without `stableId` still derive the ID from folder name. |
| Discovery and navigation | PARTIAL | Local discovery adapts definitions from `poff/converters`, `converters`, `.converters`, ordinary Work folders, bundled grains and legacy definitions. Ordinary Work enumeration now uses `PoffConfig::findWorkLocations()`, the same Work-location source used by stable-ID resolution, with its directory exclusions and visibility rules; dedicated converter folders retain ID precedence. A visible converter folder navigates as a folder Work. The capability catalog remains a filtered editor request over those Works. |
| Metadata, resources and layout | IMPLEMENTED WITH LIMITS | New Converter Works store accepted/output MIME types, engine, defaults, UI and optional network publication under `poff.config.json` → `work.capabilities.converter`; resources and `.layout` stay in the same Work folder. Existing `converter.json` packages remain a read-compatible adapter and can still render as Works. Bundled grains stay separate sidecar templates. |
| Local execution | IMPLEMENTED WITH LIMITS | Local and offered adapters share `executeOwnerOperation()` for explicit built-in text/image and operator-private `trusted-php` implementations. `remote-node` remains outbound transport; unknown owner engines fail closed. Work-directory PHP is never activated by metadata. Guarded legacy grain handlers remain separate; native decoder/OS isolation and custom option schemas retain documented limits. |
| Remote offers and execution | IMPLEMENTED WITH LIMITS | `converter-offers`, `remote-converters` and `convert-offered` exist in Viewer, standalone JSON router and Builder. Offers require `network.publish: true`; execution requires signed trusted peer, timestamp and replay protection. Discovery is one-Node-at-a-time and does not authorize execution by itself. |
| Node-to-Node image workflow | IMPLEMENTED WITH LIMITS | Consumer reads source bytes locally, sends bounded inline Base64 to one configured provider; provider returns output; consumer validates declared MIME/size and saves a generated Work. Controlled HTTP integration covers signed image discovery/execution, local save and original-image preservation as well as text. An unreachable-provider regression confirms failure returns without output or source modification. Production TLS and browser flow remain unverified. |
| Generated Works and source preservation | IMPLEMENTED WITH LIMITS | Existing save path creates local output metadata and provenance. New output uses exclusive creation; replacement is restricted to a generated result linked to the same source and uses a same-directory atomic rename that preserves file permissions. Explicit text-like source replacement uses the same atomic write. Original source remains intact on the standard save path. |
| Work Editor | IMPLEMENTED WITH LIMITS | Existing inline Work Editor selects local/remote capability, edits options, runs conversion and saves/refreshes result. Format choices reflect the capability's advertised formats even when older UI defaults are stale, including custom `pageofftext` mapped to `text/plain`; explicit `source` remains a compatibility option. Converter Works expose typed controls for engine, MIME types, formats, defaults, private implementation identifier and publication; advanced capability data remains normal Work metadata. Prompt/Chat editor shares the existing shell. A unit test covers empty default provider, explicit URL-change loading and opt-in auto-load; the full browser workflow remains unverified. |
| Execution trust boundary | IMPLEMENTED WITH LIMITS | Network offers and execution use opt-in plus HMAC peer checks. `convert` and `convert-offered` verify a 30-second PHP execution limit; direct PHP grains enforce the same limit before request parsing and fail closed with 503 if unavailable. Standalone PHP grains require signed peer headers and bounded request sizes; image conversion accepts inline bytes only. The direct text grain allowlists font sizes before inserting them into generated CSS, preventing caller-supplied CSS declarations. Trusted PHP Works require a server-operator registry entry keyed by stable `nodeId:workId`, an absolute implementation path outside the public Node root, and a matching SHA-256 hash. Runtime evaluates the same verified code bytes. Work folder PHP is never auto-executed or transferred. |
| Resource and network safety | PARTIAL | Source/request/result limits, redirect rejection, DNS A/AAAA validation and address pinning protect the shared remote protocol. ImageMagick paths reject SVG and require recognized image-header MIME matches; HEIC/HEIF/AVIF require matching ISO-BMFF brands. Output image headers are checked. Authenticated peer execution is capped at two active conversions per peer and four per host; ingress rate/body-transfer limits and cross-host quotas remain open. The Imagick extension path has not been exercised in the current test environment. Header checks are not full decoding; production TLS/browser validation remains open. |
| Build and sidecars | IMPLEMENTED WITH LIMITS | `build/build.php` includes Converter/Core/routes and mirrors converter grains as sidecars. Build route registration and grain mirror have tests. A production build was not run; generated output must remain untouched without explicit rebuild request. |

## Verified execution path: Work Editor to generated resource

1. Work Editor opens a file/folder Work and loads the inline converter fields through the existing edit configuration.
2. `src/assets/js/edit/controller/panel-actions.js` requests `converters` for local capabilities. For a remote provider, the editor sends the explicit Node URL to `remote-converters`; it does not recursively discover Nodes.
3. `src/mcp/routes/converters.php` or `converter-network.php` checks editor access. `Converter` adapts matching normal `work.type=converter` Works from `poff.config.json → work.capabilities.converter`; Worktype defaults fill omissions, and legacy `converter.json`, bundled grains and static definitions remain compatible. Remote discovery returns only public capability fields and filters offers by source type. An offered Work identity must be complete and match the catalog Node ID; legacy offers can omit it. This consistency check does not independently authenticate the catalog's claimed Node identity.
4. The editor builds a conversion payload containing the selected converter, optional stable Work identity, source metadata and save mode. Switching converters does not carry the previous selection's identity or provider. `convert` resolves a supplied Work identity exactly at its owner; identity-only and stale references fail closed. Requests without identity retain legacy converter-ID resolution. The handler checks source location/size, accepted input MIME, requested format and declared output MIME. `source` remains a compatibility option and is subject to the output MIME allowlist.
5. Local execution stays in the current Node. Built-in text/image engines remain available, and an operator-installed `trusted-php` implementation uses the same Work capability metadata. For remote execution, the consumer reads bounded source bytes from its own nonempty in-root file, replacing any caller-supplied source bytes, removes private source path/URL and destination folder, signs the request with the configured provider peer key and sends it to the selected endpoint. Editor draft content remains a separate explicit input for text conversion.
6. The provider authenticates peer ID, timestamp, nonce and HMAC. For `convert-offered`, it also checks explicit publication, stable Work identity when supplied, source bytes/type and output type before running its own local engine. Local, outbound remote, offered and direct image paths require a recognized raster header whose detected MIME matches the declaration. HEIC/HEIF/AVIF use a matching ISO-BMFF brand check when PHP cannot report an image MIME. SVG is rejected before ImageMagick. These checks identify a format but do not fully decode or validate the image. Bundled direct PHP endpoints use the same HMAC/replay helper, require explicit operator enablement in `POFF_CONVERTER_DIRECT_ENDPOINTS`, fail closed when unsigned and reject unsupported output formats.
7. ImageMagick engines on local and offered execution paths detect and reject SVG content, including payloads mislabeled with another image MIME, so embedded references cannot trigger server-side fetches. All image MIME declarations must match a recognized raster header; HEIC/HEIF/AVIF require matching ISO-BMFF brands. Consumer checks HTTP response bounds, JSON success, allowed output MIME matching the selected format, inline Base64 and its declared size before returning the result. PNG, JPEG and WebP results from local, trusted PHP and offered execution, as well as inline remote responses, must have a matching image header. Legacy download URLs are checked for an allowed endpoint and validated again when fetched for saving; downloaded image headers are checked before writing. Header detection is not full content validation. The original source path is restored only in the local response object.
8. Preview-only mode shows inline PNG, JPEG, WebP, HTML or text results in the editor without saving; HTML is displayed in a sandboxed iframe with a policy blocking scripts and external resources. A real browser harness checked visible HTML and blocked an external image and script; the full editor journey remains unverified. Download-only responses cannot be previewed. Preview-only mode acts on the selected file even when bulk conversion is checked. Otherwise, `save-converted-work` writes the result in the consumer's Work folder, attaches generated provenance and a `converted-from` relation, and updates tree metadata. Provenance carries the selected Converter Work's `(nodeId, workId)` when available, alongside its legacy ID and current address. The provider cannot write to the consumer filesystem; the regular save path preserves the source.

Primary evidence: `src/assets/js/edit/controller/panel-actions.js`, `src/mcp/routes/converters.php`, `src/mcp/routes/converter-network.php`, `src/mcp/routes/convert.php`, `src/includes/Converter.php`, and `tests/mcp.create.test.js` including controlled local PHP HTTP provider tests for text, image, and unavailable-provider failure.

## Identity and compatibility adapter

The existing public-compatible converter identifier remains `converter/<normalized-name>`. Normal PageOff Work identity is already `nodeId + workId`, where the Work ID is stored in folder/file config and the Node ID is stored at Node root. New Converter Works now use that Work ID and expose its pair additively when the Node has a persisted identity. Their `work.capabilities.converter.stableId` preserves the original `converter/<name>` ID across moves. Older packages without `stableId` continue deriving their ID from the folder name, preserving existing discovery behavior. Copying a Converter Work gives it a new Work ID and derives a distinct `stableId` from its converter name and new Work ID; the source Work retains its existing ID. When a capability request supplies `workIdentity`, the owner resolves exactly one local definition by that pair; stale or ambiguous identity fails closed instead of falling back to a possibly reused converter ID. Legacy requests without the pair continue resolving by converter ID. This identity does not provide automatic address discovery.

New Converter Works store capability data directly in normal Work metadata at `work.capabilities.converter`; they do not need a `converter.json`. Discovery enumerates normal Works through `PoffConfig::findWorkLocations()`, also used by stable-ID resolution, then adapts eligible folder Works to the existing capability shape. This keeps one Work-location model without creating a second registry. Identity-based execution also consults the existing Work resolver, so a moved Work can still be invoked by its identity. Duplicate resolved Work IDs fail closed. Old folder packages with `converter.json` are read as a compatibility adapter, with explicit `work.capabilities.converter` fields taking precedence. If an override supplies outputs without formats, supported formats are derived from those outputs instead of inheriting unrelated defaults. Bundled converter grains are templates/sidecars, not ordinary Works. They must not receive invented Work IDs until installed into a node Work folder. A runtime package folder must not become executable merely because it contains `converter.php`; trusted implementations require an explicit server-operator installation/activation record.

Format names are normalized safe tokens. Built-in image and text engines accept only formats they implement. Operator-installed `trusted-php` and selected remote capabilities may define additional format tokens when `formatMimeTypes` maps each token to an allowed output MIME also declared in `outputs`; saved filenames retain that token as their extension and generated Work metadata records the mapped MIME. Unsupported MIME mappings fail closed.

### Operator-installed PHP implementations

A new Converter Work declares its engine contract in `poff.config.json` under `work.capabilities.converter`, for example:

```json
{
  "work": {
    "type": "converter",
    "capabilities": {
      "converter": {
        "engine": "trusted-php",
        "execution": { "file": "convert-text.php" },
        "formats": ["txt"],
        "formatMimeTypes": { "txt": "text/plain" }
      }
    }
  }
}
```

The named file is an operator-selected implementation identifier; it is not loaded from the Work folder. Converter definitions expose only whether the trusted executable is available, not its private path. The node operator installs the implementation outside the public Node root and configures `POFF_CONVERTER_TRUSTED_IMPLEMENTATIONS` as JSON keyed by the Work's stable node and Work IDs:

```json
{
  "<nodeId>:<workId>": {
    "path": "/private/pageoff-converters/convert-text.php",
    "sha256": "<64 lowercase hex characters>"
  }
}
```

The private PHP file must return a callable accepting the source bytes and selected conversion options and returning output bytes plus an output MIME type. A disabled capability cannot execute even when its implementation is installed. The engine verifies the registry hash before use and again against the exact bytes it evaluates; output MIME must match the selected format mapping and the Work's allowlist, with output capped at 100 MiB. Public offers and editor selection carry `formatMimeTypes` so the consumer validates the same mapping for remote execution. It applies PHP's 30-second execution limit, failing closed if the limit cannot be set; host PHP settings and system-call accounting still constrain the exact wall-clock behavior. The same local engine runs on a provider after its signed `convert-offered` request. Capability publication remains separately controlled by `network.publish`. Changes to the installed file require an operator hash update.

## Remaining runtime verification and broader follow-ups

- Extend stable local identity resolution into broader Work references and address reconnection; converter execution itself now accepts `(nodeId, workId)` additively while keeping old IDs and `poff-converter/1` working.
- Verify the complete Work Editor workflow in a real browser against the watch runtime; automated tests cover custom format selection, selection metadata and capability form persistence but not the full preview/save journey. The current MAMP tree exposes Converter templates but has no installed Converter Work/input fixture, and edit mode requires the owner's password.
- Extend content validation beyond the supported image header checks and evaluate safe handling of other formats.
- Keep architecture docs and protocol docs aligned with executable evidence; do not claim production TLS, quota controls or full browser workflow without tests.


## Security Boundary Closure update — 28 November 2026

Generated metadata now updates under the shared file-Work transaction rather than blindly replacing the sidecar. New generated Works retain the `external` template; regeneration preserves existing Work identity/layout and unrelated metadata. A synchronized editor/generated writer regression covers the merge. Output bytes, file sidecar and parent tree are separate operations; failures between them remain a multi-resource consistency gap.

PHP execution limits and the private hash registry provide admission/integrity checks, not OS isolation. Raster header checks and ImageMagick resource limits do not establish a global pixel/frame budget or decoder sandbox. Public-provider pre-auth/aggregate ingress and local editor conversion admission remain deployment/resource work. The exact resource matrix and evaluated external-runner option are in security-architecture.md; trusted PHP from untrusted tenants is blocked pending real OS containment. Converter Work metadata, protocol and owner-side execution model remain unchanged.

## Consolidation evidence — loop 1 of 5, 29 November 2026

Fresh baseline: `npm run test:mcp` 336/336 on the existing dev working tree (HEAD 20a6f96 plus uncommitted source). No build or real Node runtime was used.

| Entry | Actual boundary and owner execution | Consolidation decision |
| --- | --- | --- |
| Local `convert` | Editor route resolves in-root file; `Converter::convert()` resolves identity, format and MIME, then chooses text/image/trusted PHP or outbound remote transport | Extract explicit shared owner dispatch; unknown local engines must not fall through into image conversion. |
| Peer `convert-offered` | Route checks HMAC, replay, publication and slots; `convertOffered()` decodes bounded inline bytes and repeats built-in transformation/response construction | Reuse owner text/image/trusted operation after peer-specific admission; preserve response fields and omit provider filesystem paths. |
| `trusted-php` | Both adapters already call `executeTrustedPhp()` with private operator registry, stable identity and exact code hash | Preserve this mechanism; do not create another implementation loader. |
| Direct PHP grains | Separate image/text/editor handlers with POST/HMAC/replay/body/time/enablement/slot guards | Guarded legacy adapters, not anonymous endpoints. Managed Apache denies these non-root PHP URLs; do not weaken it. New installations should select an owner Work via JSON Node API. |
| Legacy/bundled packages | `converter.json`, hard-coded pageoff.de addresses and static definitions retain existing compatibility behavior | Keep until tested migration; normal Work capability metadata is canonical for new configurations. |
| Copy/move | Copy refreshes Work/converter IDs; move retains Work identity | Check publication inheritance on copies; copying metadata must not copy authority. |

Acceptance for the next slice: equivalent owner text/image/trusted output for local versus offered input; preserve draft/source formats, custom mapped formats and provenance shape; reject unknown engines; reuse existing controlled HTTP image/text/trusted integration. Local/peer admission and source selection remain distinct.

### Loop 2 — shared owner dispatch

`convert()` and `convertOffered()` now call the same explicit `executeOwnerOperation()` for owner-side text/image/trusted PHP. Peer inline bytes use a private temporary input and the existing local text/image functions, with unconditional workspace cleanup. The peer adapter restores only caller source context and provider provenance; private folder paths and local-only response fields are omitted. `remote-node` stays outbound transport and cannot be selected as an owner engine. Unknown owner engines fail closed.

Text draft/source/txt/html equivalence is exercised for a normal capability Work with stable identity; existing local/provider image and trusted-PHP integration regressions remain green. Owner operation normalizes the selected/default format before invoking trusted PHP. Direct legacy grains retain separate guarded handlers; they are not silently routed around the Apache deny policy. Format/MIME and image/text operations are now shared where equivalent; intentional legacy output styles and direct CLI admission policies remain explicit. Arbitrary custom option schemas and OS isolation remain separate requirements.

### Loop 3 — copy is not publication or operator installation

Normal capability copies now reset `network.publish` before writing the destination metadata, then receive new Work/stable converter IDs. The shared identity-copy helper also clears publication. Legacy `converter.json` copies reset publication even without a normal capability descriptor. Original publication remains unchanged. Ordinary Work-copy traversal excludes known operator Auth/ENV/Node identity/address state; explicitly selecting those files returns an error. This is Work copying, not a credential-bearing Node backup operation. Private implementation registry entries stay outside the Work and are never copied; new identity has no inherited execution activation.

The existing recursive copy identity regression now covers canonical and legacy publication plus excluded operator files. Required suite: 338/338 passed; changed PHP lint passed. At this historical checkpoint dedicated-directory `scandir()` and repeated whole-Work enumeration remained cleanup work; the resumed discovery slice below supplies bounds and operation-scoped metadata reuse.

### Loop 4 — bounded raster preflight and local admission

`image-policy.php` supplies one shared known-header budget: at most 40,000,000 pixels and 32,768 pixels on either edge. Local/offered input, direct image input/result and PNG/JPEG/WebP output validation apply it before expensive decoding or persistence where PHP exposes dimensions. Tiny modified PNG headers test the two overflows with external execution disabled; no large decoded fixture is allocated. Exact-limit arithmetic avoids multiplication overflow. ISO-BMFF brands without readable dimensions still rely on decoder/host controls; this is not a universal decoder proof.

Local editor `convert()` now reuses the existing host-wide semaphore, with two active conversions per local Node and four across local/peer execution on the same host/account. Slots cover outbound remote conversion too and release in finally; an independent PHP process is denied while the Node's two slots are held, then succeeds after release. Pre-auth HTTP ingress, queued clients and cross-host quotas remain outside these slots.

Imagick now selects `[0]` at read time like the CLI path, instead of initially decoding all frames and flattening their list. The extension remains unavailable/unverified in this environment; actual Imagick frame/decoder behavior needs that runtime. Shared guard files are included by the Builder and mirrored as sidecars; no application build was run. Required suite 340/340 and focused resource tests pass; changed PHP lint passes.

The isolated runner remains an operator deployment option described in security-architecture.md. No supported, explicitly configured UID/container sandbox exists in this checkout, so no sandbox is implemented or claimed. Untrusted/multi-tenant Converter PHP remains release-blocked. Current trusted-operator-only private registry execution is preserved.


### Loop 5 — ordinary Work HTTP lifecycle and migration evidence

The controlled provider test now installs text, image and trusted-PHP capabilities as ordinary `tools/<name>` Folder Works with stable identity and `.layout`, with no `converter.json`. Two disposable roots discover, sign, convert, preview bytes without output creation, and save locally. It verifies local/remote trusted-PHP output equivalence, TIFF-to-PNG bytes, preserved original, moved image Work identity, generated ID on replacement, collision/preview refusal, wrong credentials and stale identity rejection. Catalogs do not expose the private implementation path/hash or peer secret; the consumer receives no PHP resource. Existing legacy package and direct-guard tests remain.

The HTTP test router deliberately uses the already allowed local test URL shape to exercise signed JSON handlers without TLS; it is not evidence that a production direct grain URL or production HTTPS works. New-owner offers are separately checked to publish `https://owner.example/index.php?mcp=1&route=convert-offered`. Disposable Apache checks explicitly deny the legacy image-grain PHP path. The Node API route is the supported migration path under the managed policy; no PHP exception is added.

### Operator setup using the existing model

1. Create or select a normal Folder Work with a stable Work ID and `work.type=converter`; keep its `.layout` and normal editor/navigation. For text PHP, set capability `engine: trusted-php`, `accepts: [text/plain]`, `outputs: [text/plain]`, `formats: [txt]`, `formatMimeTypes: {txt: text/plain}`, and `execution.file: convert-text.php`. Keep `network.publish` false during setup. This metadata alone does not activate code.
2. As operator, install `/private/pageoff-converters/convert-text.php` outside the public Node root. Keep its containing directory and environment registry out of editor/import/copy reach. The file returns a callable accepting the documented byte/options request and returning `output.body` plus `output.mimeType`, for example:

```php
<?php
return static function (array $request): array {
    return ['output' => [
        'body' => strtoupper($request['source']['body']),
        'mimeType' => 'text/plain',
    ]];
};
```

3. Configure `POFF_CONVERTER_TRUSTED_IMPLEMENTATIONS` with the existing `<nodeId>:<workId>` → absolute `path` and SHA-256 record. Read/hash/file/interface failure disables execution; preserve the private installation across Work moves. A Work copy gets a new identity and no activation/publication authority. Registry updates are operator actions, never AI/Work editing.
4. Explicitly publish the capability only when ready, and provision independent HMAC peer credentials on provider and consumer using remote-converter-protocol.md. Use the provider's HTTPS JSON Node API, not a copied PHP grain URL. Neither public discovery nor a Node ID grants execution permission.
5. On the consumer, select the provider and offered Work identity, convert, inspect the returned preview, then explicitly save a new generated Work or use the existing guarded replacement mode. Original input remains unchanged by default. No automatic browser image proxy is installed.

Legacy `converter.json` and existing hard-coded pageoff.de demo selections remain read-compatible; they do not represent a new provider installation. Existing direct PHP clients require a deliberate migration to an offered owner Work/JSON route. Hosts that intentionally expose direct grains must provide a separately reviewed policy and existing signed/enablement controls; the default managed policy denies them. Do not weaken it for compatibility. No deployed client or existing MAMP Node was modified.

### Remaining bounded continuation

The original five-loop invocation stopped after final verification; the user subsequently resumed it. Dedicated catalog bounds and per-enumeration metadata reuse are implemented in the resumed slice below. Current status: shared text/image transformations and tested metadata migration are implemented; physical guarded direct-entrypoint removal still requires evidence about installed clients. Remaining work: declared option-schema validation where needed; actual Imagick and production TLS/browser evidence; OS-isolated runner/ingress/queue/cross-host policy and multi-resource save rollback. No persistent registry, mandatory Host, framework, database or automatic proxy was added. The original five used loops remain in the historical record.


Final-review note: image header/MIME validation also applies before private trusted-PHP image input is dispatched; a local/offered mismatch test proves the trusted implementation does not waive that validation. Local trusted source-path separator compatibility is retained. The public-offer migration test supplies the required source MIME filter; an omitted filter legitimately returns no matches and is not an execution failure.


Environment evidence: read-only inspection found Docker CLI and a reachable Docker daemon (server 28.0.4), plus macOS sandbox-exec. No operator-selected PHP image, UID/mount/network policy or runner contract/profile is configured or tested. Tool availability alone is not an isolation guarantee; no containers, profiles or production processes were created/changed. Runner implementation remains gated on an explicit testable deployment profile.

Custom callable options remain untrusted input: common format and quality are normalized/allowed, but a private implementation must validate any additional option schema it accepts. The registry permits that implementation, not arbitrary functions/files selected by a client. Generic custom-option schema enforcement remains a bounded follow-up; no new plugin framework was introduced.

### Five-loop verification and continuation checkpoint

Final source checks: `npm run test:mcp` **340/340 passed**; focused resource/preview/editor/API/routing/Apache/metadata/upload/move suites **35/35 passed across 10 suites**; PHP lint **8/8 files changed in this invocation**; `git diff --check` clean. Test-mutated tracked fixtures were restored. HEAD remains `20a6f96` on dev; all consolidation changes remain uncommitted. No npm/distribution build, generated source/page edit, real Node credential/config mutation, commit, push, merge or deployment occurred.

Historical pause: five of five requested loops were used. The user subsequently reactivated the work; the original counter was not reset. The next slice recorded at that pause was: replace dedicated Converter directory `scandir()` with streamed bounded enumeration preserving order/precedence and failing without partial catalogs, then evaluate request-scoped reuse of normal Work enumeration without a persistent registry or stale cross-request cache. Keep direct-grain retirement behind tested client migration. Native Imagick, full authenticated browser flow, production TLS/single-file equivalence, ingress/cross-host limits and an operator-selected isolated runner profile remain unverified/gated. The operator setup above and the existing Work/identity/private-registry model remain the authority.


### User-resumed discovery and private image verification

Dedicated and bundled Converter directories now stream at most 5,000 raw entries, then sort names before adapting any definition, preserving the previous duplicate-ID precedence. Traversing or symlinked dedicated base paths are rejected before enumeration. Work-location enumeration uses the shared 5,000 total/raw per-directory entry, depth-24, 8 MiB per-config and 32 MiB aggregate-config bounds; overflow throws instead of returning an incomplete identity/catalog result. Each enumeration reuses its own parsed metadata for ancestor visibility checks; it does not retain state across operations. Converter identity reuses the metadata already read for that definition's capability. Catalog adaptation and subsequent identity resolution still perform separate bounded operations, not one filesystem transaction or persistent cache.

Viewer, standalone JSON adapter and Builder router return a structured HTTP 413 for these length-limit failures. Disposable tests cover exact dedicated-directory acceptance, collision ordering, overflow without partial results, raw `.works` entries, aggregate metadata bytes, depth, linked/traversing bases, fresh move/visibility observations and standalone 413 without metadata writes. Concurrent filesystem changes and unreadable-directory errors remain separate from the length-limit contract.

The controlled two-Node test now includes an operator-installed private **image** callable as well as the private text callable. Its private image handler delegates to the provider's existing image operation; matching TIFF input produces identical PNG output locally and remotely. It verifies stable selected Work identity, generated provenance, source preservation and catalog omission of private image path/hash. Both handlers remain outside the public Node root and require existing identity/hash registry authorization. This does not implement a sandbox or install foreign PHP on the consumer.

Read-only runtime inspection found no cached `php:8.3-cli-alpine`, `php:8.4-cli-alpine`, `php:8.3-cli` or `php:8.4-cli` image. No image was pulled and no container/profile was changed. An operator-selected, tested UID/mount/network/quota runner profile remains a release gate for untrusted or multi-tenant PHP, alongside the previously documented native-decoder, ingress and deployed-policy checks.


### Resumed source closeout

Final checks after the private image fixture and discovery changes: `npm run test:mcp` **340/340**, focused discovery/resource/preview/editor/API/routing/Apache/metadata/move/upload/build-policy suites **43/43 across 11 suites**, and PHP lint **11/11** consolidation-touched source/test files. `git diff --check` passed; the nine known test-mutated fixtures were restored. No generated or existing Node data was changed, and no build/commit/push/merge/deploy was run.

Recipe acceptance: canonical Work identity/capability and legacy precedence retained; local/offered owner operation shared and unknown engines denied; private text and image implementations remain operator-authorized; the two-root image preview/save/move/replacement flow preserves source and generated provenance; copy does not transfer publication/operator state; existing peer/API/security regressions pass. The requested source consolidation is complete with the runtime/security gates above explicitly retained. Optional direct-grain retirement, custom implementation schemas and operator deployment verification are subsequent work, not claims of shipped isolation or production readiness.
