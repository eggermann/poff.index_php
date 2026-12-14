# Progress
## Done
- Initialized project brief.
- Initialized memory bank.
- Reviewed the folder-creation fix diff.
- Verified PHP lint with the MAMP runtime.
- Confirmed the targeted work-folder regression passes.
- Verified the live browser flow creates and shows `stiefring`.
- Added sibling localhost mirror targets for `node-1`, `node-2`, and `pageoff`.
- Created a live `success-story` folder with `note.txt` on `node-2`.
- Verified the live browser sidebar/path shows `success-story`.
- Captured a browser screenshot of the success state.
- Removed duplicated cloned content from `node-1` and `node-2`.
- Verified `node-2` now shows an empty directory index.
- Implemented and tested generic Poff converter offer/discovery protocol.
- Implemented single-file inline upload to provider and returned-result saving.
- Implemented folder bulk conversion for local and remote Poff converters.
- Added local, pageoff.de, and arbitrary-node choices to the folder editor.
- Added converted-only, originals-only, and both visibility policies.
- Added browser-readable image thumbnails to the default folder cards.
- Converted all 16 live HEIC files to PNG; originals remain preserved and hidden.
- Captured a Playwright proof screenshot containing all 16 converted images.
- Verified 166 MCP tests, 16 related UI tests, PHP lint, and diff whitespace.
- Diagnosed production root: duplicated sidebar/tree and folder grid, with a separate 1.65s navigation request on route changes.
- Added a collapsed public navigation, lazy navigation loading, preview response cache, owner-story entry, and regression coverage.
- Rebuilt generated entrypoints after explicit user continuation.
- Fixed a builder-specific literal-PHP rendering defect in the static layout markup, then rebuilt successfully.
- Verified locally: closed public start, Explore work opens navigation, and HRMueller-2 resolves with its `auswahl` folder.
- Verified 18 focused navigation tests, 173 MCP tests, PHP lint, and diff whitespace.
- Corrected the production host guard and placed the owner story inside the layout main retained by the preview loader.
- Deployed the rebuilt index to eggman1 with a matching remote checksum.
- Verified in the public browser: owner story, Explore work, HRMueller-2, and its 11-image `auswahl` folder.
## In Progress
- Navigation renewal is complete locally and on production.
## Next
- Gather owner feedback on the story copy and navigation labels.
- Optionally repair the legacy `npm run deploy` target mapping before the next release.

## Three-Node Pageoff Study
- Loop 1 started with independent targets: `pageoff-artist`, `pageoff-writer`, and `pageoff-curator`.
- Existing Pageoff index will be copied opaquely; generated repo output remains untouched.
- Existing JPEG/TIFF/text works will be copied, not moved.
- Three personas: artist, texter, curator-engineer.
- Created all three MAMP roots with opaque, byte-identical single-file entrypoints.
- Created three visually distinct low-code layouts and populated them with existing JPEG and text works.
- Verified live `.webloc` follow/embed from curator to artist.
- Copied an artist JPEG and writer text into curator with a provenance ledger.
- Copied artist filesystem layout into a curator-owned nested edition and verified it renders independently.
- Centralized build/watcher distribution targets in `BuildConfig.shared.json` and added all three nodes.
- Hid `index.php` from the public content tree and added regression coverage.
- Verified 171 MCP tests, 2 builder tests, PHP/JS syntax, diff whitespace, and zero browser errors.
- Captured and inspected three final 1440×1000 screenshots.

## External Player Study
- Located six physical H.264 MP4 files under `/Users/eggermann/Projekte/dominikeggermann.com/page/Prothagonia`.
- Confirmed each file already has a standard video work config.
- Confirmed folder render context exposes `allVideos`, each with `srcUrl`.
- Confirmed custom folder layouts support HBS, CSS, and JS.
- Confirmed “Copy + paste” copies only the item name into prompt/clipboard.
- Confirmed “Add work → Poff link” creates a link/iframe, not a local media copy.
- Confirmed `export-content` and `import-remote` exist, but no editor UI calls them.
- Confirmed `import-remote` imports remote metadata/links only.
- Player source totals six 448×336 H.264 videos; originals remain untouched.

## External Player Implementation
- Copied all six Prothagonia MP4 files into `/Users/eggermann/Projekte/dominikeggermann.com/page/player`.
- Created a polished folder layout with one autoplaying muted player, clickable queue, previous/next controls, and continuous playlist loop.
- Verified in Playwright that item 1 is playing and a synthetic `ended` event from item 6 returns to item 1.
- Fixed local filesystem layout asset URLs so nested `.layout` CSS/JS resolve against the item path.
- Enabled same-origin folder layout scripts in the fetch-mounted preview.
- Added “Poff work” to Add work with explicit Copy locally, Follow source, and Embed view modes.
- Extended `import-remote` with guarded local copying: public HTTP(S), same source host, redirects disabled, file/count/total limits, safe names, temporary import folder, and no overwrite.
- Added optional looping-player generation for copied video folders.
- Made `export-content` a public read-only interoperability surface for public Poff works.
- Captured `player-local-1440.png` and `external-work-takeover-ui.png`.
- Verified 168/168 MCP tests, 2/2 upload UI tests, 7/7 preview tests, PHP lint, and JS syntax.

## Remote Reference Status Child Boundary
- Confirmed and fixed a resolver bypass for configured remote references below independently marked child Nodes.
- Added regression coverage for no-fetch denial, private-marker non-disclosure, parent-owned success, child-root success, and unchanged parent/child bytes.
- Focused test, PHP lint, and diff whitespace checks pass.
- Full MCP suite: 518 passed, 2 environment failures from Uberspace PHP CLI docroot restrictions on temporary HTTP fixtures.
