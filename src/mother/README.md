# PageOff Mother · 1.0

[Deutsch · Mit index.php starten](README.de.md)

**[Download index.php](https://github.com/eggermann/poff.index_php/releases/download/v1.0.2/index.php)** · [Source on GitHub](https://github.com/eggermann/poff.index_php/tree/v1.0.2)

Save `index.php` in an
empty directory, run `php -S 127.0.0.1:8080` there and open
[your local Node](http://127.0.0.1:8080/). Use PHP 8.4 for a local preview.

On first start, open **Mother ↗** in the root folder to visit the parent
Node. This is a regular link Work with tree type `parentlink`. It stores
Mother's original address in `linkUrl` and its public ID in `remoteNodeId`.
Your Node keeps its own identity. The starter makes no automatic request
to Mother and grants no permissions in either direction.

Only a fresh root without a configuration or Node ID gets this link.
If the owner confirms a new address for the same Node ID, the card and
sidebar use it. **Unmount** removes the local link and it stays removed
on subsequent starts. Importing content from Mother is a separate action.

The single file starts the browser. The layouts and examples below are
available separately in [the Mother folder](https://github.com/eggermann/poff.index_php/tree/v1.0.2/src/mother).
Keep the preview on loopback. A public installation also needs web server
rules to protect private data and a separately configured editor login.

## Enable editing

1. Download [setup-editor.php](https://github.com/eggermann/poff.index_php/releases/download/v1.0.2/setup-editor.php) outside the web directory. In the directory that contains the helper, run `php setup-editor.php /path/to/your-node`. Replace the last argument with the folder containing `index.php`. The helper prints a random password once. Store it in your password manager. It writes a private hash file and refuses to replace an existing configuration.
2. Open [the local editor](http://127.0.0.1:8080/?edit=true). On another server append `?edit=true` to your Node URL. Enter your password under **Editor login** and select **Unlock**. The green **Als Editor angemeldet** status confirms you are signed in. Open that menu to upload a Markdown file with **Add work**. The sidebar now includes `.layout`.
3. Open the file. Under **Converter node**, create a local Converter named `convert-text-editor` if it is missing. Return to your file, select **Local converters** and **Convert Text Editor**. Preview the draft, keep **Convert all** off and choose **same as source** and **replace-source-file**. **Convert** saves the original.
4. Disable edit mode and reload the file to check the public view. Preview sends draft text to your own Node. For a browser-only copy, use the Markdown playground.

**Temporarily locked out?** After five failed attempts, the sign-in button shows the remaining minutes and seconds of a 15-minute wait. Reloading or trying again during the wait does not extend it. When the timer ends, sign in again.

Read the [update, backup and hosting guide](https://github.com/eggermann/poff.index_php/blob/v1.0.2/src/docs/pageoff-node-konzept/release-1.0.md) before connecting a public server.

## Explore Mother

Mother is a portable front page for a PageOff Node. It uses three ordinary
layout directories. The Node owns the files and determines which Works appear.

| Open | Presentation | Package relative to Mother |
| --- | --- | --- |
| Mother | Newspaper with linked sections, images and headlines | `.layout` |
| file-system | Directory rows with folder and file icons | `file-system/.layout` |
| bubble-world | Two-player reef and a numbered list of links | `bubble-world/.layout` |

## Use it

Use the contents of `src/mother/` as the content of a fresh PageOff Node
running the matching runtime. Include hidden directories. Keep the Node's
own entrypoint and identity. Open its root Viewer with `?view=1&path=`.
The source folder contains no built runtime. An older runtime may resolve
a nested folder's stylesheet or game script against the wrong directory.

For a section inside an existing Node, copy the whole folder to a new
`mother/` directory and open `?view=1&path=mother`. No special route or
reserved name is required. This README and the short text files are sample
Works. Replace them with your own articles, folders and media.

## Reuse a layout

- A child folder or file inherits the nearest ancestor wrapper. For example,
  `file-system/Archive` uses the file list and `bubble-world/Reef` uses the game.
  A local wrapper takes precedence. Choose Inherit to return to the parent.
- Elsewhere in the same Node, choose the source folder from the editor's
  Layout collection. With Mother at the root, the Bubble World package is
  `bubble-world/.layout`. Inside a section it is `mother/bubble-world/.layout`.
- For a different Node, copy the chosen `.layout` into a fresh destination
  folder, including its template, folder partial, CSS and any script. Review
  scripts before installing. Each Node keeps an independent copy.

## Play Bubble World

Select **Dive in**. Move the mint diver with **W A S D** and the orange
diver with **arrow keys** on one keyboard. Either player can finish alone.
Touch a numbered bubble to mark its link. Collect all bubbles to play again.
**Space** pauses or resumes with the reef focused. **F** toggles fullscreen
where available. Leave the game to follow any link at any time.

The first twelve visible entries get bubbles. All entries remain in the
list, including on touch devices or with JavaScript off. Empty folders
show a message. The game never opens a link automatically or writes scores.
Online multiplayer, touch steering and persistent progress are future work.

## Source checks

For a starter build, set `POFF_PARENT_NODE_URL` to the canonical HTTPS
address of the distributing Node and `POFF_PARENT_NODE_ID` to its public
Node ID before running `npm run build:production`. Omit both for an
unbranded build. Distribute the clean build artifact as an attachment.
Never serve the installed Node's PHP file as a download.

Run `npx --no-install jest --watchman=false --runInBand tests/mother-layout.test.js`
from the checkout. The tests use temporary content and the PHP source helpers.
Check the compiled Viewer separately before publication.
