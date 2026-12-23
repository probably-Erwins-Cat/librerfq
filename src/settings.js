(() => {
    const form = document.querySelector('#lrfq-settings');
    const output = document.querySelector('#lrfq-preview');
    const warning = document.querySelector('#lrfq-locked');
    const generate = document.querySelector('#lrfq-generate');
    const seed = document.querySelector('#lrfq-seed');
    let timer,
        revision = 0;
    function preview() {
        clearTimeout(timer);
        const current = ++revision;
        generate.disabled = seed.readOnly =
            seed.dataset.locked === '1' || form.elements.mode.value === 'serial';
        warning.hidden = true;
        output.textContent = '…';
        timer = setTimeout(async () => {
            const data = new FormData(form);
            data.set('action', 'librerfq_preview');
            try {
                const response = await fetch(window.ajaxurl, { method: 'POST', body: data });
                const result = await response.json();
                if (revision !== current) return;
                if (!result.success) throw Error();
                output.textContent = result.data.samples.join('  ·  ');
                warning.hidden = !result.data.locked;
            } catch {
                if (revision === current) output.textContent = output.dataset.invalid;
            }
        }, 300);
    }
    generate.onclick = () => {
        if (seed.dataset.locked === '1') return;
        seed.value = Array.from(crypto.getRandomValues(new Uint8Array(10)), (n) =>
            n.toString(16).padStart(2, '0')
        ).join('');
        preview();
    };
    form.addEventListener('input', preview);
    preview();
})();
