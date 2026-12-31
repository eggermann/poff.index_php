# Architecture simplification and legacy retirement

Current runtime evidence (30 November 2026): [compiled-runtime-verification.md](compiled-runtime-verification.md) records production/development candidate builds, 72 compiled HTTP checks each and the headed production browser journey. Earlier statements below about missing compiled/browser evidence describe the preceding checkpoint; production/Nginx/native decoder/OS-isolation gates remain.

Working-tree baseline: dev, HEAD20a6f969, 29 November 2026. Previous security/Converter changes are the starting point, not new work. Fresh `npm run test:mcp`: 340/340 passed (34.9s). No distribution build or real Node execution.

## Contract and baseline inventory

Converter Works own identity `(nodeId, workId)`, normal layout/resources and capability metadata. Operators alone authorize private executable PHP. Public discovery, Work copies and metadata editing confer no execution authority. Keep existing facade signatures, legacy IDs, JSON route/wire shapes and `poff-converter/1`.

| Boundary / callers | Baseline implementation | Disposition |
| --- | --- | --- |
| `convert`, `convertOffered` → `executeOwnerOperation` | Shared built-in text/image/private PHP; boundary source/auth differs | Already consolidated; preserve |
| `definitions`, `definition`, `availableFor`, `offerableFor`; editor config and `includes/converters/imagemagick.php` | Legacy associative ID projection, dedicated directories first; ordinary Work projection can lose colliding IDs | Retain public legacy projection; make identity-bearing selection/catalog independent |
| `templatePackage(array|string)`, `buildPayload`; Work/layout callers | Name/ID lookup ignores explicit identity | Confirmed wrong-Work risk; fail closed on supplied identity, forbid remote-to-local template fallback |
| Editor `inline-sections`, `media-config`, controller catalog merge | Option values and comparison use ID; same-ID switch can retain state | Carry stable pair with internal UI key; retain wire ID |
| Viewer / standalone JSON / Builder | Three switches, intentional create/info/style differences | Characterize then embed one source dispatcher; handlers retain authorization |
| Optional `http-server.php` | Separate transport/tools/admission/credentials | Keep optional and unchanged |
| Direct grain handlers | 224 image +166 text +197 editor lines; guarded POST/HMAC/replay/opt-in/time/slots | Reduce transformation duplication; preserve supported adapters and guards |
| `Converter.php` | 3,214 lines, compatible public facade | Extract cohesive traits using existing project convention; compose ordered sources in Builder |

Call graph before: editor catalog/selection → routes → Converter owner operation or remote transport → owning Node → validated bytes → preview/local save. Direct grain handlers form a parallel guarded transformation boundary. Identity lookup and template lookup disagree; three JSON routers repeat argument wiring. Current route/method/auth/body/response/side-effect inventory is in permissions-model.md; routing-baseline.md records adapter differences and must be reconciled against code, particularly old read-side TOON synchronization claims.

## Legacy retirement register (baseline)

| Legacy path/ID/config | Required equivalent and preserved behavior | Compatibility / migration / rollback |
| --- | --- | --- |
| `convert-pageoff-remote-image/converter.php`, same-name legacy ID, bundled remote-node/pageoff.de JSON | Ordinary owner image Work; TIFF/image, PNG/JPEG/WebP, quality, preview/generated output | Managed Apache denies direct URL. Retain guarded direct API while external usage unknown; migrate explicit clients to published owner Work and root JSON `convert-offered`. Roll back client configuration only; never add PHP policy exceptions. |
| `convert-pageoff-remote-text/converter.php`, same-name remote JSON | Owner text capability with JSON/text input, HTML/plain output and typography options | Characterize different HTML/JSON behavior before sharing transformations; retain guard and old stored explicit provider addresses. No auto-publication or provider switching. |
| `convert-text-editor/converter.php`, same-name ID, replace-source default | Owner text/draft capability: source/JSON/HTML/TXT/MD; explicit authenticated source replacement | Preserve UI and source ownership; avoid silently overwriting original. Unknown external direct clients block physical entrypoint removal. |
| `converter.json` mixed with `work.capabilities.converter` | Worktype defaults → legacy → explicit Work capability; outputs override derives formats if formats absent | Read compatibility remains. Explicit dry-run/idempotent migration must keep identity/publication/trust unchanged; no registry edits. |
| Legacy-only static definitions and dedicated package directories | Compatibility projection with historical collision precedence | Do not invent IDs for templates. Preserve legacy lookups; distinct stable Works must not disappear. |

