# PageOff prompt-concator packet

`pageoff-project.txt` is the complete selected project context in the native format of [prompt-concator@1.4.2](https://www.npmjs.com/package/prompt-concator). Attach this text file to the next chat. It contains a project handoff, architecture/security documents, source code and test sources from the current working tree, including uncommitted changes. It is a large context file; a receiving model may need a smaller selection.

`pageoff-project.manifest.json` records branch, HEAD, generation time, included paths, sizes and SHA-256 hashes. The source selection deliberately excludes generated pages/assets, installed dependencies, live Node configuration, auth/key files, fixture data and older concatenated prompts. Test sources and package declarations are included; dependency lockfiles and binary assets are omitted. It is not a runnable project archive.

## Regenerate

Run from the repository root. Install the generator into a disposable directory; the project dependency files remain unchanged:

```sh
packet_tool_dir=$(mktemp -d /tmp/pageoff-prompt-tool.XXXXXX)
npm install --prefix "$packet_tool_dir" --ignore-scripts --no-audit --no-fund prompt-concator@1.4.2
node scripts/prompts/create-project-packet.cjs "$packet_tool_dir/node_modules/prompt-concator"
```

Selection: `scripts/prompts/project-packet.config.json`.
Handoff text: `scripts/prompts/project-packet-prompt.md`.

The recipe uses the package's one-shot API. It does not enable watch, write-back, TextEdit or Git commit mode. Generation does not execute application PHP, run a build or run application tests. Re-running replaces the packet and manifest with the current source snapshot.
