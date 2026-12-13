# Compiled runtime verification — 30 November 2026

The later Authentication & Credential Lifecycle recheck below adds credential-lifecycle evidence to its named candidates. Neither run establishes compiled parity for the current checkout; see the scope correction below. Historical Converter verification remains intact.

## Current-source scope correction — 1 December 2026

The candidate evidence below is historical. It was built from baseline `20a6f969e6a248602c43f69a9dd063b3312d7101` plus the uncommitted source state present during the 30 November verification. Current `dev` HEAD `2d90ec401d9605fbc8faeaa5246688dab65159f9` is a descendant and contains later changes; the current working tree also contains additional source modifications. The required test suite now builds current source into an isolated development candidate and checks embedded content plus PHP syntax; it does not execute that candidate. Therefore the recorded HTTP/browser results establish behavior only for their named candidate hashes, not for current `HEAD` or the full current working tree. Current source regression evidence is recorded separately in `security-audit.md`; current compiled runtime parity remains **UNKNOWN**. No standalone rebuild was run because current repository instructions prohibit it without explicit authorization.

## Current-source automated evidence — 8 December 2026

The required `npm run test:mcp -- --runInBand` passed **490/490** against the source checkpoint on 8 December 2026. Its isolated Builder regression writes a development bundle under a unique `tests/.tmp-build-parity-*` directory, checks embedded source markers including `PoffFilesystemPathPolicy`, runs `php -l` on that temporary artifact, and removes the directory. The suite also covers the Converter output budget and stable remote-reference identity gate. This is repeatable evidence for build structure and PHP syntax. Runtime parity requires separate execution of the compiled Node.

The MCP suite creates a fresh fixture Node for each run under `node_modules/.cache/poff-mcp-*` and passes that root to the PHP probes. Normal teardown removes the run directory. An interrupted run can leave disposable data in the cache while the checkout's `tests/poff-tests` files remain untouched.

## Current checkout preparation evidence — 13 December 2026

Current `dev` HEAD is `c7aa938c` (`Add disposable runtime candidate preparation`) with an extensive dirty worktree preserved. The new focused `tests/runtime.candidate-preparation.test.js` passed **2/2**: the runner's default preparation and Apache `-t` configuration-check modes both used a synthetic PHP file that would create a marker if executed; neither created the marker. The Apache configuration check passed on this machine. These tests do not supply a current PageOff `index.php`, start PHP-FastCGI/Apache services, or establish application runtime behavior.

The latest required MCP suite passed **518/518** with all 68 checkout fixture paths identical. No current-source build or compiled candidate execution was performed. Current dirty-source compiled runtime parity and deployment behavior therefore remain **UNKNOWN**; the earlier candidate hashes and HTTP/browser evidence below remain historical and scenario-specific.

`tests/security.apache-boundary.test.js` is a separate reusable disposable Apache check for synthetic public/private files. It does not configure a PHP handler and therefore verifies web-server file access only. It was not part of this MCP invocation.

Current compiled HTTP, browser and multi-Node behavior remains **UNKNOWN** for this source state. Repository instructions prohibit runtime entrypoint checks absent a direct user request; production and local Nodes remain outside this evidence. Historical compiled/browser results below remain valid only for their recorded source hashes and scenario.

## Reusable smoke test for existing candidates

`scripts/runtime/verify-candidate.py` accepts an existing `index.php` and copies it into two independent temporary Nodes. It supplies the repository's Apache access rules and generates synthetic credentials. Only the entrypoint is copied from the candidate. The report identifies the copied bytes by SHA-256.

The default mode prepares and removes the fixtures. `--check-config` also runs Apache's syntax check against the temporary configuration. Both modes leave the candidate unexecuted. They can be used to review the setup before a runtime run.

```sh
python3 scripts/runtime/verify-candidate.py --candidate /path/to/candidate/index.php \
  --check-config --apache /Applications/MAMP/Library/bin/httpd
```

With explicit authorization to execute a trusted candidate, use `--execute` instead of `--check-config` and supply `--php-cgi /path/to/php-cgi`. Use a normal user account and a PHP CGI binary with the extensions required by that candidate. `--apache-modules` can override the module directory. Apache and FastCGI use loopback ports and keep configuration, private state and sessions inside the temporary workspace.

The planned runtime checks cover the Apache boundary, Node identity and root selection, editor token isolation, provider discovery, local text conversion, preview and save. This smoke test covers ordinary HTTP on loopback. Signed remote execution, TLS, browser workflows and the four-Node Host scenario have separate verification requirements. The preparation tests use synthetic PHP input and verify that neither preparation mode executes it.

## Historical verification

