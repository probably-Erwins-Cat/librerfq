(() => {
    const toggle = document.getElementById('lrfq-different');
    const shipping = document.getElementById('lrfq-shipping');
    if (!toggle || !shipping) return;
    function syncAddress() {
        shipping.hidden = shipping.disabled = !toggle.checked;
    }
    toggle.addEventListener('change', syncAddress);
    window.addEventListener('pageshow', syncAddress);
    syncAddress();
    toggle.form.addEventListener('submit', () => {
        toggle.form.querySelector('button[type=submit]').disabled = true;
    });
    window.addEventListener('pageshow', () => {
        toggle.form.querySelector('button[type=submit]').disabled = false;
    });
})();
