<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
(() => {
    const form = document.getElementById('send');
    const each = (what, run, where = document) => where.querySelectorAll(what).forEach(run);
    const here = @json($here());

    // WhatsApp opens beside this page. Whoever comes back finds what is known now.
    let left = false;
    document.addEventListener('submit', (event) => {
        const button = event.submitter;
        if ((button && button.getAttribute('formtarget') === '_blank') || event.target.target === '_blank') {
            left = true;
        } else if (event.target.dataset.gone) {
            event.preventDefault();
        } else {
            event.target.dataset.gone = '1';
        }
    });
    document.addEventListener('visibilitychange', () => {
        if (left && document.visibilityState === 'visible') location.replace(here);
    });
    // The browser's Back shows the page as it was left: its buttons work again.
    addEventListener('pageshow', () => each('form', (one) => delete one.dataset.gone));

    if (navigator.clipboard) each('[data-copy]', (button) => {
        button.hidden = false;
        const text = button.querySelector('span'), before = text.textContent;
        button.addEventListener('click', () => navigator.clipboard.writeText(button.dataset.copy).then(() => {
            text.textContent = button.dataset.done;
            setTimeout(() => { text.textContent = before; }, 2000);
        }));
    });
    if (navigator.share) each('[data-share]', (button) => {
        button.hidden = false;
        button.addEventListener('click', () => navigator.share({ text: button.dataset.share }).catch(() => {}));
    });
    if (!form) return;

    const message = form.querySelector('#message'), means = form.querySelector('#means'), locks = form.elements.locks;
    const ready = (language) => form.querySelector(`[data-ready="${language}"]`).textContent;
    const mine = document.documentElement.lang;
    const picked = (id) => {
        const box = form.querySelector(`[name="answers[]"][value="${id}"]`);
        return !box || box.checked;
    };
    let language = form.dataset.lang;

    const draw = () => {
        const how = form.elements.how.value;
        form.dataset.how = how;
        form.dataset.lang = language;
        each('.tab', (tab) => tab.classList.toggle('on', tab.querySelector('input').checked), form);
        each('.person.pick', (person) => person.classList.toggle('on', person.querySelector('input').checked), form);
        each('[data-person]', (part) => { part.hidden = !picked(part.dataset.person); }, form);
        // Enter in a field presses the first button that can be pressed: only those of the chosen way can.
        each('button[data-of]', (button) => { button.type = button.dataset.of === how && !button.hidden ? 'submit' : 'button'; }, form);
        each('[data-digits]', (digits) => {
            const phone = form.querySelector(`[name="phone[${digits.dataset.digits}]"]`), typed = digits.querySelector('input');
            const isKnown = how === 'whatsapp' && phone.value.replace(/\D/g, '').length > 7 && typed.value === '' && typed.getAttribute('aria-invalid') === null;
            digits.hidden = !locks.checked || !picked(digits.dataset.digits) || isKnown;
        }, form);
        each('[data-said]', (said) => { said.textContent = said.closest('[data-see]').dataset.see === language ? message.value : ready(said.closest('[data-see]').dataset.see); }, form);
        means.hidden = language === mine || message.value.trim() !== ready(language).trim();
    };
    form.addEventListener('change', (event) => {
        if (event.target.name === 'language') {
            const isOurs = message.value.trim() === ready(language).trim() || message.value.trim() === '';
            language = event.target.value;
            if (isOurs) message.value = ready(language);
            message.lang = language;
        }
        draw();
    });
    form.addEventListener('input', draw);
    draw();
})();
</script>
