(() => {
    const root = document.querySelector('.mother-bubbles');
    const reef = root?.querySelector('.reef');
    if (!reef || !reef.hidden) return;
    const links = [...root.querySelectorAll('ol > li > a')].slice(0, 12);
    const canvas = reef.querySelector('canvas');
    const ctx = canvas.getContext('2d');
    if (!links.length || !ctx) return;

    const button = reef.querySelector('button');
    const status = reef.querySelector('[role=status]');
    const keys = new Set();
    const divers = [
        { color: '#72f9de', controls: ['KeyA', 'KeyD', 'KeyW', 'KeyS'] },
        { color: '#ffb064', controls: ['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'] },
    ];
    const pearls = links.map((link, i) => ({
        link, x: 150 + (i % 4) * 180, y: 80 + Math.floor(i / 4) * 96 + (i % 2) * 38,
    }));
    let mode = 'ready';
    let frame;
    let last;

    function reset() {
        divers.forEach((diver, i) => Object.assign(diver, { x: i ? 782 : 58, y: 180, facing: i ? -1 : 1 }));
        for (const pearl of pearls) pearl.link.classList.remove('found');
    }

    function circle(x, y, radius, fill) {
        ctx.fillStyle = fill;
        ctx.beginPath();
        ctx.arc(x, y, radius, 0, Math.PI * 2);
        ctx.fill();
    }

    function draw() {
        const sea = ctx.createLinearGradient(0, 0, 0, 360);
        sea.addColorStop(0, '#118caa');
        sea.addColorStop(.55, '#165187');
        sea.addColorStop(1, '#212055');
        ctx.fillStyle = sea;
        ctx.fillRect(0, 0, 840, 360);
        for (let x = 0; x < 840; x += 8) {
            ctx.fillStyle = '#55e6e9';
            ctx.fillRect(x, 0, 8, 8 + Math.round(2 * Math.sin(x / 32)) * 3);
            ctx.fillStyle = '#181a49';
            ctx.fillRect(x, 340 + Math.round(3 * Math.cos(x / 48)) * 4, 8, 36);
        }
        for (let i = 0; i < 38; i++) {
            circle((i * 197) % 840, 18 + (i * 83) % 308, 1 + i % 3, '#cbffff44');
            ctx.fillStyle = ['#3577a0', '#17a197', '#286586'][i % 3];
            for (let j = 0; j < 3 + (i * 7) % 9; j++) {
                ctx.fillRect((i * 149) % 840 + Math.round(Math.sin(j / 2)) * 5, 354 - j * 6, 8, 6);
            }
        }
        ctx.textAlign = 'center';
        ctx.font = 'bold 22px monospace';
        pearls.forEach(({ x, y, link }, i) => {
            if (link.classList.contains('found')) return;
            circle(x, y, 29, '#b8fbff');
            circle(x, y, 26, '#185b90');
            circle(x, y + 3, 21, '#236baf');
            circle(x - 12, y - 16, 5, 'white');
            ctx.fillStyle = 'white';
            ctx.fillText(String(i + 1), x, y + 8);
        });
        divers.forEach(({ x, y, facing, color }, i) => {
            ctx.save();
            ctx.translate(Math.round(x), Math.round(y));
            ctx.scale(facing, 1);
            ctx.fillStyle = color;
            ctx.fillRect(-28, -10, 12, 8);
            ctx.fillRect(-28, 4, 12, 8);
            circle(0, 0, 21, color);
            circle(6, -2, 14, '#17163a');
            circle(10, -5, 5, 'white');
            ctx.restore();
            ctx.fillStyle = color;
            ctx.font = 'bold 15px monospace';
            ctx.fillText('P' + (i + 1), x, y > 45 ? y - 29 : y + 39);
        });
    }

    function change(next) {
        mode = next;
        keys.clear();
        cancelAnimationFrame(frame);
        button.textContent = { playing: 'Pause', paused: 'Resume', won: 'Play again' }[mode];
        if (mode === 'playing') {
            last = performance.now();
            frame = requestAnimationFrame(tick);
        }
    }

    function step(seconds) {
        const axis = (minus, plus) => Number(keys.has(plus)) - Number(keys.has(minus));
        for (const diver of divers) {
            const [left, right, up, down] = diver.controls;
            const dx = axis(left, right);
            const dy = axis(up, down);
            const speed = seconds * 225 / (Math.hypot(dx, dy) || 1);
            if (dx) diver.facing = dx;
            diver.x = Math.max(30, Math.min(810, diver.x + speed * dx));
            diver.y = Math.max(25, Math.min(335, diver.y + speed * dy));
            for (const { x, y, link } of pearls) {
                if (link.classList.contains('found') || Math.hypot(diver.x - x, diver.y - y) > 48) continue;
                link.classList.add('found');
                const count = links.filter(a => a.classList.contains('found')).length;
                status.textContent = count + ' / ' + links.length + ' · ' + link.textContent;
                if (count === links.length) {
                    status.textContent += ' · Reef complete!';
                    change('won');
                    return;
                }
            }
        }
    }

    function tick(now) {
        if (!canvas.isConnected) return;
        step(Math.max(0, Math.min(.05, (now - last) / 1000)));
        last = now;
        draw();
        if (mode === 'playing') frame = requestAnimationFrame(tick);
    }

    function toggle() {
        if (mode === 'won') reset();
        if (mode === 'ready' || mode === 'won') status.textContent = '0 / ' + links.length + ' · Swim to the numbers.';
        change(mode === 'playing' ? 'paused' : 'playing');
        if (mode === 'playing') canvas.focus({ preventScroll: true });
        draw();
    }

    button.addEventListener('click', toggle);
    canvas.addEventListener('keydown', event => {
        if (event.altKey || event.ctrlKey || event.metaKey) return;
        if (event.code === 'Space') {
            event.preventDefault();
            if (!event.repeat) toggle();
        } else if (event.code === 'KeyF' && !event.repeat && document.fullscreenEnabled) {
            if (document.fullscreenElement) document.exitFullscreen();
            else canvas.requestFullscreen().catch(() => {});
        } else if (divers.some(diver => diver.controls.includes(event.code))) {
            event.preventDefault();
            if (mode === 'playing') keys.add(event.code);
        }
    });
    canvas.addEventListener('keyup', event => keys.delete(event.code));
    canvas.addEventListener('blur', event => {
        if (event.relatedTarget === button) return;
        if (mode === 'playing') change('paused');
    });
    reef.hidden = false;
    reset();
    draw();

    // Expose deterministic controls only on the opt-in test page.
    if (canvas.hasAttribute('data-game-test')) {
        window.render_game_to_text = () => JSON.stringify({
            mode, coordinates: 'top left, x right, y down', divers,
            bubbles: pearls.map(({ x, y, link }) => ({ x, y, found: link.classList.contains('found') })),
        });
        window.advanceTime = ms => {
            for (let t = 0; mode === 'playing' && t < ms; t += 1000 / 60) {
                step(Math.min(1 / 60, (ms - t) / 1000));
            }
            last = performance.now();
            draw();
        };
    }
})();
