# Compiled runtime verification

Artifact results apply only to the listed SHA-256 values. The dated reports below describe earlier runs and their limitations.

## 31 December 2026 · PageOff 1.0 release preparation

The release worktree starts at `d480ba4` and excludes the separate cloud storage work. See [release notes and operating steps](release-1.0.md). The following results cover different inputs.

| Check | Evidence |
| --- | --- |
| Previous binary and restore | `tests/release_recovery.py` used the production entrypoint below and the prior `5c29fb77…` entrypoint on synthetic data. The owner, curator, revoked editor, private queue, Node ID and Work ID behaved as expected through a downgrade and same-path restore. A receipt worked once. No live credentials or files were restored. |
| First use and Mother layout | On the retained December 30 production binary, `tests/release_onboarding.py` exercised first visit, creating a local editor once, refusal to overwrite, Markdown upload, local Converter installation, preview, save, stable identity, logout and guest view. The updated Mother source passed navigation and horizontal overflow checks at 390 and 1280 CSS pixels including starting Bubble World. The download URL was checked as a link only. |
| HTTPS cookies | The retained December 30 production binary passed 111 checks in the four-Node runner. Two loopback Apache servers used separate certificates on the same IP and different ports. Both session and editor cookies were host-only, Secure, HttpOnly and SameSite=Strict. The cookie jar omitted both on HTTP. The second TLS Node denied the first Node’s cookies. Logout cleared the editor cookie and revoked the bearer. The public proxy still needs separate verification. |
| First editor setup | `tests/release.editor-setup.test.js` checked both supported configuration names, dangling links, and missing or linked entrypoints. Of four competing CLI processes, one published a mode 0600 file and received a password. The others exited with status 1 and empty stdout. |
| PHP 8.2.26 | A tiny peer request exhausted the previous binary's 128 MiB worker. Its four-Node checks passed at 256 MiB, but browser uploads failed. A separate upload fixture reproduced the stale inode after a staged file was replaced. Current source refreshes the file stat when recording its lease and reads input in 64 KiB chunks. A 32 MiB request-reader fixture and the four-Node PHP parity job with source UI passed. |
| Moderation | Refresh used to leave stale review controls active until the response arrived. A regression test failed before the old rows were cleared. A separate browser run exposed a second issue. Opening a nested Host by hash started the editor twice and could replace the open form. Navigation now starts the editor once. The nested Host test observed two auth requests before the fix and one after it. The PHP 8.2.26 four-Node test passed with the source UI, including independent curator permissions. |

The new source needs its own pinned release binaries. The older entrypoints do not contain these fixes. Recheck the final parent link against the public Mother identity, the actual download and the hosted HTTPS configuration. No public rollout is evidenced by these local runs.

## 30 December 2026 · Mother test and starter

The private build used `dev` at `74f047a` plus local changes at snapshot time. It excluded the parallel Storage work. Distribution copies were disabled. No MAMP installation was updated.

| Variant | SHA-256 of `index.php` | Four-Node checks | First start | Packaged Chromium |
| --- | --- | --- | --- | --- |
| Development | `bfc87f85d2bfe6b9f1b752f6d3a98a25ac0ddfe50c99a18a464b6894517a2783` | 107/107 | Ordinary | Passed |
| Production for Mother test | `06c5c7830461ac06d9f6da1614552870a726dda5e62fb804df087e045488f277` | 107/107 | Ordinary | Passed |
| Starter download | `c31490cc17c0cdec4a4409faa21a888736dc32734e3f34f6684628e6182abd68` | 107/107 | Mother parent link | Passed |

Each candidate passed PHP lint and `scripts/runtime/verify-candidate.py --four-nodes --execute --check-install` with its own hash. Only the starter received the expected Mother URL and Node ID. Disposable Nodes covered interrupted Move recovery, logout and password rotation, the inline profile fallback and parent visibility. `tests/runtime_browser.py` used packaged assets for each hash, including Converter installation, Markdown editing, nested Host moderation, reviewed scripts and manual reconnect. Parallel browser processes timed out after the last journey. Sequential runs completed within the original deadline.

