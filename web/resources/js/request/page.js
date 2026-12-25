// A request link's page as a message (share/request-message.blade.php): the message, voice notes, screenshots and
// files, the sender's name and email; then Review and send, the parts uploading one by one with their progress, and
// "Sent." with Send more. A send that stopped (a dropped connection, a busy server) goes on from where it was.
import { messageEditor } from './editor.js';
import { DRAFT_KEY, dropOldDrafts, fill as fillIn, shownName } from './message-core.js';
import { attachments } from './files.js';
import { SendError, sendKey, sender } from './send.js';
import { voiceNotes } from './voice.js';
import { clock } from './voice-core.js';

const root = document.getElementById('request');
if (root) {
    const config = JSON.parse(root.dataset.config);
    const words = JSON.parse(root.dataset.words);
    const w = words.steps;
    const fill = (text, values) => fillIn(text, values, document.dir === 'rtl');
    const size = (bytes) => window.ElSizeCore.size(bytes);
    const $ = (selector) => root.querySelector(selector);
    const steps = Object.fromEntries(Array.from(root.querySelectorAll('[data-step]'), (el) => [el.dataset.step, el]));
    const name = $('[name="sender_name"]');
    const email = $('[name="sender_email"]');
    const api = sender(config);
    let parts = [];
    let key = null;
    let sending = false;
    let turnstileToken = null;
    // A part already uploaded is not uploaded again after Edit (the server would take it as a new one).
    const uploaded = new WeakMap();

    try {
        dropOldDrafts(window.localStorage, Date.now());
    } catch {
        // A browser that blocks this page's storage keeps no draft.
    }
    const message = messageEditor(root, { words: words.message, limit: config.messageMaxChars ?? 20000, draftKey: DRAFT_KEY + location.pathname, onPictures: (files) => files$.add(files, 'screenshot') });
    const voice = voiceNotes(root, { words: words.voice, maxSeconds: config.voiceMaxSeconds ?? 1800 });
    // While the server cannot measure voice notes it takes none, so the page offers none.
    if (config.voiceNotes === false) root.querySelector('.rq-voice-part').hidden = true;
    const files$ = attachments(root, { words: words.files, config, count: () => voice.notes().length + files$.items().length });

    function show(step) {
        Object.entries(steps).forEach(([id, el]) => { el.hidden = id !== step; });
        const title = steps[step].querySelector('.rq-step-title');
        (title ?? steps[step]).focus?.();
        window.scrollTo({ top: 0 });
    }

    function problem(where, text) {
        const box = $(where);
        box.textContent = text;
        box.hidden = !text;
    }

    // Review: everything that will go, as it will go.
    function review() {
        problem('.rq-compose-alert', '');
        problem('.rq-you-alert', '');
        if (voice.recording()) return problem('.rq-compose-alert', w.stillRecording);
        if (message.isEmpty() && !voice.notes().length && !files$.items().length) return problem('.rq-compose-alert', w.nothing);
        if (config.nameRequired && !name.value.trim()) return fieldProblem(name, w.nameRequired);
        if (config.emailRequired && !email.value.trim()) return fieldProblem(email, w.emailRequired);
        if (email.value.trim() && !email.checkValidity()) return fieldProblem(email, w.emailInvalid);
        if (voice.notes().length + files$.items().length > config.maxFiles) return problem('.rq-compose-alert', fill(words.files.tooMany, { count: config.maxFiles }));

        parts = [
            ...voice.notes().map((note) => ({ file: note.file, kind: 'voice_note', seconds: note.seconds, label: [note.name, clock(Math.round(note.seconds))] })),
            ...files$.items().map((item) => ({ file: item.file, kind: item.kind, url: item.url, label: [shownName(item.file.name), size(item.file.size)] })),
        ].map((part) => ({ ...part, uploadId: uploaded.get(part.file) ?? null }));
        key = sendKey();
        const list = $('.rq-review');
        list.replaceChildren();
        const entry = (title, build) => {
            const group = document.createElement('div');
            const dt = document.createElement('dt');
            dt.textContent = title;
            const dd = document.createElement('dd');
            build(dd);
            group.append(dt, dd);
            list.appendChild(group);
        };
        entry(w.message, (dd) => {
            if (message.isEmpty()) {
                dd.textContent = w.noMessage;
                dd.className = 'rq-none';
                return;
            }
            const preview = document.createElement('div');
            preview.className = 'rq-prose rq-review-message';
            // Built from the editor's own nodes (no HTML parsing); links show but do not open from here.
            preview.appendChild(message.fragment());
            preview.querySelectorAll('a').forEach((a) => a.removeAttribute('href'));
            dd.appendChild(preview);
        });
        const lines = (dd, items) => items.forEach((item) => {
            const line = document.createElement('span');
            line.className = 'rq-review-line';
            const [what, much] = item.label;
            const label = document.createElement('bdi');
            label.textContent = what;
            const amount = document.createElement('bdi');
            amount.dir = 'ltr';
            amount.textContent = much;
            line.append(label, ' · ', amount);
            dd.appendChild(line);
        });
        const notes = parts.filter((p) => p.kind === 'voice_note');
        const shots = parts.filter((p) => p.kind === 'screenshot');
        const others = parts.filter((p) => p.kind === 'file');
        if (notes.length) entry(w.voiceNotes, (dd) => lines(dd, notes));
        if (shots.length) entry(w.screenshots, (dd) => shots.forEach((shot) => {
            const img = document.createElement('img');
            img.className = 'rq-review-shot';
            img.src = shot.url;
            img.alt = shot.file.name;
            dd.appendChild(img);
        }));
        if (others.length) entry(w.files, (dd) => lines(dd, others));
        entry(w.from, (dd) => {
            const who = [name.value.trim(), email.value.trim()].filter(Boolean).join(' · ');
            dd.textContent = who || w.noName;
            dd.dir = 'auto';
            if (!who) dd.className = 'rq-none';
        });
        if (parts.length) {
            const total = document.createElement('p');
            total.className = 'rq-total';
            const bytes = parts.reduce((sum, p) => sum + p.file.size, 0);
            total.textContent = parts.length === 1 ? fill(w.totalOne, { size: size(bytes) }) : fill(w.total, { count: parts.length, size: size(bytes) });
            list.appendChild(total);
        }
        problem('.rq-review-alert', '');
        turnstile();
        show('review');
    }

    function fieldProblem(input, text) {
        problem('.rq-you-alert', text);
        input.setAttribute('aria-invalid', 'true');
        input.focus();
    }
    [name, email].forEach((input) => input.addEventListener('input', () => input.removeAttribute('aria-invalid')));

    // Cloudflare's check that the sender is a person, when the server has its keys: once, in the review.
    function turnstile() {
        if (!config.turnstileSiteKey || turnstileToken) return;
        const box = $('.rq-turnstile');
        if (box.childElementCount) return window.turnstile?.reset();
        const render = () => window.turnstile.render(box, { sitekey: config.turnstileSiteKey, callback: (token) => { turnstileToken = token; }, 'expired-callback': () => { turnstileToken = null; } });
        if (window.turnstile) return render();
        const script = document.createElement('script');
        script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
        script.nonce = document.querySelector('script[nonce]')?.nonce ?? '';
        script.onload = render;
        document.head.appendChild(script);
    }

    // Sending: each part not sent yet, then the submission.
    async function send() {
        if (sending) return;
        if (config.turnstileSiteKey && !turnstileToken && !api.started()) return problem('.rq-review-alert', w.humanWait);
        sending = true;
        show('sending');
        steps.sending.querySelector('.rq-step-title').textContent = w.sendingTitle;
        problem('.rq-sending-alert', '');
        $('.rq-sending-actions').hidden = true;
        const progress = $('.rq-progress');
        if (!progress.children.length) {
            parts.forEach((part) => {
                const li = root.querySelector('#rq-progress-row').content.firstElementChild.cloneNode(true);
                li.querySelector('.rq-progress-name').textContent = shownName(part.file.name);
                li.querySelector('.rq-progress-state').textContent = w.waiting;
                part.row = li;
                progress.appendChild(li);
            });
        }
        try {
            if (!api.started()) await api.begin(turnstileToken);
            for (const part of parts) {
                if (part.uploadId) {
                    part.row.querySelector('.rq-progress-state').textContent = w.sent;
                    part.row.classList.add('done');
                    continue;
                }
                const state = part.row.querySelector('.rq-progress-state');
                const bar = part.row.querySelector('.rq-bar > span');
                part.uploadId = await api.upload(part, (share) => {
                    state.textContent = fill(w.sending, { percent: `${Math.round(share * 100)}%` });
                    bar.style.width = Math.round(share * 100) + '%';
                });
                uploaded.set(part.file, part.uploadId);
                state.textContent = w.sent;
                part.row.classList.add('done');
            }
            const data = await api.submit({
                message_html: message.html(),
                sender_name: name.value.trim() || null,
                sender_email: email.value.trim() || null,
                upload_ids: parts.map((part) => part.uploadId),
            }, key);
            sent(data);
        } catch (error) {
            failed(error instanceof SendError ? error : new SendError(0, {}));
        } finally {
            sending = false;
        }
    }

    function failed(error) {
        if (error.code === 'already_sent') return sent({ files: parts.length });
        const back = ['message_too_long', 'validation_failed', 'empty_submission'].includes(error.code);
        const text = {
            offline: w.offline,
            storage_full: w.storageFull,
            rate_limited: w.rateLimited,
            message_too_long: fill(w.tooLong, { limit: Number(error.json.limit ?? config.messageMaxChars ?? 20000).toLocaleString('en-US') }),
            voice_note_too_long: fill(w.voiceTooLong, { minutes: error.json.limit_minutes ?? Math.round((config.voiceMaxSeconds ?? 1800) / 60) }),
            turnstile_failed: w.humanCheck,
            voice_unreadable: w.voiceUnreadable,
            send_token_invalid: w.reopen,
            not_found: w.gone,
            empty_submission: w.nothing,
        }[error.code] ?? (error.status >= 500 ? w.serverTrouble : error.status === 0 ? w.offline : serverWords(error));
        if (error.code === 'turnstile_failed') {
            turnstileToken = null;
            window.turnstile?.reset();
            show('review');
            return problem('.rq-review-alert', text);
        }
        // A send that ended is not taken further: the page has to be opened again.
        if (error.code === 'send_token_invalid') api.forget();
        if (error.code === 'validation_failed') {
            const errors = error.json.errors ?? {};
            show('compose');
            if (errors.sender_email) return fieldProblem(email, w.emailInvalid);
            return fieldProblem(name, w.nameRequired);
        }
        if (back) {
            show('compose');
            return problem('.rq-compose-alert', text);
        }
        problem('.rq-sending-alert', text);
        steps.sending.querySelector('.rq-step-title').textContent = w.stoppedTitle;
        parts.filter((part) => part.row && !part.uploadId).slice(0, 1).forEach((part) => { part.row.querySelector('.rq-progress-state').textContent = w.stopped; });
        $('.rq-sending-actions').hidden = error.code === 'not_found' || error.code === 'send_token_invalid';
    }

    // The server's own words for a refusal the page has none for: they are English, so other languages get a plain line.
    function serverWords(error) {
        return error.json.message && document.documentElement.lang === 'en' ? error.json.message : w.failed;
    }

    function sent(data) {
        const count = Number(data.files ?? parts.length);
        const owner = data.owner_name || '';
        const hasMessage = !message.isEmpty();
        const line = hasMessage && count ? (count === 1 ? w.sentAllOne : w.sentAll) : hasMessage ? w.sentMessage : count === 1 ? w.sentFilesOne : w.sentFiles;
        $('.rq-sent-line').textContent = fill(line, { owner, count });
        message.forget();
        show('sent');
    }

    function again() {
        message.clear();
        voice.clear();
        files$.clear();
        $('.rq-progress').replaceChildren();
        parts = [];
        key = null;
        turnstileToken = null;
        api.forget();
        window.turnstile?.reset();
        show('compose');
        root.querySelector('.rq-prose')?.focus();
    }

    root.querySelector('[data-act="review"]').addEventListener('click', review);
    root.querySelectorAll('[data-act="edit"]').forEach((button) => button.addEventListener('click', () => {
        $('.rq-progress').replaceChildren();
        parts.forEach((part) => { delete part.row; });
        show('compose');
    }));
    root.querySelector('[data-act="send"]').addEventListener('click', send);
    root.querySelector('[data-act="retry"]').addEventListener('click', send);
    root.querySelector('[data-act="more"]').addEventListener('click', again);
    // Back online during a send that stopped: it goes on by itself.
    window.addEventListener('online', () => !steps.sending.hidden && !$('.rq-sending-actions').hidden && send());

    // Leaving with something not sent asks first.
    window.addEventListener('beforeunload', (event) => {
        const unsent = steps.sent.hidden && (sending || voice.recording() || voice.notes().length || files$.items().length || !message.isEmpty());
        if (unsent) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
}