The authorized disposable runtime check passed for the nominated Converter workflow. Production and development builds each passed 72 actual HTTP assertions. A headed Chromium session exercised the production build's existing Work Editor, password login, explicit remote discovery, stable selection, decoded PNG preview and local save. No application source correction was required. This evidence closes the previously untested compiled/browser path for this scenario; it is not a production release approval or proof of every route and deployment combination.

## Candidate and isolation

- Application baseline: `dev`, HEAD `20a6f969e6a248602c43f69a9dd063b3312d7101`, including the existing uncommitted source. No commit, push, merge or deployment.
- Copied current `src/`, `build/`, `scripts/` and build declarations into a fresh temporary source tree. Dependencies were linked only for building. The installed candidate Nodes contain the built entrypoint and documented sidecars, not source or vendor dependencies.
- In the temporary copy only, cleared `mampHtdocs`, `standaloneCopyTargets` and `additionalIndexCopyTargets`. Used explicit temporary output directories and `POFF_SKIP_DISTRIBUTION_COPIES=1`. Asset generation updated only the copied generated includes/assets; original generated files and existing MAMP/production Nodes/configs remained untouched. Original workspace hashes matched before report edits.
- Separate Apache 2.4.62 process, temporary configuration/PID/logs, two virtual hosts on reserved loopback ports and independent PHP 8.4.12 FastCGI processes/session stores. The installed MAMP Apache binary was reused without changing or restarting its existing instance.
- Consumer used HTTP loopback. Provider used HTTPS with a one-day temporary certificate containing the loopback SAN; test PHP cURL explicitly trusted that certificate. `POFF_ALLOW_PRIVATE_CONVERTER_HOSTS=1` was set only in test-process environment. No HTTP auth bypass or peer-policy exception. This verifies a controlled TLS connection, not production certificates/proxies.
- Fixtures: original TIFF, separate Node identities/password files, ordinary image/text Converter Works, and a separately hash-bound private callable outside both public roots. Test credentials are synthetic. Production keys/configs were not read or copied.

Full builds ran in the temporary source copy, in this order:

```sh
POFF_BUILD_MODE=production POFF_OUTPUT_DIR=candidate POFF_SKIP_DISTRIBUTION_COPIES=1 npm run build
POFF_BUILD_MODE=development POFF_OUTPUT_DIR=development-candidate POFF_SKIP_DISTRIBUTION_COPIES=1 npm run build
```

| Candidate | Entry bytes | SHA-256 | PHP lint | Compiled HTTP assertions |
| --- | ---: | --- | --- | --- |
| Production | 1,466,599 | `b5897278acc73a3ba0c496476c22d8cfa31c31744dd4b19b4f93e108c04d4a97` | PASS | 72/72 |
| Development | 1,897,346 | `ee93fb0a3641b3ba97bc0ac844687a48466bf3085e836535b1f9e8de91072e98` | PASS | 72/72 |

Generated entrypoints were executed and linted as authorized candidates, never read as implementation context. These hashes identify the tested artifacts, not a reproducible released package. Fixtures were local and small: the decoded TIFF/PNG example is 32×32 pixels; large-image/native decoder claims do not follow.

## Browser journey — production candidate

1. Open the compiled application, expand existing editor tools and log in with the disposable Node password. Select the TIFF through normal navigation.
2. Enter the provider's explicit HTTPS root endpoint. The existing editor queries offers and selects the ordinary image Work. The UI value is the stable pair, while compatible wire/provider IDs remain present.
3. Choose `temporary-preview-only`, then Convert. The browser decodes and displays the returned 32×32 PNG. No PNG file exists on the consumer at this checkpoint; original TIFF bytes match the fixture.
4. Choose `new-hidden-work`, then Convert. The normal save route creates a local PNG/sidecar and records owning provider Work provenance. Source bytes remain identical. The normal completion dialog appears.
5. Reload: persisted stable pair remains selected. Move/rename the provider Work through its authenticated compiled edit route. A subsequent browser preview still executes by the same pair and returns matching provenance.
6. Inspect the actual browser request: authenticated header present, no `authToken` URL parameter, response 200/`ok:true`, `image/png`, selected and returned stable pairs equal. Image is visible, completely decoded and has nonzero dimensions.

Preview screenshots were viewed, not merely written. Browser console after the final reload reported no JavaScript errors; an earlier initial request had the expected missing-favicon 404. Full browser checks covered production assets; development assets were built but their browser journey was not repeated.

The browser's selected remote capability offered new-hidden/preview modes; generated replacement was checked through authenticated compiled HTTP below. No unsupported replacement option was injected into the UI.

## Compiled HTTP coverage — repeated on both variants

