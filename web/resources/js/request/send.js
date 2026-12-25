// Sending a request link's message (docs/API.md "Request messages"): a send starts with a send token (after the
// person check, when the server has one), then each part is uploaded with the request link's chunked calls (resumed
// where it stopped: the server answers the same file's unfinished upload with the chunks it still needs), then one
// submission names them all. Every call of the send carries its token. A busy server or a dropped connection is tried again with
// growing pauses; a send tried again carries the same Idempotency-Key, so the message is never made twice.

import { assemblyPause } from './message-core.js';

const subtle = () => (window.isSecureContext && window.crypto?.subtle) || null;
const hex = (buffer) => Array.from(new Uint8Array(buffer), (b) => b.toString(16).padStart(2, '0')).join('');

async function hashFile(file, nativeMax) {
    if (subtle() && file.size <= nativeMax) return hex(await subtle().digest('SHA-256', await file.arrayBuffer()));
    const hash = new window.ElSha256();
    for (let offset = 0; offset < file.size; offset += 4 * 1024 * 1024) {
        hash.update(new Uint8Array(await file.slice(offset, offset + 4 * 1024 * 1024).arrayBuffer()));
    }
    return hash.hex();
}

async function hashBytes(bytes) {
    return subtle() ? hex(await subtle().digest('SHA-256', bytes)) : new window.ElSha256().update(new Uint8Array(bytes)).hex();
}

/** A failed call: what the server said (its code and words), or 0 for a lost connection. */
export class SendError extends Error {
    constructor(status, json) {
        super(json?.message ?? '');
        this.status = status;
        this.json = json ?? {};
        this.code = this.json.code ?? (status === 0 ? 'offline' : '');
    }
}

export function sender(config) {
    const base = config.store.replace(/\/files$/, '');
    let token = null;

    async function post(url, body, headers) {
        let response;
        try {
            response = await fetch(url, {
                method: 'POST', body, credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': config.csrf, 'X-Requested-With': 'XMLHttpRequest', ...(token ? { 'Send-Token': token } : {}), ...headers },
            });
        } catch {
            return { status: 0, json: {} };
        }
        let json = {};
        try { json = await response.json(); } catch { json = {}; }
        return { status: response.status, json };
    }

    async function call(url, body, headers) {
        for (let attempt = 0; ; attempt++) {
            const res = await post(url, body, headers);
            if ((res.status !== 0 && res.status !== 429 && res.status < 500) || attempt >= 4) return res;
            await new Promise((resolve) => setTimeout(resolve, 1000 * 2 ** attempt));
        }
    }

    /** Starts a send (the person check's answer, or null): its token goes with every call after it. */
    async function begin(turnstile) {
        token = null;
        const res = await call(base + '/sends', JSON.stringify({ turnstile }), { 'Content-Type': 'application/json' });
        if (res.status !== 201 && res.status !== 200) throw new SendError(res.status, res.json);
        token = res.json.data?.send_token ?? null;
        if (!token) throw new SendError(res.status, res.json);
    }

    /** Uploads [part] ({ file, kind, seconds }) and answers its upload id; [progress] hears 0 to 1. */
    async function upload(part, progress) {
        const { file } = part;
        const sha256 = await hashFile(file, config.nativeHashMaxBytes);
        const body = { name: file.name, size: file.size, sha256, type: file.type };
        if (part.kind === 'voice_note') Object.assign(body, { part: 'voice_note', duration_ms: Math.round(part.seconds * 1000) });
        if (part.kind === 'screenshot') body.part = 'screenshot';
        let res = await call(config.store, JSON.stringify(body), { 'Content-Type': 'application/json' });
        if (res.status !== 200 && res.status !== 201) throw new SendError(res.status, res.json);
        const state = res.json;
        const base = config.store + '/' + state.upload_id;
        let missing = state.missing_chunks;
        for (let round = 0; ; round++) {
            let sent = state.total_chunks - missing.length;
            progress(sent / state.total_chunks);
            for (const index of missing) {
                const bytes = await file.slice(index * state.chunk_size, (index + 1) * state.chunk_size).arrayBuffer();
                res = await call(base + '/chunks/' + index, bytes, { 'Content-Type': 'application/octet-stream', 'Upload-Chunk-Sha256': await hashBytes(bytes) });
                if (res.status !== 200) throw new SendError(res.status, res.json);
                sent++;
                progress(sent / state.total_chunks);
            }
            res = await call(base + '/complete', null, {});
            // A large file is finished by the server after its last chunk: asked again until it is ready or refused.
            for (let wait = 0; res.status === 200 && res.json.status === 'assembling'; wait++) {
                const pause = assemblyPause(wait);
                if (pause === null) throw new SendError(503, {});
                await new Promise((resolve) => setTimeout(resolve, pause));
                res = await call(base + '/complete', null, {});
            }
            if (res.status === 200) return state.upload_id;
            // Parts the server no longer has (its files moved to other storage) go once more.
            if (round >= 2 || res.status !== 422 || res.json.code !== 'upload_incomplete') throw new SendError(res.status, res.json);
            missing = res.json.missing_chunks;
        }
    }

    /** Sends the submission; the same [key] for every try of one send. Answers its `data`. */
    async function submit(payload, key) {
        const res = await call(base + '/submissions', JSON.stringify(payload), { 'Content-Type': 'application/json', 'Idempotency-Key': key });
        if (res.status !== 201 && res.status !== 200) throw new SendError(res.status, res.json);
        return res.json.data ?? {};
    }

    return { begin, started: () => token !== null, forget: () => { token = null; }, upload, submit };
}

/** A fresh key for one send. */
export function sendKey() {
    if (window.crypto?.randomUUID) return window.crypto.randomUUID();
    return hex(window.crypto.getRandomValues(new Uint8Array(16)));
}