The frozen snapshot passed all 659 MCP tests in a serial run. Two earlier runs failed on missing startup markers for timed ImageMagick CLI fixtures. Both tests then passed together and in the complete run with a private temporary directory and unchanged deadlines. The cause of the intermittent failures remains unknown.

Only the password-protected [Mother test](https://eggman4.uber.space/pages/mother-test/actual/) received the production entrypoint and starter attachment. Both files passed PHP 8.4.29 lint and hash checks on eggman4 before replacement. A private backup was retained. All 74 other files matched it after testing. Anonymous root and download requests returned 401. With site access, direct requests for the Node identity file, configuration and authentication file returned 403. Chromium verified editor login, Host `OFF`, an unsaved `README.de.md` preview and logout. The visible README download link returned `index.php`. Its bytes matched the starter and its fresh installation passed the same 107 checks with the expected parent. No live password change or moderation action was performed.

These hashes replace the 29 December artifacts for test use. Public release remains on hold. See [remaining evidence](#evidence-needed-before-release).

## 29 December 2026 · Editor credential rotation across Nodes

`scripts/runtime/verify-candidate.py --four-nodes --execute` ends with a password change on the **disposable consumer only**. It uses fresh synthetic credentials, the regular editor HTTP endpoints and separate in-memory cookie jars. No credentials appear in the report. Each access check requests protected `edit=config` and verifies the status and permission result.

- Before logout, the session cookie and editor cookie work independently. An explicit publisher bearer fails even with valid consumer cookies. Logout invalidates both saved cookies and the selected bearer. A separate consumer login remains valid.
- Before password change, another browser session, its cookie and bearer have access. After the change, the previous grants fail independently. The initiating browser receives a different session ID, a new bearer and working cookies. The old password fails and the replacement permits a fresh login.
- The publisher’s password file is byte-identical and its editor still has access there. The new consumer credential has no publisher access.

These checks passed on ordinary and synthetic starter PHP fixtures. They cover the v2 editor on loopback FastCGI. They do not verify browser cookie transport over production TLS, legacy client retirement, expiry under a live deployment clock or deployed MCP clients.

## 29 December 2026 · Interrupted Move in the four-Node runner

With `--four-nodes --execute`, `scripts/runtime/verify-candidate.py` now tests two interrupted editor requests on consumer A. A private FastCGI prepend file (`tests/php_runtime_move_interrupt.php`) uses the existing Move callbacks. A local fixture file arms each interruption for one request. The runner checks HTTP 503 and the exact checkpoint response. It does not modify the candidate or expose an HTTP switch.

1. A File moves from `outbox/letter.txt` to `inbox/Readme` before its metadata and layout move. A simulated independent Node then claims the layout directory.
2. A mounted reference to C’s exported File reaches the destination Folder before the source entry is removed. A new local file then occupies the destination path. The fixture seeds the direct edge using C’s real fixture identifiers and a reserved URL. No remote lookup is involved.

For each journal Apache must deny static reads. Before introducing the conflict the runner attempts a different Move anonymously and with C’s editor credential. Both must return 403 and leave the pending state intact. With the conflict present, A’s authenticated Move must return 400 and preserve the journal, conflicting data and tracked files. Only the fixture-created conflict is removed. Two more authenticated mutations exercise recovery and a subsequent clean operation. The runner checks original File bytes, size, ID, layout, unique placement of the reference and unchanged publisher File and metadata bytes.

These tests exercise request termination with PHP `exit` and a following HTTP request. They do not simulate a power failure, a machine restart or storage corruption. The earlier release hashes have no evidence for these checks.

## 29 December 2026 · First start and artifact selection

The four-Node parity test now also starts a clean installation. The ordinary temporary PHP bundle displayed no parent. A second run with `POFF_TEST_FOUR_NODES=1 POFF_TEST_STARTER=1` used the same test procedure with a synthetic HTTPS parent. The test rejected an intentionally mismatched Node ID. With the matching ID, the starter displayed one Mother link on first load and reload. The local root Work ID stayed stable and anonymous editor configuration returned 403. These are disposable test results. The earlier distribution hashes below have not passed this expanded procedure.

The browser runner now receives its UI mode explicitly. Its success line identifies the tested SHA-256 and either `source` or `packaged`. A direct call defaults to packaged assets even when the calling shell exports `POFF_TEST_SOURCE_UI=1`. The Jest wrapper converts that setting to `--source-ui` for development checks only.

## 29 December 2026 · Prompt editing in Chromium

`tests/runtime_browser.cjs` uses the normal login, editor controls, Save and import handler on disposable Nodes. Only the model list and completion responses in the Prompt scenario are synthetic. Separately, the FastCGI operator fixture verifies anonymous model discovery returns 403 and a signed-in request with an empty provider key reaches local validation without contacting a provider.

The test checks a quoted model name, editor authentication header, provider changes with synthetic keys and a local selection without credentials. It declines and then accepts a Converter settings change. Each prompt saves once with the original Work ID, a title and history. Clear persists an empty history. Changing folders before the completion arrives causes no save. Switching during a finished but delayed Save suppresses the connection dialog. Replacing a folder after confirmation but before import exercises the reviewed ID check. See [Prompt permissions](permissions-model.md#prompt-history-and-graph-review). The source-UI run uses the current ES modules and a temporary PHP bundle. It provides no evidence about live model quality or the current packaged JavaScript.

### Add Work and layout review

In `tests/runtime_browser.cjs`, the editor opens a File, sees the parent Folder destination and attempts to mount a Node after that parent was replaced. The import carries the prior Folder ID. The dialog shows the rejection and the replacement remains unchanged. A separate successful root mount checks the empty path and root ID. The operator-root fixture in `tests/runtime_browser.py` also checks File and layout targets with a separate data root and no parent metadata.

The layout journey uses a synthetic response with HBS, CSS and a two-line JS draft above a real authenticated PHP Save. The first POST contains neither executable JS field. The public preview shows the new template without running the draft. Explicitly saving an edited script updates `work.layout.js`. A fresh guest sees the reviewed effect and the computed CSS color, even with a stylesheet in the ancestor wrapper. After a full editor reload, **Messages → reset** restores the original draft for review and retains the approved script. `tests/edit-prompt-history.test.js` covers incomplete snapshots and mismatched targets. These results cover the source UI on temporary Nodes. Repeat against each new artifact without `POFF_TEST_SOURCE_UI`.

## 29 December 2026 · Separate entrypoint and Node data

The disposable Apache/FastCGI provider in `tests/runtime_browser.py` serves a temporary data directory. Its only entrypoint links to the candidate in a second directory. The test-only prepend file `tests/php_operator_root.php` selects the data directory with `POFF_BASE_DIR` and changes the working directory to the entrypoint directory. The latter contains a different identity, disabled editor access, a different category and a matching layout path.

The fixture checks guest denial (403), owner login, creation and update of file metadata with stable Work ID, exported Node identity despite a conflicting `base`, and unchanged neighboring files. It checks category selection and inherited layout path, loads the profile bytes, removes the fixture image and checks the SVG fallback. Apache denies direct access to the config, credentials and Work sidecar. Static access in this fixture depends on the explicitly selected document root and its policy. A PHP constant alone cannot route static files.

The inherited layout test previously returned the physical temporary directory prefix. `tests/security.node-root.test.js` now requires `album/.layout` for all three startup cases. The default profile check uses the single-file PHP templates. These results cover the isolated test bundle only.

### Slug resolution

`tests/runtime_browser.py` uses a separate data root in the temporary FastCGI installation. A normal slug resolves to `album/room`. The marked child Node and its file return 404. Two sibling folders contain 2,501 hidden links each. A missing slug returns HTTP 413 and no path for both an anonymous request and a request with the editor credential and `edit=true`. These cases run with the same PHP candidate as the browser journeys. The earlier packaged release has not passed these new checks.

## 29 December 2026 · Shared Work prompt

The first isolated FastCGI test showed that the shared guidance was missing from the PHP system prompt. Adding a different `assets/js/edit/prompt/shared-work-prompt.json` two directories above the temporary receiver made its marker appear in the prompt. The path had been anchored to the source helper’s directory before packaging.

The same fixture introduces an inert `build/BuildConfig.php` and a `src` directory above the receiver. Its project-root helper must return the receiver’s own physical root with or without an ancestor path hint. The source tests separately verify an operator-selected root and a missing override.

The builder now reads the project JSON once and embeds `POFF_SHARED_WORK_PROMPT` in the single file. `tests/build.poffconfig.test.js` checks the builder input against the source helper and rejects absent, malformed, incomplete, oversized and symlinked inputs. The temporary browser server’s test-only shutdown callback in `tests/php_browser_publisher.php` records the digest of the five sections and two flags in a private fixture directory. `tests/runtime_browser.py` requires the source digest and the imported-context guidance both before and after creating the conflicting file. The marker must remain absent from `mcpPromptSystemPrompt()`. This regression runs before Chromium starts and contacts no model provider.

## 29 December 2026 · Reviewed layout copy

An editor in Chromium requests an image Work presentation from a disposable owner, changes the URL and verifies the approval resets. The owner changes the script between inspection and copy. The receiving Node rejects that copy before creating a layout directory. A new inspection and approval copies the second version while retaining the receiver's Work ID and image bytes.

The first successful approval exposed a distribution-only failure. The single-file template map contained the default wrapper, but `layoutBundleAsset` looked only in the source tree and CSS/JS map. The compiled Worktype loader now reads the wrapper from the embedded template map. It ignores adjacent source-style `../worktypes` packages. Node-local layout collections still use PoffConfig. Development source retains its project packages. The browser fixture checks a neighboring wrapper cannot replace the bundled default. A separate Worktype regression checks embedded definitions, individual templates and assets with source packages present.

The browser check uses source editor modules and controlled transport. Repeat with each candidate's own bundled JavaScript before promotion.

## 29 December 2026 · Host Node checks

Before approval the contributor withdraws a pending entry with its receipt and submits again. The browser checks a private review response delivered after the curator section is closed, a fresh review, clearing a token and server denial after owner revocation. The public link appears only after a separate owner approval.

The first Check on a Host-approved Node failed in the temporary PHP bundle. The dispatcher had a route for `remote-reference-status` but the single-file source list omitted its handler. The ordinary parity test in `tests/mcp.create.test.js` now compares the names of all direct `handle…` calls in the JSON dispatcher against function definitions in the disposable bundle. It identified exactly one missing definition among 20. This comparison does not exercise every handler or its transitive dependencies.

Chromium checks a curated Node entry without a Work ID. Approval leaves the address map absent and Check returns Unknown through the temporary PHP dispatcher. Manual confirmation of a different address changes the visitor link while preserving the submitted URL in the Host record. The positive probe uses the source handler and a controlled response from `ajax=node-identity` only. The test verifies the exact destination. A simulated stale selection hits the compiled POST and clears the earlier result. A separate PHP regression verifies that a mismatched selection triggers zero probes. The first editor reload may add derived fields such as `modifiedAt`. Subsequent checks preserve the normalized entry.

With `POFF_TEST_SOURCE_UI=1` the test also compiles the sidebar SCSS in memory and injects it in the temporary editor page alongside source modules. The mobile check requires visible labels and a readable origin at 425 by 907 pixels. At desktop width the test also checks that the sidebar toggle does not cover the Unmount click target. Run without the override to verify packaged styles and scripts.

### Nested Hosts

The `nestedHostReview` journey in `tests/runtime_browser.cjs` enables a second curated Host on `Gallery Annex` under the curated root. Both receive the same publisher Node. The parent receipt and curator credential are denied on the nested Host. Its curator approves the link and removes it again. A fresh visitor sees one link after approval and none after removal. The stored wrapper stays unchanged. The parent review continues independently.

The first run showed a second slug request for an already selected Folder and two copies of the Folder section for a single `{{> works}}`. The browser now checks for no additional slug lookup, one panel and one link. `tests/nav.route-resolver.test.js` also covers a conflicting lookup result, repeated selection of a dotted Folder and an extensionless link, and an unknown slug. These checks use a disposable installation and source editor modules. They do not verify arbitrary custom section overrides or the deployed starter.

## 29 December 2026 · Mobile Folder header

On a disposable publisher without a profile photo, Chromium opens the default Folder at 425 by 907 CSS pixels. The test requires the inline PageOff mark to be visible within the viewport width. It also checks that no request for `poff.profile.jpg` is sent. The separate File preview accepts either a decoded profile image or the inline mark. This check does not inspect an existing installation or replace a custom layout.

## 29 December 2026 · Mounted Work lifecycle

The expanded test failed first on a snapshot response with the HTML shell and then on HTTP 409 for a mounted Work move. The builder now dispatches `ajax=snapshot`, shares bounded navigation with the viewer and forwards remote Folder child URLs without requiring a local file parameter. The editor resolves a direct mount against its owning Parentfolder. The previous release checks exercised the lower-level move helper and did not establish this browser behavior.

`tests/runtime_browser.cjs` exercises the following steps on temporary roots with the source editor modules.

1. Publish and mount a WebP. Check that a matching public snapshot returns JSON and a different Node ID returns 404. Verify protected files and a nested Node are rejected. Verify the navigation and initial shell reject symlinks, hidden paths and a child Node, and AJAX navigation leaves a new folder without metadata.
2. Move the direct mount from the root to `archive/Exhibit.webp` through the sidebar. The local reference retains the publisher's Node ID and Work ID. No local media file appears.
3. Confirm the address, display the image in the consumer's own viewer and check the decoded width. Simulate a failed snapshot. The viewer reports Unavailable and retains the edge. A mismatching Node response leaves the address map byte-identical. Confirm the relocated address, then verify the same image and reference.
4. Mount a separate Folder and move it to `archive/Summer album`. Follow the receiving Node's generated link to `Spring show` and verify `program.md` appears. A different mount Work, wrong owner Node or old path returns 502. During the simulated outage the same URL reports an unavailable Folder. After manual reconnect it renders again with the local edge unchanged. No folder is copied.
5. Unmount the WebP through the sidebar. The original image and Work metadata remain byte-identical. Dispatcher regressions additionally cover stale selections, replacement while a request is in progress and a destination that disallows edits.

Chromium opens Reconnect on the moved File. The prompt names the publisher and explains that the change affects all local references to that Node. Cancel sends no POST. An HTTP address reaches the temporary compiled dispatcher and is rejected. For the two reserved HTTPS names the test intercepts the authenticated POST, checks its payload and passes the disposable editor credential to the source handler via stdin. The injected probe uses the `ajax=node-identity` response of a separate temporary Node. A wrong ID leaves the map byte-identical. A matching ID restores both mounted Works. A separate request without the credential is denied.

The editor also clicks Check on `archive/Summer album`. Reload alone sends no status request. Each click sends the selected path and both IDs. The sidebar reports Available, Unavailable during the simulated outage and Available at the relocated address. The test feeds an anonymous temporary publisher response from `ajax=resolve` or a simulated failure to the PHP status handler through its callback. It verifies the exact address and query chosen by the handler. Public traffic is outside this test.

This exercises the sidebar with source modules. Public HTTPS transport and the new interaction in each packaged release remain unverified. Discovery and automatic reconnection stay off.

## 29 December 2026 · Six browser scenarios and follow-up fixes

**Release hold.** An isolated copy of the production entrypoint `5c29fb77…` reproduced a missing profile image, missing Converter starter files on a fresh installation and a failed Work mount. The mount returned HTTP 500 because the single-file builder omitted `PoffPublicHostPolicy` after stripping imports. A diagnostic with the source class supplied separately confirmed the missing dependency. The final test fixture supplies no application classes or Converter assets. The production and starter hashes below predate these corrections.

The builder now includes the public host policy and the allowlisted Converter starter UI. The default layout displays a small inline PageOff mark when no local profile is available. The editor reports an incomplete Converter package and allows retry. The regression checks for both the correct error and absence of a new Work before installing an independent local text Converter.

`tests/runtime_browser.py` starts four disposable Apache/FastCGI roots. Chromium exercises the publisher, consumer and Host. The fourth Node is reserved for provider tests in the runtime runner. The test submits an image, checks its public dimensions, installs an unpublished Converter, previews and saves Markdown with stable identity, submits a Node for owner approval, follows its link as a guest and mounts a file without copying its bytes. It compares both ends of the Work reference. The guest request to the reserved publisher URL contains no Cookie, Authorization or PageOff credential header.

The PHP test transport maps `publisher.example` to a real loopback export. Browser navigation to that exact address redirects to the local publisher. Apart from the fixture image, other external browser requests are blocked, including the optional editor CDN. The writer uses the textarea fallback. These scenarios exercise the UI and fixture transport. Public DNS, live cross-site transport, real user feedback and OS process isolation remain outside this evidence.

For source integration, set `POFF_TEST_BROWSER_APACHE` and `POFF_TEST_BROWSER_PHP_CGI` to local binaries and `POFF_TEST_SOURCE_UI=1` when running `npm run test:mcp`. The existing temporary PHP parity test uses Chromium via the Node Playwright package. Set `POFF_BROWSER_CHANNEL=chrome` for installed Chrome. This mode serves editor ES modules directly from `src/assets/js` because the checkout's existing bundled JavaScript lacked the Local converters button during verification. It leaves generated files unchanged.

Set `POFF_TEST_FOUR_NODES=1` to run the four-Node HTTP checks against the same isolated PHP test bundle. The runner uses the Apache and PHP CGI settings above and checks the digest independently. The signed Converter flow and Host permissions run in separate disposable roots from the browser tests. Neither option writes distribution assets. The temporary PHP fixture and the three packaged releases have distinct evidence.

To verify an authorized release candidate separately, run `python3 -B tests/runtime_browser.py --candidate FILE --sha256 EXPECTED --apache HTTPD --php-cgi PHP_CGI` as an unprivileged user. Use the approved hash and require the `packaged` result. Repeat for each variant before promotion. Source integration does not verify final bundled assets.

## 29 December 2026 · dev 74f047a with local changes

**Production release on hold.** Development, production and starter candidates were built in a private copy with distribution copies disabled. The snapshot includes the Host layout fix. It excludes concurrent Storage changes. The test deployment uses the production variant. The starter adds the Mother address and ID as a parent link without inheriting permissions.

| Candidate | SHA-256 | Four-Node checks |
| --- | --- | --- |
| Development | `07b30f87d53c0e7a6d2b28ea06f00fa4078c0aa570d50b7d11821710de520a7e` | 80 passed |
| Production | `5c29fb77672e028241458412983840b94dda8297d4d66aa84d30a3ebdd1028ff` | 80 passed |
| Starter | `374fbb510e951f0f643f168409475db4ee7a23a09d8890b416f56b872907d8c1` | 80 passed |

`scripts/runtime/verify-candidate.py --four-nodes --execute` used temporary Apache and FastCGI workers with a loopback TLS provider. Tests included cross-Node denial, signed conversion, consumer save, C export and D moderation. Chromium separately verified editor login, activation, issuing a curator credential, guest submission, curator approval, reload and Markdown draft preview on each disposable candidate. Turning on a Host originally persisted a resolved layout that replaced the Markdown preview with text. The Host transaction now keeps the prior stored layout under lock. `tests/host.test.js` covers this regression.

On 29 December the password-protected Mother test received the production entrypoint and the starter download. The authenticated attachment matched the starter hash. Chromium verified editor login, Host status `OFF`, logout and an unsaved German README preview. An anonymous root request returned 401. A direct metadata request with site access returned 403. All other files compared equal to the private pre-update backup. No production site was updated.

The frozen snapshot passed all 584 MCP tests. The working checkout passed 584 MCP tests and 339 tests across 54 other suites, including a separate Storage suite. These totals cover a broader checkout than the frozen artifacts. See [Host moderation](security-audit.md#host-moderation).

The MCP suite includes a disposable local HTTP Converter provider and a separate two-Node mount, move, reconnect and unmount scenario with fixture transport. The latter checks unchanged owner data. The additional suites cover starter parent links alongside explicit mounts, scoped MCP credentials, upload concurrency, Markdown previews, disposable Apache static policy and candidate preparation. The candidate preparation tests use synthetic input and do not execute it.

The controlled PHP provider test in `tests/mcp.create.test.js` now exercises four temporary roots in one scenario. A discovers a Converter on B via loopback HTTP, verifies returned preview bytes and saves a generated Work locally. C exports a File Work. D accepts two submissions, permits withdrawal for A, rejects receipt-only moderation, approves C through a scoped curator and renders its title in D’s Folder. A simulated outage preserves D’s edge. Manual reconnect selects the new HTTPS address for an identity-bound snapshot. Removing the reference leaves C’s bytes and A’s generated identity intact. The public HTTPS probes and snapshots use fixtures. This establishes source integration, with no live peer or compiled-network claim.

A disposable browser fixture used the owner panel markup and source module with PHP action helpers, then the PHP-rendered default Folder. It exercised activation, issuance, public submission, withdrawal, a second submission, curator approval and reload. The published link appeared, with empty query, local storage and session storage. This exercised the controls in isolation. The full compiled navigation shell and custom layouts still need verification.

The compiled checks cover the tested flows only. Outage and reconnect still use simulated publisher transport. Production traffic, server resource isolation and recovery are outside these checks.

### Evidence needed before release

| Area | Current evidence | Required before sign-off |
| --- | --- | --- |
| Runtime | The three hashes above passed the four-Node, first-start and packaged Chromium checks. | Repeat for changed artifacts. |
| Editor authentication | All three candidates passed v2 logout and multi-session password change on disposable Nodes. | Verify sensitive cookie handling, private state and legacy retirement policy at the production boundary. |
| Work recovery | All three passed interrupted physical and mounted [Moves](security-architecture.md#move-ownership-and-recovery). | [Copy staging](security-architecture.md#copy-ownership-and-recovery) remains a separate source check. Verify power-loss recovery independently. |
| Hosting | Disposable Apache static rules, loopback TLS and a PHP fixture handler | Confirm the target server denies private metadata, executes only the intended entrypoint, validates TLS and protects secrets and replay state. Recheck [server policy](security-audit.md) for the chosen Apache or Nginx topology. |
| Resources | Application bounds, operator-controlled Converter selection and [native Imagick checks](security-audit.md#native-imagick-rehearsal-on-29-december-2026) | Demonstrate quotas, process isolation and decoder limits on the intended host. Restrict executable PHP to operator-approved code. |
| Migration and rollback | [Code rollback rehearsal](#code-rollback-rehearsal) and [Converter migration](architecture-simplification.md#operator-setup-and-idempotent-migration-procedure) | Inventory clients before disabling compatibility. Verify the previous binary can read current metadata, credentials and pending Host state on an isolated target copy. Rehearse full disaster recovery independently. |

### Code rollback rehearsal

Run the following with a trusted, already installed local image containing PHP CLI, BusyBox or equivalent utilities, and `flock`. The opt-in test creates a disposable Node under the system temporary directory. Only this fixture is mounted. Docker runs without networking and does not pull an image.

```sh
POFF_DEPLOY_TEST_IMAGE=php:8.4-fpm-alpine node_modules/.bin/jest --watchman=false --runInBand tests/deploy-rollback.test.js
```

Verified on 29 December with local image `57e11f3282d8`. The real `publishFile` shell commands run through Docker in place of SSH. A synthetic PHP file is linted and replaced, then restored from the destination-specific backup. Neither marker is executed. The test checks file mode, private staging, sidecar ownership, symlink rejection, an expected-hash conflict, cleanup and a second backup for undo. The PHP source helpers verify that later content and the Node and Host IDs survive. A revoked curator stays denied, the owner can still review the pending submission and its receipt still works. This measures a code-only replacement with the current credential reader.

**Operator procedure**

1. Stop competing deploys. Take a consistent private backup of content, metadata, policies and private state. Record candidate and backup hashes separately. Use disjoint private staging and public directories on the same filesystem. Keep writable staging inaccessible to other users. The release root itself may be an operator-controlled link. Keep it fixed while deploying.
2. Check the previous release against a disposable copy of current data. Confirm it understands the Host audience, pending queue, Work identities and current access policy. For a downgrade that loses any of those, keep the Node offline and prepare a compatible forward fix.
3. For a compatible rollback, verify the proposed backup digest against the trusted deployment record. The CLI `--rollback=/absolute/path/to/backup.bak` selects the previous entrypoint by destination-specific backup name. It makes a new backup of the replaced file. This switch covers one file. Restore any matching attachment or sidecars separately from a reviewed manifest. Preserve current revocations, credentials, pending submissions, Node identity and Work metadata.
4. Before reopening, verify hashes, metadata denial, editor login/logout, revoked credentials, queue access, Work IDs and previews. For a full data loss, reconcile post-backup revocations and submission decisions offline. Where state is uncertain, invalidate restored grants, rotate secrets and reissue access deliberately. An older snapshot alone cannot establish current permissions.

The Linux test uses `stat -c %a` for mode preservation. Release paths get a component check before directory creation and again under the deploy lock. This also works when the remote utilities lack GNU `chmod --reference` and `realpath -m`. Only provide private, absolute backup directories outside the release tree.

The [offline registry rehearsal](security-architecture.md#restoring-a-private-registry) separately covers retiring v2 grants from a stale snapshot. Production SSH behavior, cross-device copies, untrusted concurrent filesystem writers, historical runtime compatibility, full data restoration and reconciliation of decisions after state loss remain unverified.

## Historical source scope correction — 1 December 2026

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

`scripts/runtime/verify-candidate.py` copies an existing `index.php` into two temporary Nodes by default. Add `--four-nodes` for a consumer A, Converter provider B, publisher C and Host D. Only the entrypoint is copied from the candidate. Each Node gets synthetic state, Apache access rules and its own credential registry. The report identifies the candidate bytes by SHA-256. Supply `--sha256` from the approved artifact record for release checks. Both runners verify all copies before starting workers. Without a pin, the runtime runner only compares copies. A matching digest identifies the bytes and provides no assurance about their publisher.

The default mode prepares and removes the fixtures. `--check-config` also runs Apache's syntax check against the temporary configuration. Both modes leave the candidate unexecuted. They can be used to review the setup before a runtime run.

```sh
python3 scripts/runtime/verify-candidate.py --candidate /path/to/candidate/index.php \
  --sha256 "$EXPECTED_SHA256" --four-nodes --check-config --apache /Applications/MAMP/Library/bin/httpd
```

With explicit authorization to execute a trusted candidate, use `--execute` instead of `--check-config` and supply `--php-cgi /path/to/php-cgi`. Use a normal user account and a PHP CGI binary with the extensions required by that candidate. `--apache-modules` can override the module directory. Apache and FastCGI use loopback ports and keep configuration, private state and sessions inside the temporary workspace.

Add `--check-install` to `--execute`. For development and production, omit parent arguments. For the starter, also pass `--parent-url "$MOTHER_URL" --parent-id "$MOTHER_NODE_ID"` from the intended distribution settings. The test inspects the stored link and rendered destination locally without navigating to Mother. The extra installation is reported separately as `install`. It starts with just the copied entrypoint and test web policy after the readiness file is removed. The two visits check the inline profile icon, hidden Apache policy, root Work identity, parent count and absence of a confirmed address registry or editor password file. Existing configured fixtures must not gain a parent link. This is a first-start test under the fixture policy. It does not verify the target server configuration.

Both two- and four-Node execution check public and private paths, Node root selection, editor token separation, discovery and provider-local preview and save during an authorized execution. Four-Node mode adds signed A-to-B preview with local save on A, C export and D moderation through the Host adapter. After curator approval of a File, the runner submits a status request anonymously and with the publisher editor token, curator token and receipt in the editor header. All four must be denied. The Host owner sees Unknown because there is no locally confirmed address. A mismatched Node ID must be rejected without changing the tree. The publisher address is a reserved HTTPS hint. The runner does not fetch it. Outage and manual reconnect remain separate fixture checks.

For four-Node Apache checks, install OpenSSL and Apache SSL support. The runner creates a one-day loopback certificate and private key outside the document root. Only the test HTTP client and A’s PHP process use that certificate for verification. The peer secret is generated in memory for A and B. No system trust changes are required.

`tests/runtime.candidate-preparation.test.js` checks both fixture sizes with inert input. On an unprivileged machine with Apache, php-cgi and OpenSSL, `tests/runtime_candidate_source.py` also runs the Converter and Host assertions against source helpers. The interrupted Move checks run only in the four-Node HTTP runner. B uses loopback Apache and FastCGI with TLS. An untrusted client must fail before A can complete a signed request. D’s metadata denial uses a separate temporary Apache process. A, C and D application calls use CLI fixtures. A bypasses editor login only in the CLI Converter helper. D uses fixture bearer credentials. This test does not execute a compiled candidate or verify browser login.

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
