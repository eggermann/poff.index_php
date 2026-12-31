// Shared by the Work Editor, local navigation and the standalone folder viewer.
export function bindHostPanel(panel, editorToken = null) {
    if (!panel) return;
    const field = key => panel.querySelector('[data-field="' + key + '"]');
    const action = key => panel.querySelector('[data-action="' + key + '"]');
    const output = panel.querySelector('output');
    const proof = panel.querySelector('[data-proof]');
    const review = panel.querySelector('[data-review]');
    const owner = typeof editorToken === 'function';
    const path = panel.dataset.path;
    let hostId = panel.dataset.hostId;
    let pending = '';
    let generation = 0;
    let grantId = null;

    async function request(operation, id) {
        const body = { path, hostId, operation };
        const headers = { 'Content-Type': 'application/json' };
        if (owner) {
            const token = editorToken();
            if (token) headers['X-Poff-Editor-Auth'] = token;
            if (operation === 'configure') body.mode = field('mode').value;
            if (operation === 'revoke') body.credentialId = id;
        } else if (operation === 'submit') {
            for (const key of ['title', 'url', 'nodeId', 'kind', 'workId']) body[key] = field(key).value.trim();
            if (body.kind === 'node') body.workId = '';
        } else if (operation === 'withdraw') {
            headers['X-Poff-Receipt'] = field('receipt').value.trim();
        } else {
            const token = field('curator').value.trim();
            if (!token) throw new Error('Enter a curator token.');
            headers['X-Poff-Curator'] = token;
        }
        if (id && operation !== 'revoke') body.id = id;
        const url = new URL(window.location.href);
        url.search = '?edit=host';
        url.hash = '';
        const response = await fetch(url, {
            method: 'POST', headers, credentials: owner ? 'same-origin' : 'omit',
            redirect: 'error', body: JSON.stringify(body),
        });
        const data = await response.json();
        if (!response.ok || !data.ok) throw new Error(data.error || 'Host request failed.');
        return data;
    }

    function render(data) {
        review.replaceChildren();
        const active = data.mode !== 'OFF';
        if (owner) {
            hostId = data.hostId;
            field('mode').value = data.mode;
            field('mode').disabled = action('configure').disabled = false;
            action('issue').hidden = !active;
        }
        if (!active) return;
        function group(label, items, actions) {
            const heading = document.createElement('h4');
            heading.textContent = label + ' (' + items.length + ')';
            review.append(heading);
            for (const item of items) {
                const row = document.createElement('div');
                row.textContent = item.title
                    ? [item.title, item.url, item.nodeId, item.workId].filter(Boolean).join(' · ')
                    : item.id + ' · expires ' + new Date(item.expiresAt * 1000).toLocaleString();
                for (const key of actions) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.textContent = key === 'remove' ? 'Remove link' : key[0].toUpperCase() + key.slice(1);
                    button.dataset.action = key;
                    button.dataset.id = item.id;
                    row.append(button);
                }
                review.append(row);
            }
        }
        if (owner) group('Curators', data.curators, ['revoke']);
        group('Pending', data.pending, ['approve', 'reject']);
        group('Published', data.entries, ['remove']);
    }

    async function run(operation, id) {
        if (pending || !panel.open) return;
        // The old queue may still contain clickable actions during a refresh.
        // Only show actions for the latest completed review.
        if (operation === 'inspect') review.replaceChildren();
        pending = operation;
        const started = generation;
        const receipt = operation === 'withdraw' ? field('receipt').value.trim() : '';
        const current = () => started === generation && panel.open && panel.isConnected;
        panel.setAttribute('aria-busy', 'true');
        output.textContent = operation === 'submit' || operation === 'issue'
            ? 'Keep this panel open to receive your private code.' : 'Working…';
        try {
            const data = await request(operation, id);
            if (!current()) return;
            if (data.token || data.receipt) {
                grantId = data.credential?.id ?? null;
                const secret = document.createElement('span');
                secret.textContent = data.token || data.receipt;
                proof.replaceChildren((data.token ? 'Curator token' : 'Withdrawal receipt') +
                    ' · copy now and keep private for 7 days: ', secret);
            }
            if (operation === 'submit' || operation === 'withdraw') {
                output.textContent = { approved: 'Published. Reload the folder to see it.',
                    pending: 'Awaiting review for up to 7 days.', withdrawn: 'Submission withdrawn.' }[data.status];
                if (operation === 'withdraw') {
                    if (proof.lastElementChild?.textContent === receipt) proof.textContent = '';
                    if (field('receipt').value.trim() === receipt) field('receipt').value = '';
                }
            } else {
                if (operation === 'revoke' && id === grantId) proof.textContent = '';
                const snapshot = operation === 'inspect' ? data : await request('inspect');
                if (!current()) return;
                if (owner && grantId && !snapshot.curators.some(item => item.id === grantId)) {
                    grantId = null;
                    proof.textContent = '';
                }
                render(snapshot);
                output.textContent = operation === 'inspect' ? '' : 'Saved.';
            }
        } catch (error) {
            if (!current()) return;
            review.replaceChildren();
            output.textContent = error.message;
        } finally {
            panel.removeAttribute('aria-busy');
            pending = '';
            // Reopening while the previous request was pending skipped the normal refresh.
            if (owner && started !== generation && panel.open && panel.isConnected) run('inspect');
        }
    }

    panel.addEventListener('click', event => {
        const button = event.target.closest('button[data-action]');
        if (button) run(button.dataset.action, button.dataset.id);
    });
    panel.addEventListener('toggle', () => {
        if (!panel.open) {
            generation++;
            grantId = null;
            review.replaceChildren();
            proof.textContent = output.textContent = '';
            if (!owner) field('curator').value = field('receipt').value = '';
        } else if (owner) run('inspect');
    });
    if (!owner) {
        field('kind').addEventListener('change', () => {
            field('workId').disabled = field('kind').value === 'node';
        });
        const curator = field('curator');
        function clearReview() {
            review.replaceChildren();
            if (pending !== 'submit' && pending !== 'withdraw') {
                generation++;
                output.textContent = '';
            }
        }
        curator.addEventListener('input', clearReview);
        const section = curator.closest('details');
        section.addEventListener('toggle', () => {
            if (!section.open) {
                curator.value = '';
                clearReview();
            }
        });
    }
}