## Initial dependency order (historical plan)

1. Characterize/fix explicit stable template and payload resolution, partial/stale/remote rejection.
2. Canonical bounded Work projection, collision preservation and scan-count/metadata reuse evidence; identity-aware editor round trips and provider state.
3. Characterize grain content/options; migrate new canonical defaults without hostname dependency; share transformations behind guarded adapters.
4. Extract cohesive Converter traits and update ordered Builder inputs with isolated source-contract tests.
5. Shared JSON dispatcher, typed explicit arguments, adapter characterization and negative security tests.
6. Reconcile current docs, migration examples, fresh full/focused/lint/diff checks and memory closeout.

AUTO has no fixed round limit. No token-expiry/MCP aggregate roadmap, database, framework, global registry or automatic image proxy. Production TLS/full browser/native Imagick/compiled runtime/Nginx/OS isolation remain separate release evidence; no unsafe runtime/deployment changes are authorized.


## Implemented source contract and after graph

The source pass now uses this chain: ordinary Work metadata → one bounded Work enumeration/projector → identity-bearing internal catalog → stable UI selection → existing JSON handler → shared owner operation → shared text/image operation or unchanged operator-private callable → validated bytes → explicit preview/save. A remote selection crosses the signed Node API and executes only at its owning Node. Legacy name-based `definitions()`/`discover()` remain compatibility projections, with their old associative shape/precedence. They do not decide a supplied stable reference.

- **Discovery:** `Converter/Discovery.php` projects parsed metadata from `PoffConfig::findWorkLocations()` and reuses operation-local directory/config/Node identity/private-binding checks. One physical Work appears once; distinct same-name/legacy-ID Works remain selectable by pair. Duplicate IDs, including a non-converter Work with the same ID, disable ambiguous capabilities. Legacy-only keys and stable-pair keys are separate internally. No persisted index, global cache, root/file execution scope or read-side identity write. Public offers remain enabled, executable and explicitly published only.
- **Shared budgets:** 5,000 raw entries total/per directory across ordinary/dedicated/bundled adapter reads, depth24, 8 MiB per Work config, 1 MiB per legacy descriptor and 32 MiB aggregate config bytes. Cached directory names prevent counting overlapping adapter scans twice. Limit overflow propagates to structured413, never a partial catalog. The isolated overlap fixture measures1 Work enumeration/5 directory reads/7 config read attempts/1 Node identity read; duplicate private binding validation is once per enumeration. Execution re-verifies private installation/hash independently. These limits are not wall-clock, ingress or OS isolation guarantees.
- **Selection:** `converter-selection.js` gives stable pairs distinct UI values and centralizes both form readers. Wire `id`/`providerConverterId` stay compatible. Stable selections also remain authoritative when old/custom layout payload providers contribute drafts/options: providers cannot replace selected ID/pair/provider, source path or save mode, or mutate the stored selection through shared objects. Legacy ID-only provider behavior stays compatible. Same-ID selection switches clear stale identity/provider/custom state; unavailable selections remain explicit. Local catalog loading is a user action; selected local Work reload uses the trusted edit-context Node root. Preview carries identity presence/node/work and rejects remote-to-local layout fallback, partial/stale/wrong pairs and symlinked layouts. Nested source files resolve against the owning Node. Provider discovery can check an expected Node ID, rejects ambiguous pairs, and never grants trust. Node-address confirmation remains the existing reconnect service; a changed provider address still requires explicit selection and corresponding credential-origin configuration, never automatic trust migration.
- **Result identity:** requests with a stable provider pair require the returned provenance to identify that pair. A missing/different pair fails before preview/save. Legacy clients without a pair retain legacy response compatibility. Fixed-name direct endpoints reject supplied Work identities with an actionable signed-JSON-API migration error; they cannot pretend to resolve a stale pair.
- **Modules:** `Converter.php` is the compatible facade, with ten explicit traits: Discovery, Installation, Definition, Identity, Execution, Remote, Trust, Persistence, Engines/Image and Engines/Text. The pre-extraction104 methods remain in cohesive modules; old public signatures/constants are unchanged and `definitionForSelection` is additive. Facade grew from baseline3,214 lines through identity work to3,268, then became41 lines before shared operation includes. Total code size is not presented as a quality target. The substantive duplication removed is repeated selection assembly, overlapping reads, three router argument switches and parallel CLI/format operations. `SOURCE_DIRECTORY` anchors sidecar lookup to the facade for source/inlined use.
- **JSON dispatch:** one `src/mcp/dispatcher.php` owns19 explicit typed route cases, replacing57 repeated case wirings. Viewer and standalone are thin request/info/error adapters; Builder embeds that same source. The historical pre-extraction comparison covered63 representative route/unknown/info argument/response/status cases; the current adapter contract fixture covers66 route cases. Create override, standalone style/config and three info responses remain intentionally different. Shared method admission also protects the Builder path, which previously lacked the Viewer/standalone guard; this is a documented security correction. Handler authorization, origin checks,32 MiB default body and150 MB signed Converter body remain. Optional Streamable MCP has no new tools/dependency or combined credentials. A source regression guards every Core and JSON route PHP module against direct HTTP globals, response headers/status calls, and output. JSON parsing/response behavior stays in adapters; Streamable MCP passes tool fields directly.
- **Builder literals:** strip only outer PHP delimiters, not literal `<?php`/`?>` used inside trust checks/regexes. Actual transform and ordered declaration composition are tested. Existing isolated bundle/mirror tests remain; full compiled-request runtime parity is a separate gate.

