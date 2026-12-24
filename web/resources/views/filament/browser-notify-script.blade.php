{{-- The console's browser notifications (App\Services\BrowserNotifications, PARITY 95): asks the server every 30 seconds (the notices.browser route) and shows each new item once as the browser's own notification. Plain script, no tags: the console's pages carry it while they are on (filament.browser-notify), and Settings runs it when they are turned on. --}}
(() => {
    if (window.elBrowserNotify) return;
    // routes/web.php notices.browser; BrowserNotificationsTest checks they match.
    const url = '/notices/browser';
    const every = 30000;
    const shown = new Set();
    let since = null;
    let timer = null;
    const minutes = (hhmm) => { const [h, m] = String(hhmm).split(':').map(Number); return h * 60 + m; };
    // The apps' rule (activity.rs in_quiet_hours), on this computer's clock: from = to is all day; across midnight wraps.
    const quietNow = (q) => {
        if (! q) return false;
        const d = new Date();
        const now = d.getHours() * 60 + d.getMinutes();
        const from = minutes(q.from);
        const to = minutes(q.to);
        return from === to ? true : (from < to ? now >= from && now < to : now >= from || now < to);
    };
    const show = (data) => {
        // What is already there when the page opens is in the bell: only what comes after it shows.
        if (since === null) {
            since = data.now;
            data.items.forEach((i) => shown.add(i.tag));
            return;
        }
        const fresh = data.items.filter((i) => ! shown.has(i.tag) && i.at >= since).reverse();
        fresh.forEach((i) => shown.add(i.tag));
        if (! fresh.length || ! ('Notification' in window) || Notification.permission !== 'granted' || quietNow(data.quiet)) return;
        fresh.forEach((i) => {
            // The tag is the item's: a second console tab showing the same one replaces it, without a second sound.
            const n = new Notification(i.title, { body: i.body, tag: i.tag, silent: ! data.sounds, lang: document.documentElement.lang || '', dir: 'auto' });
            n.onclick = () => { window.focus(); n.close(); window.location.assign(i.url); };
        });
    };
    const stop = () => {
        window.clearInterval(timer);
        document.removeEventListener('visibilitychange', onVisible);
        window.elBrowserNotify = null;
    };
    // Null: turned off (here or in another tab), so this page stops asking. Anything but JSON (signed out, too many
    // checks, offline) changes nothing: the next check tries again.
    const read = () => fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
        .then((r) => (r.ok && String(r.headers.get('content-type') || '').includes('application/json') ? r.json() : undefined))
        .then((data) => {
            if (data === null) stop();
            else if (data && Array.isArray(data.items)) show(data);
        }, () => undefined);
    // A tab in the background is checked at most once a minute by the browser; coming back checks at once.
    const onVisible = () => { if (document.visibilityState === 'visible') read(); };
    window.elBrowserNotify = read;
    timer = window.setInterval(read, every);
    document.addEventListener('visibilitychange', onVisible);
    read();
})();
