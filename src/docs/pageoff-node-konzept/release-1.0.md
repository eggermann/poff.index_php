# PageOff 1.0.2

[Start in English](../../mother/README.md) · [Anleitung auf Deutsch](../../mother/README.de.md) · [Mother](https://pageoff.de/)

## Release notes

1.0.2 shows the remaining login wait in the editor after five failed attempts. Reloading restores the timer. Blocked login requests return HTTP 429 with the remaining seconds in `Retry-After` and `retryAfterSeconds`. Existing passwords and sessions remain valid under their usual expiry rules.

1.0.1 keeps layout links, hidden entries and editing controls out of guest navigation even when the URL requests edit mode. A green menu confirms an authenticated editor session. Folder restrictions still apply. Public Host submissions and Markdown drafts remain available where enabled.

- Publish files and folders with a single PHP entrypoint. The distribution starter adds one removable Mother link on a fresh Node. A connection does not grant access or synchronise data.
- Preview Markdown, edit it with a local Converter and save explicitly. The browser playground keeps edits separate from the public file.
- Use the [Mother layouts](../../mother/) for a newspaper, a file list or a two-player keyboard game. All three retain ordinary links.
- Mount remote Works by identity. Confirm a new HTTPS address manually. Host moderation is off by default. A grant applies only to the selected Host. A receipt may withdraw its own pending submission.
- Editor credentials support expiry and revocation. MCP credentials have separate permissions. The request reader uses bounded chunks, including on PHP 8.2.

Outside this release are cloud storage, online multiplayer, automatic address updates and execution of untrusted PHP.

## Select a file

Use the [GitHub release](https://github.com/eggermann/poff.index_php/releases/tag/v1.0.2). Download the files you need and check their SHA-256 against the published checksums before use. For example, on macOS run `shasum -a 256 index.php`. A checksum detects a different file. Verify the repository and tag separately.

| File | Use |
| --- | --- |
| `index.php` | A new Node with the [pageoff.de](https://pageoff.de/) parent link |
| `standalone.php` | An independent Node or an existing installation. Rename to `index.php` before serving. |
| `setup-editor.php` | Optional first-use CLI helper. Keep it outside the web root. It needs a local filesystem with hard-link support. |
| `SHA256SUMS` | Digests of the downloadable PHP files |

Keep the starter and your installed runtime separate. Never provide a download route that reads the active site entrypoint, private state or operator files.

## Before allowing public traffic

1. Start on loopback. Use PHP 8.4 for the reference installation. Serve a dedicated directory on a PHP-enabled HTTPS host. Keep staging, backups, credential state and logs outside all web roots. Deny direct access before first launch. The PHP development server ignores Apache policy.
2. On Apache 2.4 install the [shared policy](../../includes/node-access-policy.php) with the supplied [installer](../../../build/NodeAccessPolicy.php) on an empty staging directory. From the repository root run `php -r 'require "build/NodeAccessPolicy.php"; BuildNodeAccessPolicy::install($argv[1]);' /absolute/path/to/staging`. Enable the corresponding override permissions, rewrite and authorization modules. For Nginx, configure equivalent rules on the server. Read the [deployment checks](security-audit.md) for subpaths and symlinks.
3. Test through the actual front proxy. Confirm the root executes PHP, intended layout assets load and private metadata, hidden files, backups and secondary PHP handlers are denied. Verify HTTPS, private cookie flags and logout on the target. Keep editor access closed until checks pass. If your host cannot enforce this boundary, keep the Node private.
4. Configure `POFF_AUTH_STATE_DIR` as a persistent private absolute directory outside the web root, owned by the PHP user with mode 0700. Its parent must exist. Temporary state can disappear on restart. Do not share secrets or browser sessions between Nodes. Keep Host off unless moderation is required.
5. Restrict executable Converters to operator-reviewed code. PHP runs in the worker account. Enforce process, upload, memory, disk and decoder quotas on the host. Bound requests at the front proxy. The application's byte and time limits alone do not provide OS isolation. Use separate service accounts for distinct trust boundaries. Review [security evidence](compiled-runtime-verification.md#evidence-needed-before-release) before deciding whether the server fits the workload.
6. Keep a client inventory. Migrate legacy clients to scoped credentials and verify them before retiring compatibility. Follow the [permissions model](permissions-model.md).

## Update and recover

1. Stop writes, drain workers and record the installed hash. Take a consistent private backup including hidden files, layouts, Work sidecars, Node identity, access rules, pending journals, the matching credential directory and any external replay state. Keep a second copy away from this server. Never put a ZIP of a Node under its web root.
2. Rehearse on an isolated copy at the same logical path. Keep networking restricted. Check compatibility with your data and version. Retain the old runtime and digest separately. Update local Converter templates only after reviewing custom changes.
3. Replace only the verified entrypoint by atomic rename on the same filesystem. Preserve permissions and the Node ID. Check the public view, denied private paths, editor login and logout, Work IDs, pending submissions and existing connections before resuming writes.
4. On failure stop writes, preserve the failed state and check code compatibility. Revert only the entrypoint when compatible. If it is incompatible, keep the Node offline until a compatible repair or a consistent data restore succeeds. Never overwrite a newer queue, journal or revocation registry with an older snapshot without reconciliation.
5. For recovery from stale credentials, keep the service offline, revoke restored grants with the [credential CLI](../../../scripts/runtime/auth-credentials.php), rotate affected secrets, reconcile receipts and peer state and discard old sessions. Verify denied old tokens before reopening. A clone meant to run independently requires a separate Node identity.

## Rehearse with disposable data

Use an ordinary local user, an Apache installation with FastCGI modules, php-cgi, Node, Playwright and Chrome. Both files must be trusted and named `index.php` in separate private directories. The tests create synthetic credentials and never need production data.

```sh
python3 -B tests/release_recovery.py --candidate "$NEW" --sha256 "$NEW_SHA" \
  --previous "$OLD" --previous-sha256 "$OLD_SHA" --apache "$HTTPD" --php-cgi "$PHP_CGI"
POFF_BROWSER_CHANNEL=chrome python3 -B tests/release_onboarding.py \
  --candidate "$NEW" --sha256 "$NEW_SHA" --apache "$HTTPD" --php-cgi "$PHP_CGI"
```

The recovery check covers same-path restore with a consistent private snapshot, pending moderation, identity, revoked and active grants, and a single-use receipt. It does not simulate a disk failure or prove every older version compatible. Test the download separately with the expected Mother URL and ID as described in [runtime verification](compiled-runtime-verification.md).