## Retirement register: current disposition

| Item | Current result / reason retained | Migration and rollback |
| --- | --- | --- |
| Three old direct `converter.php` files | RETAINED, guarded compatibility adapters. Public installed usage is unknown. Transformations use shared `image-operation.php` / `text-operation.php`; POST/HMAC/replay/opt-in/time/slot checks remain. Stable-reference requests are rejected rather than name-resolved. | Existing explicit legacy clients without pairs remain supported on deliberately enabled legacy hosts. Managed Apache still denies these URLs. Move clients to published owner Work + HTTPS root `convert-offered`; roll back client/config fields only, never webserver denial or signature requirements. Physical endpoint removal is blocked on external-client inventory. |
| Legacy image behavior | Shared CLI transform; `imageProfile: legacy-remote` retains white alpha flattening and original dimensions at all four quality presets. Normal image defaults retain their existing resize behavior. Direct CLI opt-in policy and canonical `POFF_ENABLE_IMAGEMAGICK_CLI` admission remain distinct caller policies. | Install ordinary image owner Work. PNG/JPEG/WebP byte parity is tested with CLI; native Imagick remains unverified. No automatic provider or new PHP install. |
| Legacy remote-text behavior | `text-copy`, `textProfile: remote-text`; preserves escaped document/plain preamble and allowlisted font sizes. | New canonical metadata; explicit source/editor draft, preview and ordinary save. Golden historical outputs retained. |
| Legacy editor behavior | `text-copy`, `textProfile: editor`; preserves source/JSON/HTML/TXT/MD content and intentional document style, including empty TXT draft. Explicit authorized replacement still uses normal save path. | New canonical metadata and existing layout; draft payload scripts preserve the selected owner/provider instead of constructing direct URLs. No second editor/save path. |
| `mcpEnsureConfig()` helper | RETAINED for compatibility. Current production caller is read-only MCP info (`persist: false`); no in-repository production caller persists through this helper. Its optional persist path read/merges by `treeHash` then atomically replaces a config without the shared `PoffConfig` metadata transaction lock, so concurrent external calls can overwrite a newer snapshot; adding only a write lock would not refresh a tree computed before the lock. The sole in-repository caller passes `persist: false`; external callers remain unknown. Do not change or remove this compatibility helper until its external contract is inventoried. | Do not use `persist: true` for live Node Work config mutation. Any discovered external caller must migrate to `updateFolderConfig()` or another scoped transaction before retirement; external usage remains unknown. |
| Hard-coded grain JSON providers | RETAINED as legacy read adapters for old explicit selections; uninstalled remote template rows are disabled with setup guidance in new catalogs. New owner installations use local built-ins and contain no hostname/endpoint. | No automatic rewrite of existing consumer configurations or switch to another provider. Select the actual published owner pair; preserve old configuration as rollback evidence. |
| `converter.json` | RETAINED; Worktype defaults → legacy definition → Work capability. Defaults/UI merge; outputs without formats derive formats. | Explicit metadata migration below; private registry untouched, no new publication. |

