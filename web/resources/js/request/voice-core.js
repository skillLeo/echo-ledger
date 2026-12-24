// Voice notes on a request link's page (/r/{token}): the decisions with no browser in them, so Node checks them
// (tests/js/request-voice-core.test.mjs); resources/js/request/voice.js does the recording.

/** The types to record in, best first: Opus in WebM (Chrome, Edge, Firefox), Opus in Ogg, AAC in MP4 (Safari, iPhone). */
export const TYPES = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/mp4;codecs=mp4a.40.2', 'audio/mp4', 'audio/aac'];

/**
 * The first of TYPES this browser records ([supports] is MediaRecorder.isTypeSupported), else '' (its own choice).
 * Safari and iPhones record AAC in MP4 first ([apple]), as the spec asks: it plays everywhere Apple's own apps do.
 */
export function pickType(supports, apple = false) {
    const order = apple ? [...TYPES.filter((t) => t.startsWith('audio/mp4')), ...TYPES.filter((t) => !t.startsWith('audio/mp4'))] : TYPES;
    for (const type of order) {
        try {
            if (supports(type)) return type;
        } catch {
            // A browser that cannot even answer records in its own type.
        }
    }
    return '';
}

/** The file ending for a recording's type, one the request link takes (ConsoleUploads::EXTENSIONS). */
export function extensionOf(type) {
    const base = String(type || '').split(';')[0].trim().toLowerCase();
    return { 'audio/webm': 'webm', 'video/webm': 'webm', 'audio/ogg': 'ogg', 'audio/mp4': 'm4a', 'video/mp4': 'm4a', 'audio/aac': 'aac', 'audio/mpeg': 'mp3', 'audio/wav': 'wav' }[base] ?? 'webm';
}

