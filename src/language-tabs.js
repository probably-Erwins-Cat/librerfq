document.querySelectorAll('[data-lrfq-language-tabs]').forEach((card) => {
    const tabs = Array.from(card.querySelectorAll('[role="tab"]'));
    const select = (tab) => {
        tabs.forEach((link) => {
            const active = link === tab;
            link.setAttribute('aria-selected', String(active));
            link.tabIndex = active ? 0 : -1;
            document.getElementById(link.getAttribute('aria-controls')).hidden = !active;
        });
    };
    tabs.forEach((tab, index) => {
        tab.addEventListener('click', (event) => {
            event.preventDefault();
            select(tab);
        });
        tab.addEventListener('keydown', (event) => {
            const positions = {
                ArrowLeft: (index + tabs.length - 1) % tabs.length,
                ArrowRight: (index + 1) % tabs.length,
                Home: 0,
                End: tabs.length - 1,
            };
            if (!(event.key in positions)) return;
            event.preventDefault();
            const next = tabs[positions[event.key]];
            select(next);
            next.focus();
        });
    });
    if (tabs.length) select(tabs[0]);
});

document.querySelectorAll('.lrfq-missing-link').forEach((link) => {
    link.addEventListener('click', (event) => {
        const target = document.getElementById(link.hash.slice(1));
        if (!target) return;
        event.preventDefault();
        const panel = target.closest('[role="tabpanel"]');
        if (panel && panel.hidden) document.getElementById(panel.getAttribute('aria-labelledby')).click();
        for (let parent = target.parentElement; parent; parent = parent.parentElement) {
            if (parent.tagName === 'DETAILS') parent.open = true;
        }
        target.focus({ preventScroll: true });
        target.scrollIntoView({ block: 'center', inline: 'nearest' });
    });
});

const draftForm = document.getElementById('lrfq-draft-form');
const finalizeForm = document.getElementById('lrfq-finalize-form');
if (draftForm && finalizeForm) {
    const confirm = finalizeForm.querySelector('input[name="confirm"]');
    const button = finalizeForm.querySelector('button[value="freeze"]');
    const notice = finalizeForm.querySelector('[data-lrfq-unsaved]');
    const savedReady = !button.disabled;
    const snapshot = () => new URLSearchParams(new FormData(draftForm)).toString();
    const saved = snapshot();
    const update = () => {
        const dirty = snapshot() !== saved;
        confirm.disabled = button.disabled = !savedReady || dirty;
        if (confirm.disabled) confirm.checked = false;
        notice.hidden = !dirty;
    };
    draftForm.addEventListener('input', update);
    draftForm.addEventListener('change', update);
    finalizeForm.addEventListener('submit', (event) => {
        update();
        if (button.disabled) event.preventDefault();
    });
    window.addEventListener('pageshow', update);
    update();
}