## Operator setup and idempotent migration procedure

New installation: use the existing authenticated `create-converter` operation with `name` equal to `convert-pageoff-remote-image`, `convert-pageoff-remote-text` or `convert-text-editor`. Despite historical template names, this creates an ordinary `converters/<name>` Work: image uses `imagemagick`/`imageProfile: legacy-remote`; text uses `text-copy`/the corresponding `textProfile`. The folder has its own Work ID and `.layout`, no `converter.json` or executable PHP; publication defaults false. Explicit installation initializes a missing owning Node identity through the existing Node identity service; discovery never initializes it and omits the pair until identity exists. Repeating installation preserves identity/metadata. Configure ImageMagick admission if needed. A private callable still requires `engine: trusted-php`, declared MIME map and the existing operator-private identity/SHA-256 registry outside the public Node root; ordinary editing/installing these templates never activates PHP.

For an existing package, this is an **operator-reviewed procedure**, not automatic migration on read:

1. **Dry-run:** use bounded read-only metadata/definition reads. Record current Work ID, effective legacy stable ID, capability, relevant defaults, layout and publication. Prepare candidate JSON outside the live Node and review its diff; do not call ensure/update or change IDs, private registry, peer credentials or webserver policy. A package without normal Work identity requires an explicitly authorized installation/initialization first; never invent identity during catalog reads.
2. **Candidate:** keep existing Work ID and legacy `stableId`/name; replace only `work.capabilities.converter` with the chosen built-in owner capability/profile and accepted/output MIME/formats. Set `remote: {}`, `url: ""` to clear inherited transport hints, and `network.publish: false`. Preserve title, resources, layouts and unrelated fields. Moving from remote transport to an owner implementation must not turn an old ineffective publish flag into new authority. Private callable installation/binding stays a separate operator action.
3. **Idempotence/conflicts:** compare the stored capability with the candidate using read-only APIs; if equal, return unchanged without calling ensure/update. Otherwise apply the reviewed fields through the existing `PoffConfig::updateFolderConfig()` transaction, rechecking the reviewed capability under its lock and aborting if another writer changed it. Do not restore a stale whole config or overwrite unrelated concurrent fields. Normal ensure/hydration may normalize metadata on the first transaction; it is not a dry-run API.
4. **Verify on a disposable copy:** formats/draft/quality, Work identity and layout, owner execution, preview/save/replacement and negative auth/identity cases. `tests/php_converter_migration.php` exercises dry-run no-write, transaction application and repeated no-op with identity/title/custom/layout/legacy descriptor/registry preservation. The locked callback receives the resolved configuration and the stored version. It rejects a changed Work ID or capability. The fixture exercises stale apply and stale rollback, then verifies that a reviewed return to the legacy remote engine retains a later title edit and explicitly suppresses the old descriptor’s publish flag. Retain `converter.json` and a record of the old capability; do not delete executable sidecars from unknown installed clients.
5. **Publish/connect separately:** explicitly enable the owner Work's `network.publish`, provision independent peer HMAC keys and origin binding, then discover that Node's root JSON API and select the actual `(nodeId, workId)` on the consumer. Preview, then save through normal `save-converted-work`. A confirmed URL is an address hint, not authentication. Reconnect can confirm a new Node address; changing a credential origin still requires operator configuration.
6. **Rollback:** under the same metadata lock, restore only the changed capability fields if they still match the applied candidate; preserve current IDs/resources/layout/other fields. Restore the consumer's explicit previous configuration only when its guarded endpoint is intentionally supported. Do not weaken Apache/peer controls, restore a copied credential registry or republish automatically.

## Source acceptance versus release

Source verification covers controlled two-root signed HTTP image/private-callable/text-profile execution, previews, local save/replacement identity/layout, copies/moves, legacy adapters, private-value non-transfer and negative identity/auth/resource cases. Final counts and commands are recorded in the verification section below. Existing real MAMP/production Nodes/configs and server policies remain untouched.

