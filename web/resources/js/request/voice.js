// Voice notes on a request link's page, WhatsApp's way: tap the microphone to start and tap again to keep the note; on
// a phone also hold it (let go to keep, slide up to lock, slide towards the line's start to throw away). While
// recording: a red dot, the time, a live waveform, Pause and Delete. Each note then plays back with its waveform and can
// be deleted. The decisions are in voice-core.js (tested in Node); this file is the browser's part.
import { browserOf, clock, extensionOf, gesture, level, peaks, pickType, problemOf, starts } from './voice-core.js';
import { fill as fillIn } from './message-core.js';

const BARS = 48;

export function voiceNotes(root, { words, maxSeconds, onChange }) {
    const bar = root.querySelector('.rq-rec');
    const mic = root.querySelector('.rq-mic');
    const time = root.querySelector('.rq-time');
    const canvas = root.querySelector('.rq-wave');
    const pauseButton = root.querySelector('[data-voice="pause"]');
    const dropButton = root.querySelector('[data-voice="drop"]');
    const slide = root.querySelector('.rq-slide');
    const alert = root.querySelector('.rq-voice-alert');
    const list = root.querySelector('.rq-notes');
    const template = root.querySelector('#rq-note');
    const said = root.querySelector('.rq-voice-said');
    const notes = [];
    let made = 0;
    let rec = null;
    const asks = starts();
    let g = { mode: 'idle' };

    const say = (text) => { said.textContent = ''; said.textContent = text; };
    const fill = (text, values) => fillIn(text, values, document.dir === 'rtl');
    const rtl = () => getComputedStyle(root).direction === 'rtl';
    const supported = () => !!(window.isSecureContext && navigator.mediaDevices?.getUserMedia && window.MediaRecorder);

    function show(mode) {
        bar.dataset.mode = mode;
        const recording = mode !== 'idle';
        mic.setAttribute('aria-label', recording ? words.keep : words.record);
        mic.setAttribute('aria-pressed', recording ? 'true' : 'false');
    }

    function problem(kind) {
        alert.textContent = kind === 'blocked' ? words.blocked[browserOf(navigator.userAgent, navigator.maxTouchPoints)] : words[kind];
        alert.hidden = false;
    }

    function elapsed(r) {
        return ((r.pausedAt ?? performance.now()) - r.started - r.pausedFor) / 1000;
    }

    async function start() {
        if (rec || asks.asking) return;
        alert.hidden = true;
        if (!supported()) {
            g = { mode: 'idle' };
            return problem('unsupported');
        }
        const ask = asks.begin();
        show('starting');
        let stream;
        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } });
        } catch (error) {
            if (!asks.answered(ask)) return;
            g = { mode: 'idle' };
            show('idle');
            return problem(problemOf(error));
        }
        const letGo = () => stream.getTracks().forEach((track) => track.stop());
        // Stopped, or started again, while the browser was asking: this microphone is not wanted.
        if (!asks.answered(ask)) return letGo();
        const r = { stream, recorder: null, type: '', chunks: [], levels: [], started: 0, pausedFor: 0, pausedAt: null, ctx: null, analyser: null };
        try {
            r.type = pickType((t) => MediaRecorder.isTypeSupported(t), ['safari', 'iphone'].includes(browserOf(navigator.userAgent, navigator.maxTouchPoints)));
            const options = r.type ? { mimeType: r.type, audioBitsPerSecond: r.type.includes('opus') ? 32000 : 64000 } : undefined;
            r.recorder = new MediaRecorder(stream, options);
            r.recorder.ondataavailable = (event) => { if (event.data && event.data.size) r.chunks.push(event.data); };
            try {
                const Context = window.AudioContext || window.webkitAudioContext;
                r.ctx = new Context();
                r.analyser = r.ctx.createAnalyser();
                r.analyser.fftSize = 1024;
                r.ctx.createMediaStreamSource(stream).connect(r.analyser);
                if (r.ctx.state === 'suspended') r.ctx.resume();
            } catch {
                // No waveform where the browser cannot read the sound; the recording still works.
                r.analyser = null;
            }
            r.recorder.start(1000);
        } catch (error) {
            // A recorder the browser would not make or start: the microphone goes back at once.
            letGo();
            r.ctx?.close().catch(() => {});
            g = { mode: 'idle' };
            show('idle');
            return problem(problemOf(error));
        }
        r.started = performance.now();
        rec = r;
        r.tick = setInterval(() => tick(r), 100);
        tick(r);
        show(g.mode === 'press' ? 'press' : g.mode);
    }

    function tick(r) {
        if (r !== rec) return clearInterval(r.tick);
        const seconds = elapsed(r);
        time.textContent = clock(seconds);
        if (r.analyser && r.pausedAt === null) {
            const bytes = new Uint8Array(r.analyser.fftSize);
            r.analyser.getByteTimeDomainData(bytes);
            r.levels.push(level(bytes));
        }
        draw(r);
        if (seconds >= maxSeconds) {
            finish(true);
            alert.textContent = fill(words.limit, { minutes: Math.round(maxSeconds / 60) });
            alert.hidden = false;
        }
    }

    function draw(r) {
        const ratio = window.devicePixelRatio || 1;
        const width = Math.round(canvas.clientWidth * ratio);
        const height = Math.round(canvas.clientHeight * ratio);
        if (!width || !height) return;
        if (canvas.width !== width || canvas.height !== height) Object.assign(canvas, { width, height });
        const c = canvas.getContext('2d');
        c.clearRect(0, 0, width, height);
        c.fillStyle = getComputedStyle(canvas).color;
        const step = 5 * ratio;
        const count = Math.floor(width / step);
        const recent = r.levels.slice(-count);
        const mirror = rtl();
        recent.forEach((value, i) => {
            const h = Math.max(2 * ratio, value * height);
            const fromEnd = recent.length - 1 - i;
            const x = mirror ? fromEnd * step : width - (fromEnd + 1) * step;
            c.fillRect(x, (height - h) / 2, 3 * ratio, h);
        });
    }

    function finish(keep) {
        const r = rec;
        rec = null;
        g = { mode: 'idle' };
        show('idle');
        slide.style.removeProperty('--slide');
        bar.classList.remove('paused');
        pauseButton.setAttribute('aria-label', words.pause);
        pauseButton.setAttribute('aria-pressed', 'false');
        if (!r) return asks.drop();
        clearInterval(r.tick);
        const seconds = elapsed(r);
        r.recorder.onstop = () => {
            r.stream.getTracks().forEach((track) => track.stop());
            r.ctx?.close().catch(() => {});
            if (!keep) return say(words.dropped);
            if (seconds < 0.6) return say(words.tooShort);
            const type = r.recorder.mimeType || r.type || r.chunks[0]?.type || 'audio/webm';
            add(new Blob(r.chunks, { type }), type, seconds, peaks(r.levels, BARS));
        };
        if (r.recorder.state === 'inactive') r.recorder.onstop();
        else r.recorder.stop();
    }

    function add(blob, type, seconds, shape) {
        made += 1;
        // A file name: no direction marks in it, whatever the page's language.
        const name = fillIn(words.noteName, { n: made });
        const note = { name, seconds, file: new File([blob], `${name}.${extensionOf(type)}`, { type: type.split(';')[0] }) };
        const row = template.content.firstElementChild.cloneNode(true);
        const play = row.querySelector('[data-note="play"]');
        const wave = row.querySelector('.rq-note-wave');
        const length = row.querySelector('.rq-note-time');
        const audio = new Audio(URL.createObjectURL(blob));
        audio.preload = 'metadata';
        row.querySelector('.rq-note-name').textContent = name;
        play.setAttribute('aria-label', fill(words.play, { name }));
        row.querySelector('[data-note="delete"]').setAttribute('aria-label', fill(words.remove, { name }));
        shape.forEach((value) => {
            const peak = document.createElement('span');
            peak.style.setProperty('--h', Math.max(0.12, value).toFixed(2));
            wave.appendChild(peak);
        });
        length.textContent = clock(Math.round(seconds));
        const progress = () => {
            const part = Math.min(1, audio.currentTime / seconds);
            Array.from(wave.children).forEach((peak, i) => peak.classList.toggle('on', i / BARS < part));
            length.textContent = audio.paused && audio.currentTime === 0 ? clock(Math.round(seconds)) : clock(audio.currentTime);
        };
        const playing = (on) => {
            row.classList.toggle('playing', on);
            play.setAttribute('aria-label', fill(on ? words.pauseNote : words.play, { name }));
        };
        audio.addEventListener('timeupdate', progress);
        audio.addEventListener('play', () => playing(true));
        audio.addEventListener('pause', () => playing(false));
        audio.addEventListener('ended', () => { audio.currentTime = 0; progress(); });
        play.addEventListener('click', () => {
            if (!audio.paused) return audio.pause();
            notes.forEach((other) => other.audio !== audio && other.audio.pause());
            audio.play().catch(() => {});
        });
        row.querySelector('[data-note="delete"]').addEventListener('click', () => {
            audio.pause();
            URL.revokeObjectURL(audio.src);
            notes.splice(notes.indexOf(note), 1);
            row.remove();
            say(fill(words.removed, { name }));
            mic.focus();
            onChange?.();
        });
        note.audio = audio;
        notes.push(note);
        list.appendChild(row);
        say(fill(words.kept, { name, length: clock(Math.round(seconds)) }));
        onChange?.();
    }

    function step(event) {
        const result = gesture(g, { ...event, rtl: rtl() });
        g = result.state;
        if (result.act === 'start') start();
        else if (result.act === 'stop') {
            // Let go while the browser was still asking for the microphone: the note goes on until Stop.
            if (asks.asking) g = { mode: 'tapped' };
            else finish(true);
        } else if (result.act === 'cancel') finish(false);
        else if (rec) show(g.mode);
        slide.style.setProperty('--slide', String(Math.min(1, (result.dx ?? 0) / 96)));
    }

    const point = (type, e) => ({ type, x: e.clientX, y: e.clientY, t: e.timeStamp, touch: e.pointerType !== 'mouse' });
    mic.addEventListener('pointerdown', (e) => {
        if (e.button !== 0) return;
        e.preventDefault();
        try {
            mic.setPointerCapture(e.pointerId);
        } catch {
            // A pointer the browser no longer tracks: the press still works without capture.
        }
        step(point('down', e));
    });
    mic.addEventListener('pointermove', (e) => g.mode === 'press' && step(point('move', e)));
    mic.addEventListener('pointerup', (e) => step(point('up', e)));
    mic.addEventListener('pointercancel', (e) => step(point('cancel', e)));
    // The keyboard (Enter or Space) taps.
    mic.addEventListener('click', (e) => {
        if (e.detail !== 0) return;
        if (g.mode === 'idle' && !rec && !asks.asking) {
            g = { mode: 'tapped' };
            start();
        } else finish(true);
    });
    mic.addEventListener('contextmenu', (e) => e.preventDefault());
    pauseButton.addEventListener('click', () => {
        if (!rec) return;
        if (rec.pausedAt === null) {
            rec.recorder.pause();
            rec.pausedAt = performance.now();
        } else {
            rec.recorder.resume();
            rec.pausedFor += performance.now() - rec.pausedAt;
            rec.pausedAt = null;
        }
        const paused = rec.pausedAt !== null;
        bar.classList.toggle('paused', paused);
        pauseButton.setAttribute('aria-label', paused ? words.resume : words.pause);
        pauseButton.setAttribute('aria-pressed', paused ? 'true' : 'false');
    });
    dropButton.addEventListener('click', () => { finish(false); mic.focus(); });

    return {
        /** The kept notes, in order: { name, seconds, file }. */
        notes: () => notes.map(({ name, seconds, file }) => ({ name, seconds, file })),
        recording: () => rec !== null || asks.asking,
        clear() {
            notes.splice(0).forEach((note) => { note.audio.pause(); URL.revokeObjectURL(note.audio.src); });
            list.replaceChildren();
            made = 0;
        },
    };
}