| Boundary | Evidence |
| --- | --- |
| Webserver | Both Nodes deny config/identity/auth/environment/private sidecars, backup files, non-root/nested PHP and the old direct Converter URL (403). Public files, nested public file, `.layout` CSS/profile asset remain readable (200). |
| Adapter/root/auth | Compiled info works; HTTP `base` cannot select the other root; GET conversion is denied by method policy; anonymous conversion and foreign-Origin login fail; real password login succeeds. |
| Owner execution | Consumer discovers provider over certificate-verified TLS and receives the expected stable image pair; remote image result has PNG signature and owning provenance. Ordinary text and hash-bound operator-private text callable execute through the same compiled provider without transferring private path/hash/key. |
| Persistence | Existing generated target collision fails; explicit generated replacement succeeds and retains Work ID, custom layout name/mode/CSS and template bytes. TIFF stays byte-identical; image source replacement fails. |
| Identity/containment | Stale explicit pair does not fall back to name; cross-Node source traversal returns the existing `allowed:false`/invalid-target shape. Authenticated provider move succeeds; unchanged pair still converts. |
| Peer admission | Unsigned execution fails; a correctly signed request succeeds; the same signature/nonce replay fails. |
| Canonical installation | All three historical template names install ordinary unpublished local owner Works, without `converter.php`/`converter.json`. Repeat installation during the second variant preserves the supported contract. |

Fresh required `npm run test:mcp`: **354/354 passed**, no skipped tests. Log: `/tmp/pageoff-compiled-final-mcp.log`. Both candidate entrypoints passed `php -l`; no application PHP was edited. `git diff --check` is clean; the nine known test-mutated tracked fixtures were restored and `tests/poff-tests` is clean. Existing 87 focused and 41 editor unit-test results belong to the preceding simplification pass; they were not recounted as new runtime assertions.

## Harness adjustments and limitations

