# PageOff Mother · 1.0 preview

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

Run `npx --no-install jest --watchman=false --runInBand tests/mother-layout.test.js`
from the checkout. The tests use temporary content and the PHP source helpers.
Check the compiled Viewer separately before publication.
