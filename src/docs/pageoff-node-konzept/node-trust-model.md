# PageOff Node Trust Model

Status: working baseline; requires review against every Node API and deployment adapter.

## Separate concepts

| Concept | Meaning | Does not mean |
| --- | --- | --- |
| Node ID | Stable identifier stored in `poff.node.json`. | Verified hostname, owner identity, reachable address, or permission. |
| Address / URL | Current route used to contact a Node. | Durable identity or proof that response came from the intended operator. |
| Work ID | Stable identifier for a Work within a Node. | Public readability, ownership, or executable permission. |
| Discovery | A remote endpoint advertised or entered by a user. | Trust, safety, or authorization. |
| Peer credential | Operator-configured HMAC secret associated with a peer ID. | Editor login, administrator access, or arbitrary Node API rights. |
| Capability offer | Public metadata describing an opt-in Converter operation. | Downloadable code or permission to execute on the consumer. |
| Trusted PHP registry entry | Local operator activation record for a specific `(nodeId, workId)` plus path/hash. | Sandbox or containment from the PHP process account. |

## Trust states

1. **Unknown reference** — URL or identity supplied by user, imported Work, prompt, or remote content. No trust. Validate URL, address, TLS, redirects, response size, content and identity binding before use.
2. **Discovered Node** — responds to a public identity or capability query. Still untrusted. Treat response fields and Works as attacker-controlled.
3. **Connected Node** — saved as a user-selected relationship. Connection is a convenience/reference; it grants no owner or execution authority by itself.
4. **Authenticated peer** — request validates against an explicitly configured peer secret and operation-specific HMAC. Current Converter peer flow also checks method, timestamp, nonce and bounded body. Scope remains only the signed converter operation.
5. **Operator-approved executable** — local operator installs PHP outside public Node root, maps it to stable Node/Work identity and hash, and enables capability. PHP executes with process privileges; this is a trust decision, not a sandbox.

## Current evidence

- `PoffNodeIdentity` creates random `poff_node_<hex>` IDs and writes identity atomically under a filesystem lock.
- Converter authentication maps `X-Poff-Node-Id` to an operator-configured secret, verifies request signature and timestamp, and consumes a nonce before allowing execution.
- Converter offers may be public when the Work capability is explicitly published; provider-supplied code is not copied to the consumer.
- Public Converter offers strip metadata keys that look like credentials and remove configured values/defaults/placeholders from UI fields labeled as secrets. This is name-based filtering only; keep provider secrets in operator-controlled environment/config.
- The transient `converter_preview=1` viewer path requires editor authentication and Edit Mode before rendering local Converter layout code; this preview does not execute the Converter engine. Anonymous requests receive the normal Work view.
- Remote identity resolution, reconnect verification and public remote Work rendering use the shared pinned transport and reject private/reserved addresses. MCP remote-content and remote-presentation also use it, with streamed size limits and redirect refusal. Reconnect stores an address only after HTTPS returns the expected Node ID.
- Authenticated remote presentation permits private-address access only for an exact same-origin local preview (scheme, host, effective port); external origins use pinned public DNS. Request Host/proxy configuration still requires operator verification. AI/model helpers refuse redirects and cap replies at 16 MiB. Configured local-model URLs intentionally permit private hosts and remain an editor/operator trust decision.
- Node ID returned by a remote peer is unverified until bound to an operator decision or cryptographic peer credential. Do not promote a URL host fallback into a trusted identity.
- The local Node-address map is only a reconnect/display convenience, never a credential. Reads and writes reject linked targets and cap the JSON file at 1 MiB and 5,000 entries; entries still require HTTPS URL validation before use.
- AI providers are separate data recipients, not trusted peers. Compact prompt context redacts credential-like Work field/key names and URL userinfo/query values; this is heuristic and does not discover secrets stored under ordinary names or in arbitrary prompt content. Select providers based on the Node data they receive.
- Local filesystem references now resolve through canonical, separator-bounded root checks; MCP tree scan omits symlinks and recursive local folder copy skips child symlinks. Read-only checks on current MAMP returned HTTP 200 for root `poff.config.json` and `.poff-auth.php`; root `.htaccess` is absent, confirming static web-server access bypasses viewer checks on that copy. Build source now installs a managed Apache policy on future output/copy roots; full deploy sends root `.htaccess` through atomic publication with remote-symlink rejection and backup, release deploy adds it only when missing, and index-only deploy skips it. Exact generated policy on disposable Apache 2.4.62 returned 403 for sensitive metadata, `.works`, non-root PHP, and nested `index.php`; root `index.php`, `.layout`, and public content returned 200. Existing MAMP was not rebuilt or changed; production remains unknown. Nginx/AllowOverride and PHP handler behavior in production remain operator checks.
- Streamable HTTP MCP now validates every non-preflight request's Bearer token against `POFF_MCP_EDITOR_AUTH_TOKEN` before MCP dispatch. The same Node-scoped token still grants editor operations inside tools. Browser Origins are denied unless listed exactly in `POFF_MCP_ALLOWED_ORIGINS` (JSON array); CORS responses reflect only that allowlist. Missing server credentials fail closed. The transport middleware is pinned to upstream commit `d2c583302c4d08dea887c7cbae49c767b0ce75b9` because released 3.3.0 lacks this hook. This is a shared, non-expiring credential: password change rotates it, logout cannot revoke a copy. Protect launcher env, verify proxy/tunnel exposure, and move to a released middleware version when available.
- Upload, remote copy and URL-download paths reject server-executable/configuration and active browser-content filenames. Local operator-created PHP Works remain an operator trust boundary, not sandboxed code.
- Remote snapshot, fetched and stored HTML is treated as untrusted and sanitized before local-origin display; sanitizer failure returns no inline HTML. Embedded `srcdoc` and script-capable attributes are removed. This sanitizer is not a sandbox for operator-authored layouts.
- Remote presentation `action=copy` is an explicit authenticated-editor trust transition: remote HBS/CSS/JS is saved into a local layout; non-empty `script.js` requires a separate explicit approval, recorded in Work metadata, and then runs with local Work origin privileges. Current string checks and approval do not sandbox JS. Copy executable presentation only from a Node the operator trusts.
- AI layout generation leaves returned JavaScript visible in the Layout JS editor but excludes it from automatic prompt and history-restore saves. The editor must review and explicitly save the layout before that code runs on public Work pages. This is a review boundary, not code sandboxing.