/** A length as a clock: "0:07", "12:34", "1:02:03". */
export function clock(seconds) {
    const s = Math.max(0, Math.floor(Number.isFinite(seconds) ? seconds : 0));
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const rest = String(s % 60).padStart(2, '0');
    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${rest}` : `${m}:${rest}`;
}

/** How loud one moment is, 0 to 1, from an analyser's time-domain bytes (128 is silence); quiet speech still shows. */
export function level(bytes) {
    if (!bytes || bytes.length === 0) return 0;
    let sum = 0;
    for (let i = 0; i < bytes.length; i++) {
        const v = (bytes[i] - 128) / 128;
        sum += v * v;
    }
    return Math.min(1, Math.sqrt(Math.sqrt(sum / bytes.length)) * 1.6);
}

/** [levels] squeezed (the loudest of each stretch) or spread to [count] bars, for a note's waveform. */
export function peaks(levels, count) {
    const out = new Array(count).fill(0);
    if (!levels || levels.length === 0 || count <= 0) return out;
    for (let i = 0; i < count; i++) {
        const from = Math.floor((i * levels.length) / count);
        const to = Math.max(from + 1, Math.floor(((i + 1) * levels.length) / count));
        let max = 0;
        for (let j = from; j < to && j < levels.length; j++) max = Math.max(max, levels[j]);
        out[i] = Math.round(max * 100) / 100;
    }
    return out;
}

/** How far a held finger travels to lock the recording (up) or cancel it (towards the line's start), in CSS pixels. */
export const LOCK_PX = 64;
export const CANCEL_PX = 96;
/** A press shorter than this is a tap: recording goes on until the next tap, as with a mouse or the keyboard. */
export const HOLD_MS = 350;

/**
 * The microphone button's gestures, WhatsApp's way, as a step from [state] on [event]. A press starts recording at once;
 * released quickly it was a tap (recording goes on until Stop); held, letting go keeps the note, sliding up locks it on
 * (hands free) and sliding towards the line's start (left, or right in Urdu) throws it away. A mouse only taps.
 *
 * state: { mode: 'idle' | 'press' | 'tapped' | 'locked', x0, y0, t0, touch }
 * event: { type: 'down' | 'move' | 'up' | 'cancel', x, y, t, touch, rtl }
 * returns { state, act: null | 'start' | 'stop' | 'cancel' | 'lock', dx, dy } (dx, dy: how far towards cancel and lock)
 */
export function gesture(state, event) {
    const mode = state?.mode ?? 'idle';
    if (mode === 'idle') {
        if (event.type !== 'down') return { state: { mode: 'idle' }, act: null };
        return { state: { mode: 'press', x0: event.x, y0: event.y, t0: event.t, touch: !!event.touch }, act: 'start' };
    }
    if (mode === 'press') {
        const dx = event.rtl ? (event.x ?? state.x0) - state.x0 : state.x0 - (event.x ?? state.x0);
        const dy = state.y0 - (event.y ?? state.y0);
        if (event.type === 'move') {
            if (!state.touch) return { state, act: null, dx: 0, dy: 0 };
            if (dx >= CANCEL_PX) return { state: { mode: 'idle' }, act: 'cancel' };
            // Locked while the finger is still down: letting go of it is not Stop.
            if (dy >= LOCK_PX) return { state: { mode: 'locked', held: true }, act: 'lock' };
            return { state, act: null, dx: Math.max(0, dx), dy: Math.max(0, dy) };
        }
        if (event.type === 'up') {
            if (!state.touch || event.t - state.t0 < HOLD_MS) return { state: { mode: 'tapped' }, act: null };
            return { state: { mode: 'idle' }, act: 'stop' };
        }
        // The browser took the touch (a scroll, a call): what was said is kept.
        if (event.type === 'cancel') return { state: { mode: 'idle' }, act: 'stop' };
        return { state, act: null };
    }
    // Tapped or locked: the button is Stop now; its next release ends the note (not the one that locked it).
    if (event.type === 'up' && state.held) return { state: { mode: state.mode }, act: null };
    if (event.type === 'up') return { state: { mode: 'idle' }, act: 'stop' };
    return { state, act: null };
}

/**
 * The asks for the microphone. The browser's answer records only while its ask is the latest one and nothing stopped
 * it meanwhile (Delete, a slide back, Enter again): a stale answer's microphone is let go at once.
 */
export function starts() {
    let latest = 0;
    let asking = false;
    return {
        get asking() { return asking; },
        begin() { asking = true; latest += 1; return latest; },
        drop() { if (asking) { asking = false; latest += 1; } },
        answered(id) {
            if (id !== latest) return false;
            asking = false;
            return true;
        },
    };
}

/**
 * Which help to show when the microphone could not start: 'blocked' (the person or the site's settings said no),
 * 'missing' (no microphone), 'busy' (another app has it), 'unsupported' (this browser cannot record here).
 */
export function problemOf(error) {
    const name = error?.name ?? '';
    if (name === 'NotAllowedError' || name === 'SecurityError' || name === 'PermissionDeniedError') return 'blocked';
    if (name === 'NotFoundError' || name === 'OverconstrainedError' || name === 'DevicesNotFoundError') return 'missing';
    if (name === 'NotReadableError' || name === 'TrackStartError' || name === 'AbortError') return 'busy';
    return 'unsupported';
}

/** Whose steps unblock the microphone, from the browser's user agent: iphone, android, firefox, safari, else chrome. */
export function browserOf(userAgent, touchPoints = 0) {
    const ua = String(userAgent || '');
    // iPadOS asks as a Mac; its touch screen gives it away.
    if (/iPhone|iPad|iPod/.test(ua) || (/Macintosh/.test(ua) && touchPoints > 1)) return 'iphone';
    if (/Android/.test(ua)) return 'android';
    if (/Firefox\//.test(ua)) return 'firefox';
    if (/Safari\//.test(ua) && !/Chrome\/|Chromium\/|Edg\//.test(ua)) return 'safari';
    return 'chrome';
}
