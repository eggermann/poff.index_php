// Runs in the standalone viewer and when navigation mounts a local Work.
// Drafts never enter a form, a URL, persistent storage or the Node editor.
(() => {
    const root = document.currentScript.parentNode.querySelector('[data-markdown-playground]');
    if (!root || root.dataset.ready) return;
    const read = root.querySelector('[data-read]');
    const edit = root.querySelector('[data-try]');
    const download = root.querySelector('[data-download]');
    const original = root.querySelector('[data-original]');
    const draft = root.querySelector('[data-draft]');
    const input = draft.querySelector('textarea');
    const output = draft.querySelector('[data-rendered]');
    const status = draft.querySelector('[data-message]');
    const maxBytes = 256 * 1024;
    let timer;

    // Deliberately limited Markdown for offline drafts. Never interpret user HTML
    // or assign link/image targets, even for relative paths.
    function render(text) {
        const fragment = document.createDocumentFragment();
        let remaining = 12000;
        function add(parent, tag, content) {
            if (--remaining < 0) throw new RangeError();
            const el = document.createElement(tag);
            if (content !== undefined) el.textContent = content;
            parent.append(el);
            return el;
        }

        function inline(parent, line, depth = 0) {
            if (depth > 5) {
                parent.append(line);
                return;
            }
            const tokens = /`([^`\n]+)`|(!?)\[([^\]\n]{1,512})\]\([^)\n]{1,2048}\)|(\*\*|__|~~|\*|_)(?=\S)(.{1,1024}?)\4/g;
            let offset = 0;
            for (const match of line.matchAll(tokens)) {
                parent.append(line.slice(offset, match.index));
                const [, code, image, label, marker, inner] = match;
                if (code !== undefined) {
                    add(parent, 'code', code);
                } else if (label !== undefined) {
                    const span = add(parent, 'span');
                    span.className = 'md-play__reference';
                    if (image) span.append('Bild · ');
                    inline(span, label, depth + 1);
                } else {
                    const tag = marker === '~~' ? 'del' : marker.length === 2 ? 'strong' : 'em';
                    inline(add(parent, tag), inner, depth + 1);
                }
                offset = match.index + match[0].length;
            }
            parent.append(line.slice(offset));
        }

        const lines = text.split('\n');
        if (lines.length > 6001 || lines.some(line => line.length > 16384)) throw new RangeError();
        const cells = line => line.trim().replace(/^\||\|$/g, '').split('|').map(s => s.trim());
        let paragraph, list;
        for (let i = 0; i < lines.length; i++) {
            const line = lines[i];
            const fence = line.match(/^ {0,3}(```|~~~)/);
            const heading = line.match(/^ {0,3}(#{1,6})\s+(.+)$/);
            const item = line.match(/^\s*([-+*]|\d+\.)\s+(.*)$/);
            if (!item) list = null;
            if (!line.trim()) {
                paragraph = null;
                continue;
            }
            if (fence) {
                const start = i + 1;
                while (++i < lines.length && lines[i].trim() !== fence[1]) { /* literal block */ }
                add(add(fragment, 'pre'), 'code', lines.slice(start, i).join('\n'));
            } else if (heading) {
                inline(add(fragment, 'h' + heading[1].length), heading[2]);
            } else if (/^ {0,3}(-{3,}|\*{3,}|_{3,})\s*$/.test(line)) {
                add(fragment, 'hr');
            } else if (item) {
                const type = item[1].endsWith('.') ? 'ol' : 'ul';
                if (list?.localName !== type) list = add(fragment, type);
                inline(add(list, 'li'), item[2]);
            } else if (/^>/.test(line)) {
                inline(add(fragment, 'blockquote'), line.replace(/^> ?/, ''));
            } else if (line.includes('|') && lines[i + 1]?.includes('|')
                && cells(lines[i + 1]).every(cell => /^:?-{3,}:?$/.test(cell))) {
                const table = add(fragment, 'table');
                const row = add(add(table, 'thead'), 'tr');
                for (const cell of cells(line)) inline(add(row, 'th'), cell);
                const body = add(table, 'tbody');
                i++;
                while (lines[i + 1]?.includes('|')) {
                    const tr = add(body, 'tr');
                    for (const cell of cells(lines[++i])) inline(add(tr, 'td'), cell);
                }
            } else {
                if (paragraph) paragraph.append(' ');
                else paragraph = add(fragment, 'p');
                inline(paragraph, line);
                continue;
            }
            paragraph = null;
        }
        return fragment;
    }

    function update() {
        status.textContent = '';
        try {
            if (new Blob([input.value]).size > maxBytes) throw new RangeError();
            output.replaceChildren(render(input.value));
        } catch (error) {
            if (!(error instanceof RangeError)) throw error;
            output.replaceChildren();
            status.textContent = 'Der Entwurf ist für die Vorschau zu groß oder zu komplex. Du kannst ihn weiterhin herunterladen.';
        }
    }

    function setEditing(active) {
        read.setAttribute('aria-pressed', String(!active));
        edit.setAttribute('aria-pressed', String(active));
        original.hidden = active;
        draft.hidden = download.hidden = !active;
        if (active) {
            update();
            root.scrollIntoView({ block: 'start' });
            input.focus({ preventScroll: true });
        }
    }

    const bytes = Uint8Array.from(atob(input.dataset.source), c => c.charCodeAt(0));
    input.value = new TextDecoder().decode(bytes);
    input.removeAttribute('data-source');
    read.addEventListener('click', () => setEditing(false));
    edit.addEventListener('click', () => setEditing(true));
    input.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(update, 100);
    });
    download.addEventListener('click', () => {
        const file = new Blob([input.value], { type: 'text/markdown;charset=utf-8' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(file);
        link.download = (root.dataset.file || 'Entwurf').replace(/\.(?:md|markdown)$/i, '') + '-Kopie.md';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 10000);
    });
    root.dataset.ready = 'true';
    root.querySelector('[data-controls]').hidden = false;
})();
