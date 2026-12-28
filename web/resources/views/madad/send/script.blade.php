<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
(() => {
    const form = document.getElementById('send');
    const each = (what, run, where = document) => where.querySelectorAll(what).forEach(run);
    const here = @json($here()), inWindow = @json($inWindow);

    // WhatsApp opens beside this page, and only when the server said yes; else this page says what is wrong. On a phone the app comes
    // over this page: the press itself must lead there, or the browser holds the app back. Whoever comes back finds what is known now.
    let left = false;
    const isPhone = matchMedia('(pointer: coarse)').matches;
    const isBeside = (form, button) => (button?.getAttribute('formtarget') ?? form.target) === '_blank';
    const beside = (form, button) => {
        const tab = window.open('', '_blank'), body = new FormData(form);
        if (button?.name) body.set(button.name, button.value);
        fetch(form.action, { method: 'POST', body, headers: { Accept: 'application/json' } }).then((answer) => answer.ok ? answer.json() : Promise.reject()).then(({ open }) => {
            if (!tab) {
                location.assign(open);
                // A window of the app hands that address to the browser and stays here: it shows what is known now.
                if (inWindow) setTimeout(() => location.replace(here), 1500);
                return;
            }
            tab.opener = null;
            tab.location.replace(open);
            location.replace(here);
        }).catch(() => {
            tab?.close();
            onThisPage(form, button);
        });
    };
    // The same press on this page: the server's answer to it is a page that says why, with everything that was typed.
    const onThisPage = (form, button) => {
        if (button?.name) form.append(Object.assign(document.createElement('input'), { type: 'hidden', name: button.name, value: button.value }));
        form.target = '';
        form.submit();
    };
    document.addEventListener('submit', (event) => {
        const form = event.target, button = event.submitter;
        if (form.dataset.gone) return event.preventDefault();
        form.dataset.gone = '1';
        if (!isBeside(form, button)) return;
        event.preventDefault();
        left = isPhone;
        if (isPhone) sessionStorage.setItem('madad-left', here);
        (isPhone ? onThisPage : beside)(form, button);
    });
    document.addEventListener('visibilitychange', () => {
        if (left && document.visibilityState === 'visible') location.replace(here);
    });
    // The browser's Back shows the page as it was left: its buttons work again, and after WhatsApp it shows what is known now.
    addEventListener('pageshow', (event) => {
        const isBack = event.persisted || performance.getEntriesByType('navigation')[0]?.type === 'back_forward', wasLeft = sessionStorage.getItem('madad-left') === here;
        sessionStorage.removeItem('madad-left');
        if (isBack && wasLeft) return location.replace(here);
        each('form', (one) => delete one.dataset.gone);
    });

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