Release gates: unknown installed direct clients block physical entrypoint removal; managed Apache denies legacy URLs and existing deployments require authorized policy/artifact rollout. Nginx/PHP-handler/TLS/full authenticated browser/native Imagick and full compiled-request parity remain unverified. Private trusted PHP still runs as the host account; SHA-256/time limits, decoder flags and semaphores are not OS isolation. Untrusted/multi-tenant PHP remains blocked without an operator-selected tested UID/container/mount/network/quota profile. Ingress/queues/cross-host quotas, unknown image dimensions/native frame/decoder behavior and multi-resource save rollback remain open; credential lifecycle and Streamable MCP aggregate work are separate roadmaps. Builder info still includes its historical rootDir field while Viewer/standalone differ; it is preserved compatibility and requires deployment exposure review, not a claim of identical public responses.


## Minimal owner capability examples

These are `work.capabilities.converter` fragments for an existing normal folder Work, not complete Node configurations or activation commands. Keep its normal Work ID and layout. Start unpublished and enable public offering only as a separate authorized action. The existing authenticated `create-converter` operation installs the named historical templates with the matching layout/profile; no `converter.json` or executable Work PHP is required.

```json
{
  "engine": "imagemagick",
  "enabled": true,
  "accepts": ["image/tiff", "image/png", "image/jpeg"],
  "outputs": ["image/png"],
  "formats": ["png"],
  "defaults": {"format": "png", "quality": "default", "saveMode": "new-hidden-work"},
  "network": {"publish": false}
}
```

The built-in image implementation must be available; the CLI path additionally requires operator `POFF_ENABLE_IMAGEMAGICK_CLI=1`. Add `imageProfile: "legacy-remote"` only when the historical flattening/no-resize behavior is required.

```json
{
  "engine": "text-copy",
  "textProfile": "remote-text",
  "enabled": true,
  "accepts": ["text/*", "application/json"],
  "outputs": ["text/html", "text/plain"],
  "formats": ["html", "txt"],
  "defaults": {"format": "html", "saveMode": "new-hidden-work"},
  "network": {"publish": false}
}
```

