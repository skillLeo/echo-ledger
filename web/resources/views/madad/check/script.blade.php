<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
(() => {
    // Everything works without this. With it a press changes only what it is about, a minute can be heard, and what is half typed is kept.
    const all = () => document.getElementById('all');
    const sound = document.getElementById('sound');
    let saving, last = '', until = 0, busy = false;

    const swap = (html, address) => {
        const next = new DOMParser().parseFromString(html, 'text/html').getElementById('all');
        if (!next) return location.assign(address);
        failed(false);
        all().replaceWith(document.importNode(next, true));
        begin();
    };
    // Without a connection nothing goes: what is typed stays where it is, and is sent again with the next key or press.
    const failed = (is = true, isOut = false) => {
        document.getElementById('failed').hidden = !is || isOut;
        document.getElementById('signed-out').hidden = !is || !isOut;
        if (is) last = '';
    };
    // Signed out meanwhile: trying again can never work. The server says so, or leads to the page where one signs in.
    const call = location.pathname.split('/page')[0];
    const isOut = (answer) => answer.status === 401 || answer.status === 419 || (answer.redirected && !new URL(answer.url).pathname.startsWith(call + '/'));
    const go = (address, options = {}, quiet = false) => {
        if (busy) return;
        busy = true;
        const top = scrollY, sent = options.method === 'POST';
        fetch(address, { credentials: 'same-origin', ...options, headers: { Accept: 'text/html' } }).then((answer) => {
            if (isOut(answer)) return quiet ? null : failed(true, true);
            if (!answer.ok && answer.status !== 422) throw new Error();
            const here = new URL(answer.url);
            return answer.text().then((html) => {
                if (!sent && !quiet) history.replaceState(null, '', here.pathname + here.search);
                else if (sent && answer.redirected) history.replaceState(null, '', here.pathname + here.search);
                swap(html, here.href);
                if (quiet) return;
                scrollTo(0, top);
                const at = document.getElementById('edit') ?? document.querySelector('[data-question]');
                at?.scrollIntoView({ block: 'nearest' });
                (document.querySelector('[aria-invalid="true"]') ?? document.querySelector('#edit input.field'))?.focus({ preventScroll: true });
            });
        }).catch(() => { if (!quiet) failed(); }).finally(() => { busy = false; });
    };

    // What is typed in a line, a moment after the last key, and at once when the tab goes away.
    const half = (form) => {
        const body = new FormData(form);
        body.set('do', 'typed');
        body.set('what', form.dataset.keep);
        return body;
    };
    const text = (form) => JSON.stringify([...new FormData(form)].filter(([name]) => name !== '_token'));
    const keep = (leaves = false) => {
        clearTimeout(saving);
        const form = document.getElementById('edit');
        if (!form || text(form) === last) return;
        last = text(form);
        leaves ? navigator.sendBeacon(form.action, half(form)) : fetch(form.action, { method: 'POST', body: half(form), credentials: 'same-origin', keepalive: true }).then((answer) => { isOut(answer) ? failed(true, true) : answer.status !== 204 ? last = '' : null; }).catch(() => { last = ''; });
    };
    document.addEventListener('input', (event) => {
        if (!event.target.closest('#edit')) return;
        clearTimeout(saving);
        saving = setTimeout(keep, 700);
    });
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') keep(true); });
    addEventListener('pagehide', () => keep(true));

    document.addEventListener('submit', (event) => {
        const form = event.target, button = event.submitter;
        clearTimeout(saving);
        if (form.dataset.gone) return event.preventDefault();
        if (form.hasAttribute('data-go')) { form.dataset.gone = '1'; return; }
        event.preventDefault();
        const body = new FormData(form);
        if (button?.name) body.set(button.name, button.value);
        last = text(form);
        go(form.action, { method: 'POST', body });
    });
    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[data-stay]'), minute = event.target.closest('[data-hear]');
        if (link && !event.metaKey && !event.ctrlKey && !event.shiftKey) {
            event.preventDefault();
            keep();
            go(link.href);
        } else if (minute && sound) {
            const isOn = minute.classList.contains('on');
            stop();
            if (isOn) return;
            until = Number(minute.dataset.end) / 1000 + 0.6;
            minute.classList.add('on');
            sound.currentTime = Math.max(0, Number(minute.dataset.hear) / 1000 - 0.4);
            sound.play().catch(stop);
        }
    });
    // "Copy the notes". The button is there only with a script; without one the text can be marked by hand.
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-copy]');
        const from = button && document.getElementById(button.dataset.copy);
        if (!from) return;
        const done = () => { button.querySelector('span').textContent = button.dataset.done; };
        const byHand = () => { from.focus(); from.select(); if (document.execCommand('copy')) done(); };
        navigator.clipboard ? navigator.clipboard.writeText(from.value).then(done, byHand) : byHand();
    });
    const stop = () => {
        sound?.pause();
        document.querySelectorAll('.minute.on').forEach((one) => one.classList.remove('on'));
    };
    sound?.addEventListener('timeupdate', () => { if (sound.currentTime >= until) stop(); });
    // The browser's Back shows the page as it was left: its button works again.
    addEventListener('pageshow', () => document.querySelectorAll('[data-gone]').forEach((form) => delete form.dataset.gone));

    // While the page is made: look again, but not for a tab that nobody sees.
    let again;
    const begin = () => {
        clearTimeout(again);
        const form = document.getElementById('edit');
        last = form ? text(form) : '';
        document.querySelectorAll('[data-copy]').forEach((button) => { button.hidden = false; });
        const wait = Number(all().dataset.again || 0);
        if (wait) again = setTimeout(() => { document.visibilityState === 'visible' ? go(location.href, {}, true) : null; begin(); }, wait);
    };
    begin();
})();
</script>