## Node root trust

Implemented/tested in Builder source: request `base` cannot redefine the Node root. The installation directory or a locally defined `POFF_BASE_DIR` selects the root; never derive that operator constant from HTTP input. `tests/security.node-root.test.js` checks sibling Node and arbitrary-directory attempts with disposable roots. Existing artifacts require a separately authorized update. Webserver policy is shared by build/runtime generation; Apache disposable HTTP evidence and the Nginx release gate are recorded in security-architecture.md.

Authentication lifecycle and independently scoped MCP credentials are specified there as a compatible PROPOSAL; current shared editor bearers still have no expiry or independent revocation. Do not describe the proposal as implemented trust isolation.

## Required invariants

- Reference never implies trust.
- Trust never implies broad permission; every grant names subject, operation, scope and expiry/revocation method.
- Public Work never implies edit or execute authority.
- Peer trust is explicit, per-node, least-privilege and revocable.
- Remote converter result is untrusted data; validate MIME, body, size and provenance before local save.
- Stable identity must survive relocation without allowing a stale or ambiguous identity to execute a different Work.

## Open checks

- Verify `register-node`, `reconnect-node`, node identity and work resolution semantics and all route adapters.
- Specify address change, node ID rotation, cloned Node, key rotation and compromised peer recovery.
- Review trust-on-first-use UI and imported reference behavior.
- Confirm nonce storage is safe and available in supported multi-process/shared-host deployments.
- Confirm no public route treats `nodeId`, provider hostname, or capability metadata as authorization.


Architecture simplification keeps Work pair and address separate throughout catalog, UI, template, request and provenance. Expected-Node mismatch, duplicate pairs, stale/partial references and mismatched returned owner identity fail closed. Legacy fixed-name endpoints cannot claim stable resolution; use the signed root JSON API. Existing reconnect confirms an address hint only; provider selection and credential-origin changes remain explicit, not inferred trust or automatic code installation. Normal owner-template creation/migration defaults unpublished and never rewrites private implementation registry/peer keys. Existing private execution and deployment gates are unchanged.


## Credential lifecycle and Node isolation — 30 November 2026

Editor and MCP v2 credentials are separate audiences in an operator-private, canonical-root/password-bound filesystem registry. Node IDs still name Nodes and grant no authentication; Work metadata/copies/discovery do not carry credential state. MCP read/write/convert/path scopes are checked from the actual current request; a global editor environment credential cannot override a new scoped request. New MCP session IDs belong to one credential and cannot be reused after rotation under a different credential. Converter peer HMAC keys and private implementation activation remain independent.

A Node clone/move does not silently inherit this private root binding. Reauthentication/reprovisioning is explicit; Work moves within the same Node retain their identity and do not rotate credentials. Persistent state must live outside all served roots and be shared consistently by accepting processes. OS/user/process isolation and stale registry backup recovery remain operator responsibilities; trusted PHP running as the same OS account can access that account's state. Read-default scoped MCP is not a content or tenant sandbox, and write credentials remain trusted authoring permissions. See security-architecture.md for migration switches, issuance/rotation/revocation and legacy limitations.