Use `textProfile: "editor"` and the installed editor template for explicit draft/source editing; authorized `replace-source-file` is an intentional selection, never inferred from a presentation payload. The [operator-private PHP example](converter-architecture.md#operator-installed-php-implementations) documents the existing `trusted-php` callable and private `(nodeId, workId)`/SHA-256 binding. Declare accepts/outputs/formats/MIME mapping in its capability; keep the actual implementation and registry outside the Node. Operator binding and `network.publish` are independent.

To connect: authorize publication on the provider, provision peer HMAC credentials and origin binding separately, then explicitly discover that provider's root JSON endpoint in the consumer editor. Select the returned stable pair and preview before saving. Neither a self-reported Node ID nor a reachable URL authenticates the peer. No credentials belong in these examples or public Work metadata.

## Source acceptance review — 30 November 2026

| Recipe boundary | Source evidence | Residual boundary |
| --- | --- | --- |
| Baseline and migration | Fresh 340-test baseline; preserved working tree; retirement register and transactional dry-run/no-op/rollback procedure; isolated migration regression | No real installation migrated; unknown installed direct clients prevent physical deletion |
| Canonical owner Works and legacy parity | Three historical template names install ordinary unpublished Works; shared text/image operations; 9 golden text cases and 12 CLI image cases; direct guards retained | Old stored remote definitions remain explicit read adapters; native Imagick untested |
| Discovery and identity | Ordinary Work projector once, shared aggregate budgets and measured reads; same-name pairs retained, duplicate/stale/partial/wrong-node denied; no read-side identity writes | Legacy associative APIs retain historical projection/precedence; no new root/file executable capability scope |
| Editor/templates/transport | Stable UI key and common readers; moved/reloaded Work and MIME maps; exact template selection; old payload providers cannot replace a stable selection; expected-provider and returned-provenance checks | Full authenticated browser journey and production address/TLS setup unverified |
| Facade and single-file source contract | Ten explicit traits; public API fixture; ordered Builder imports, declaration-only composition and literal PHP tag preservation; isolated mirror/build-contract checks | Full compiled application request parity still requires an authorized disposable candidate build |
| JSON dispatcher | One typed allowlisted 19-route dispatcher; 63 historical pre-extraction cases and 66 current route-contract cases; method/size/auth/unknown/info tests; handlers retain authority and optional MCP stays separate | Historical Builder info rootDir field preserved and requires exposure review |
| Security and two-Node workflow | Controlled loopback signed TIFF→PNG plus operator-private image/text, draft/profile parity; preview no-save, original preservation, generated replacement identity/custom layout/template, collision, moved/copy/stale/provider/auth failures; focused security suites | Header bounds are not full decoder validation; native/frame, ingress, host isolation and multi-resource consistency gates remain |
| Documentation and memory | Current contracts linked across existing architecture/protocol/security/plan docs; historical checkpoints explicitly separated; exact path inventory and evidence below | Source acceptance is not production readiness or permission to roll out |

The direct handlers keep caller-specific admission and wire validation; only common transformation moved. No Apache exception, anonymous peer call, automatic provider switch, new public route/tool, execution registry, global cache or automatic PHP activation was added. The one intentional dispatch correction applies the already-required method policy to Builder JSON routes too, with negative tests.

Measured structure: compatible `Converter.php` facade went from 3,214 to 44 lines with ten explicit traits. Three legacy handlers went from 587 combined lines to 437; text and image transformations now have one implementation per operation shared with the facade. Shared operations total 404 lines including relocated core image logic. This is consolidation of implementation ownership, not a claim of lower total source size. Three independently maintained JSON switches became one source dispatcher; UI selection extraction removes the repeated selection readers.


## Final verification and handoff

Environment: macOS 15.6, Node v24.9.0, PHP CLI 8.4.12, cURL/GD and ImageMagick CLI available; native PHP Imagick absent. Branch `dev`, HEAD `20a6f969e6a248602c43f69a9dd063b3312d7101` unchanged. Existing earlier source/generated changes were preserved. No application build, generated-file edit, real Node/config/server mutation, commit, push, merge or deployment was performed. Existing isolated fixture harnesses and declaration probes were used as authorized by the Recipe.

- `npm run test:mcp`: **354/354**, 38.478s, no skipped tests; includes the controlled two-Node scenario and new replacement/layout assertions. Log: `/tmp/pageoff-simplification-closeout-mcp-final.log`.
- `npx jest --runInBand --watchman=false` with the 20 paths below: **87/87**, 20 suites, 9.92s, no skipped tests. Log: `/tmp/pageoff-simplification-closeout-focused.log`.
- Same Jest command with `tests/edit-auth-menu.test.js tests/edit-panel-inline.test.js tests/converter-template-selection.test.js tests/converter-preview.test.js tests/api.edit.test.js`: **41/41**, five suites, no skipped tests. Log: `/tmp/pageoff-simplification-final-editor.log`.
- `php -l <path>` for all 32 PHP files changed/added by this goal: **32/32**; `node --check <path>` for its 19 JavaScript files: **19/19**. Lint log: `/tmp/pageoff-simplification-final-lint.log`.
- `git diff --check`: clean. Only the nine known test-mutated tracked fixtures were restored; `git status --short -- tests/poff-tests` is clean.

Focused-suite paths (arguments to the command above):

```text
tests/converter-composition.test.js tests/converter-discovery-bounds.test.js
tests/converter-legacy-parity.test.js tests/converter-migration.test.js
tests/converter-resource-limits.test.js tests/json-dispatch-admission.test.js
tests/mcp.routing-contract.test.js tests/security.apache-boundary.test.js
tests/security.node-root.test.js tests/security.auth-bypass.test.js
tests/security.auth-lifecycle.test.js tests/security.generated-metadata.test.js
tests/security.move-concurrency.test.js tests/security.upload-atomic.test.js
tests/security.directory-limits.test.js tests/build.poffconfig.test.js
tests/build-node-access-policy.test.js tests/deploy-files.test.js
tests/deploy-upload.test.js tests/nav.folder-config.test.js
```

Development failures resolved before this result: the new editor assertion initially exposed a payload-provider identity override; the shared-reader extraction also required loading the actual reader in the test VM. The new layout test initially compared raw metadata with the hydrated layout object; it now asserts preserved selected layout fields, CSS and template bytes while allowing normal hydration. No existing assertion was removed to make tests green. Deploy failure-path console output is expected mock-test evidence, not a real deployment. Full browser, TLS, native Imagick, compiled request and production server checks were **not exercised**; the release gates above remain.

Source acceptance is complete for this Recipe with the permitted external retirement/runtime gates explicit. Smallest next action: review this uncommitted source diff and retirement register. If a runtime check is then authorized, use a disposable compiled candidate and authenticated browser to exercise preview/save and server policy; do not point the check at existing MAMP/production data. Physical direct-handler deletion requires a supported-client inventory and approved migration first.

## Exact paths changed by this goal

Compared against the fresh working-tree source snapshot, excluding pre-existing prompt packets, generated files, dependency directories and restored test fixtures. This is not the full Git diff, which also contains earlier work.

```text
build/build.php
src/assets/js/edit/controller.js
src/assets/js/edit/controller/media-config.js
src/assets/js/edit/controller/panel-actions.js
src/assets/js/edit/converter-selection.js
src/assets/js/edit/panel/inline-sections.js
src/assets/js/edit/panel/inline.js
src/docs/pageoff-node-konzept/arbeitsplan.md
src/docs/pageoff-node-konzept/architecture-simplification.md
src/docs/pageoff-node-konzept/architektur.md
src/docs/pageoff-node-konzept/converter-architecture.md
src/docs/pageoff-node-konzept/erweiterbarkeit-baseline.md
src/docs/pageoff-node-konzept/node-trust-model.md
src/docs/pageoff-node-konzept/permissions-model.md
src/docs/pageoff-node-konzept/remote-converter-protocol.md
src/docs/pageoff-node-konzept/routing-baseline.md
src/docs/pageoff-node-konzept/security-architecture.md
src/docs/pageoff-node-konzept/security-audit.md
src/includes/Converter.php
src/includes/Converter/Definition.php
src/includes/Converter/Discovery.php
src/includes/Converter/Engines/Image.php
src/includes/Converter/Engines/Text.php
src/includes/Converter/Execution.php
src/includes/Converter/Identity.php
src/includes/Converter/Installation.php
src/includes/Converter/Persistence.php
src/includes/Converter/Remote.php
src/includes/Converter/Trust.php
src/includes/PoffConfig/core-helpers.php
src/includes/viewer.php
src/includes/viewer/edit/action/config.php
src/includes/viewer/edit/action/save-action.php
src/includes/viewer/edit/core/config.php
src/includes/viewer/render/file.php
src/includes/worktypes/templates/converter/convert-pageoff-remote-image/converter.php
src/includes/worktypes/templates/converter/convert-pageoff-remote-text/converter.php
src/includes/worktypes/templates/converter/convert-pageoff-remote-text/external.hbs
src/includes/worktypes/templates/converter/convert-pageoff-remote-text/script.js
src/includes/worktypes/templates/converter/convert-pageoff-remote-text/work.hbs
src/includes/worktypes/templates/converter/convert-text-editor/converter.php
src/includes/worktypes/templates/converter/convert-text-editor/script.js
src/includes/worktypes/templates/converter/convert-text-editor/work.hbs
src/includes/worktypes/templates/converter/image-operation.php
src/includes/worktypes/templates/converter/text-operation.php
src/mcp/dispatcher.php
src/mcp/routes/converter-network.php
src/mcp/server.php
tests/build.poffconfig.test.js
tests/converter-api-contract.json
tests/converter-composition.test.js
tests/converter-discovery-bounds.test.js
tests/converter-legacy-parity.test.js
tests/converter-migration.test.js
tests/converter-template-selection.test.js
tests/edit-auth-menu.test.js
tests/edit-panel-inline.test.js
tests/json-dispatch-admission.test.js
tests/json-dispatch-contract.json
tests/legacy-transform-contract.json
tests/mcp.create.test.js
tests/mcp.routing-contract.test.js
tests/php_converter_composition.php
tests/php_converter_migration.php
tests/php_converter_routes.php
tests/php_json_dispatch_admission.php
tests/php_json_dispatch_contract.php
tests/php_legacy_transformations.php
```