No application defect was found in this check. Disposable harness setup needed three corrections: this Apache has SSL built in, the terminal login name differed from the actual process UID, and non-FPM `php-cgi` needs appropriate FastCGI filename semantics. The temporary config uses `ProxyFCGIBackendType GENERIC`, matching [Apache's non-FPM guidance](https://httpd.apache.org/docs/2.4/mod/mod_proxy_fcgi.html#proxyfcgibackendtype). An initial HTTP assertion incorrectly expected `ok:false` from the pre-handler cross-Node rejection; it now checks the established `allowed:false` contract. These were harness corrections, not suppressed application failures.

Still open: actual production/TLS/proxy/PHP-handler policy, Nginx, native Imagick and large/unknown-dimension/frame/decoder limits; ingress/queue/cross-host quotas; credential expiry/revocation and URL-token compatibility; OS isolation for untrusted PHP; multi-resource file/config/tree rollback; installed-client inventory before physical direct-endpoint retirement. Private hash verification and time limits remain integrity/admission, not OS containment. Public Builder info retains its historical root-directory field. No security compliance or full route/platform/browser parity claim.

The one-run Python probes are verification artifacts, not a new permanent regression framework. Their local paths and state are retained below for inspection; they depend on this disposable installation and must not be pointed at real Nodes. Both variants were tested; production was restored on the temporary Nodes before shutdown.

## Evidence and next action

Temporary evidence root:

```text
/var/folders/3t/9gqkbhyj2vg3j72py2s4l9zw0000gn/T/pageoff-compiled-br9wogub/
  verification-summary.json
  evidence/pageoff-compiled-build.log
  evidence/pageoff-compiled-development-build.log
  evidence/pageoff-compiled-serve.py
  evidence/pageoff-compiled-http-check.py
  evidence/compiled-http-production-results.json
  evidence/compiled-http-development-results.json
  output/playwright/remote-png-preview.png
  output/playwright/preview-after-provider-move.png
```

Session state: `/tmp/pageoff-compiled-state.json`. Evidence is local temporary data and can be removed by the operating system; this report preserves results, scope and artifact hashes. Owned test services/browser were stopped at closeout; all four reserved HTTP/HTTPS/FastCGI ports were verified closed. No test fixture or credential was promoted into a real Node.

Next: review this evidence and the uncommitted diff. Choose the next separate credential-lifecycle/resource-limit goal or authorize deployment-specific verification. Production rollout still requires its own authorization and environment evidence; architecture reinvention is not required by this result.


## Authentication & Credential Lifecycle recheck — 30 November 2026

The existing disposable-build authorization was reused for this follow-on goal. Source audit and regression acceptance are recorded in security-audit.md; the Converter model, protocol, HMAC and owning implementation were preserved. No original generated file or real MAMP/production Node was changed. Branch `dev`, HEAD `20a6f969e6a248602c43f69a9dd063b3312d7101`, including prior uncommitted source. Builds used a fresh temporary source copy, sanitized distribution targets, relative candidate output and `POFF_SKIP_DISTRIBUTION_COPIES=1`; the two commands above apply unchanged.

| Current candidate | Entry bytes | SHA-256 | PHP lint | Final compiled HTTP assertions |
| --- | ---: | --- | --- | --- |
| Production | 1,489,949 | `71df4967434ff075acb8df07e408bbad388b1e175db63403634906c651e3bb8a` | PASS | 73/73 |
| Development | 1,928,373 | `5989ffd1b012b227c7d0bb7af82044b6b7a98a3d0cbbf71e7f80d1fcb4370c9b` | PASS | 72/72 |

Both final candidates repeat the earlier matrix: Apache private/public rules, trusted Node root, method/anonymous/Origin denial, compatibility password login, certificate-verified provider discovery, stable moved Work pair, signed image/text/private-callable execution, peer replay, canonical installs and generated replacement preserving ID/layout/CSS/template and original TIFF. Production also verified first save into a fresh generated Work. Development reused that output for the replacement checks.

Production adds17/17 real lifecycle/privacy assertions: modern login and credential metadata on both Nodes; no-store auth response; HttpOnly/SameSite=Strict cookie and Secure on HTTPS; v2 query cannot authenticate; query privacy headers apply before ordinary viewer output; logout and copied bearer rejection. This controlled PHP/Apache test does not prove production proxy/cookie/cache policy.

The headed production Chromium journey before the final password-race correction verified the following steps. The final candidate repeated login and logout in Chromium, and repeated Converter behavior through the compiled HTTP matrix.

1. Updated browser opts in to v2, receives 12h absolute expiry, stores the token by Node pathname and removes the old global compatibility key.
2. Password change returns authenticated state and a replacement token immediately; the API stores it and the previous token is rejected. No raw bearer is printed in the evidence.
3. Existing Work Editor selects the explicit HTTPS provider and stable image pair for a separate TIFF fixture. Preview decodes a32×32 PNG without creating the output; normal save creates a generated PNG with the expected owning pair. Original TIFF bytes remain unchanged.
4. Actual UI logout returns200, removes edit mode and local storage, and a copied bearer fails a later status request. Status checks use the established nested `auth.authenticated` response contract.

Optional Streamable MCP is tested separately by source regression against the pinned installed library and an actual disposable listener: all nine callback signatures, per-request scopes/path checks, audience separation, live individual revocation, session binding, bounded request admission/batch count/per-listener SSE count and lifetime, and early rejected-body keep-alive handling. It remains optional and was not bundled into the single-file Node. These checks do not prove cross-process/proxy aggregate quotas, total batch response allocation, SSE output-byte caps or OAuth conformance.

Verification setup corrections were limited to probes: Builder expects relative output paths; browser controls require opening the work menu, and status auth is nested. Corrected probes were rerun successfully. The source regression for interrupted password/state publication is portable and not skipped for root/file-permission reasons. No application failure was suppressed.

Migration remains deliberate: v2 never authenticates from URLs, but legacy URL, deterministic editor and shared MCP bearer compatibility remain enabled by default until the operator explicitly retires each profile. Existing legacy clients were not silently invalidated. Protect persistent private state outside all public roots, coordinate backup/rollback/password caches across pools, reprovision after root moves and inventory clients before retirement. Production/Nginx/TLS/proxy/native decoder/OS isolation and multi-resource consistency limits from the earlier report remain. No release or compliance claim.

Local temporary evidence root:

```text
/var/folders/3t/9gqkbhyj2vg3j72py2s4l9zw0000gn/T/pageoff-auth-compiled-iktr5n32
  verification-summary.json
  evidence/pageoff-auth-final-{production,development}-build.log
  evidence/compiled-http-{production,development}-results.json
  evidence/compiled-lifecycle-results.json
  evidence/browser-auth-flow.json
  evidence/final-candidate-browser-auth.json
  evidence/pageoff-auth-final-{mcp,focused,lint}.log
  evidence/pageoff-auth-compiled-{serve,http-check,lifecycle-check}.py
```

State `/tmp/pageoff-auth-compiled-state.json` records final hashes and closed test ports. The owned browser and all disposable Apache/FastCGI services were stopped; ports 50993–50996 verified closed. Local artifacts may be OS-cleaned; durable results/hashes remain here. All 354 MCP tests and 68 focused tests passed without skips. PHP lint passed for all 12 changed PHP files and both candidates. JavaScript syntax and `git diff --check` passed. Prior working tree changes were preserved. No deployment, commit, push or merge.
