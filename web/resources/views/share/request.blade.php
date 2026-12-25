@extends('share.layout')

@section('title', $link->title)

@section('footer', __('Sent with :app', ['app' => \App\Support\Brand::name()]))

{{-- The files page (while request_messages is off), in the visitor's language: the words its script shows come from here
     (data-words), as on the message page. A refused file is said in these words too, never the server's
     (resources/js/request-files-core.cjs). --}}
@php
    $words = [
        'notTaken' => __('This type of file is not taken here.'),
        'onlySound' => __('Only sound and video files are taken here.'),
        'empty' => __('This file is empty.'),
        'tooLarge' => __('Larger than :size.'),
        'documentTooLarge' => __('Documents and images can be at most :size.'),
        'tooMany' => trans_choice('This link takes at most :count file.|This link takes at most :count files.', $link->max_files, ['count' => $link->max_files]),
        'waiting' => __('Waiting…'),
        'preparing' => __('Preparing…'),
        'sending' => __('Sending… :percent'),
        'finishing' => __('Finishing…'),
        'sent' => __('Sent'),
        'offline' => __('The connection was lost. Try again.'),
        'storageFull' => __('This link cannot take more files right now.'),
        'serverTrouble' => __('The server could not finish this file now. Choose it again in a while to go on.'),
        'rateLimited' => __('Too many files from here for now. Try again in a while.'),
        'gone' => __('This link is no longer available.'),
        'alreadySent' => __('This file was already sent.'),
        'damaged' => __('The file did not arrive intact. Choose it again.'),
        'failed' => __('The file was not taken.'),
    ];
@endphp

@section('content')
    <div class="card" id="request" data-config='@json($config)' data-words='@json($words)'>
        <h1 dir="auto">{{ $link->title }}</h1>
        <p class="facts">
            {{ trans_choice('Up to :count file, :size each.|Up to :count files, :size each.', $link->max_files, ['count' => $link->max_files, 'size' => $link->max_mb.' MB']) }}
            @if ($link->expires_at) {{ __('Open until :date.', ['date' => \App\Filament\Support\ConsoleDates::format($link->expires_at->copy()->setTimezone(app(\App\Services\SettingsRepository::class)->displayTimezone()), 'j M Y, H:i T', 'j F Y، H:i T')]) }} @endif
        </p>
        <p class="muted">
            {{ $takesDocuments ? __('Sound and video files (Opus, Ogg, MP3, M4A, AAC, WAV, MP4, WebM), PDF, Word, text and images (PNG, JPG, WebP).') : __('Sound and video files (Opus, Ogg, MP3, M4A, AAC, WAV, MP4, WebM).') }}
            {{ __('They go straight to the person who sent you this link.') }}
        </p>
        <label class="drop" id="drop">
            <input type="file" id="pick" multiple hidden>
            <span class="drop-title">{{ __('Choose files') }}</span>
            <span class="muted">{{ __('or drop them here') }}</span>
        </label>
        <ul class="list uploads" id="uploads" aria-live="polite"></ul>
        <noscript><p class="error">{{ __('Sending files needs JavaScript.') }}</p></noscript>
    </div>
    <style>
        .drop { display: grid; gap: 4px; place-items: center; text-align: center; padding: 28px 16px; margin: 4px 0 8px; border: 2px dashed var(--line); border-radius: 14px; cursor: pointer; }
        .drop.over { border-color: var(--accent); background: color-mix(in srgb, var(--accent) 8%, transparent); }
        .drop-title { font-weight: 600; color: var(--accent); }
        .uploads li { grid-template-columns: 1fr auto; align-items: center; }
        /* A file's name keeps its own direction (dir=auto) and starts where the page does. */
        .uploads .name { overflow-wrap: anywhere; text-align: left; }
        [dir="rtl"] .uploads .name { text-align: right; }
        .uploads .state { font-size: 13px; color: var(--muted); text-align: end; }
        .uploads .state.ok { color: var(--success); }
        .uploads .state.bad { color: var(--danger); }
        /* On a phone a refusal has a line of its own, so it takes no room from the name. */
        @media (max-width: 480px) { .uploads .state.bad { grid-column: 1 / -1; text-align: start; } }
        .bar { grid-column: 1 / -1; height: 4px; border-radius: 4px; background: var(--line); overflow: hidden; }
        .bar > span { display: block; height: 100%; width: 0; background: var(--accent); }
        @media (prefers-reduced-motion: no-preference) { .bar > span { transition: width .2s; } }
    </style>
    @include('partials.sha256')
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        {!! file_get_contents(resource_path('js/size-core.cjs')) !!}
        {!! file_get_contents(resource_path('js/request-files-core.cjs')) !!}
    </script>
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        (() => {
            const root = document.getElementById('request');
            const cfg = JSON.parse(root.dataset.config);
            const w = JSON.parse(root.dataset.words);
            const rtl = document.dir === 'rtl';
            const list = document.getElementById('uploads');
            const drop = document.getElementById('drop');
            const pick = document.getElementById('pick');
            const queue = [];
            let running = false;

            const subtle = () => (window.isSecureContext && window.crypto && window.crypto.subtle) || null;
            const hex = (buffer) => Array.from(new Uint8Array(buffer), (b) => b.toString(16).padStart(2, '0')).join('');
            // As every app writes a size (resources/js/size-core.cjs): "2 GB", "20 MB".
            const mb = (bytes) => window.ElSizeCore.size(bytes);
            const fill = (text, values) => window.ElRequestFilesCore.fill(text, values, rtl);

            async function hashFile(file) {
                if (subtle() && file.size <= cfg.nativeHashMaxBytes) {
                    return hex(await subtle().digest('SHA-256', await file.arrayBuffer()));
                }
                const hash = new window.ElSha256();
                for (let offset = 0; offset < file.size; offset += 4 * 1024 * 1024) {
                    hash.update(new Uint8Array(await file.slice(offset, offset + 4 * 1024 * 1024).arrayBuffer()));
                }
                return hash.hex();
            }

            async function hashBytes(bytes) {
                return subtle() ? hex(await subtle().digest('SHA-256', bytes)) : new window.ElSha256().update(new Uint8Array(bytes)).hex();
            }

            // A busy server or a moment's trouble with its storage is tried again with growing pauses, as the console's uploader does.
            async function call(url, body, headers) {
                for (let attempt = 0; ; attempt++) {
                    const res = await post(url, body, headers);
                    if ((res.status !== 0 && res.status !== 429 && res.status < 500) || attempt >= 4) return res;
                    await new Promise((resolve) => setTimeout(resolve, 1000 * 2 ** attempt));
                }
            }

            async function post(url, body, headers) {
                let response;
                try {
                    response = await fetch(url, {
                        method: 'POST', body, credentials: 'same-origin',
                        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': cfg.csrf, 'X-Requested-With': 'XMLHttpRequest', ...headers },
                    });
                } catch (e) {
                    return { status: 0, json: { code: 'offline' } };
                }
                let json = {};
                try { json = await response.json(); } catch (e) { json = {}; }
                return { status: response.status, json };
            }

            function row(file) {
                const li = document.createElement('li');
                const name = document.createElement('span');
                name.className = 'name';
                name.dir = 'auto';
                name.textContent = file.name;
                const state = document.createElement('span');
                state.className = 'state';
                const bar = document.createElement('div');
                bar.className = 'bar';
                bar.appendChild(document.createElement('span'));
                li.append(name, state, bar);
                list.appendChild(li);
                return {
                    say(text, kind) { state.textContent = text; state.className = 'state' + (kind ? ' ' + kind : ''); },
                    progress(part) { bar.firstChild.style.width = Math.round(part * 100) + '%'; },
                    done() { bar.remove(); },
                };
            }

            const extensionOf = (file) => (file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '');
            const isAudio = (file) => cfg.audio.includes(extensionOf(file)) || /^audio\//.test(file.type) || /^video\/(mp4|webm)$/.test(file.type);

            function problemOf(file) {
                const audio = isAudio(file);
                const takenDocument = cfg.documents.includes(extensionOf(file));
                if (!audio && !takenDocument) return cfg.documents.length ? w.notTaken : w.onlySound;
                if (file.size === 0) return w.empty;
                if (file.size > cfg.maxBytes) return fill(w.tooLarge, { size: mb(cfg.maxBytes) });
                if (!audio && file.size > cfg.maxDocumentBytes) return fill(w.documentTooLarge, { size: mb(cfg.maxDocumentBytes) });
                return '';
            }

            async function send(item) {
                const { file, ui } = item;
                ui.say(w.preparing);
                const sha = await hashFile(file);
                let res = await call(cfg.store, JSON.stringify({ name: file.name, size: file.size, sha256: sha, type: file.type }), { 'Content-Type': 'application/json' });
                if (res.status !== 200 && res.status !== 201) throw refused(res, file);
                const upload = res.json;
                const base = cfg.store + '/' + upload.upload_id;
                let missing = upload.missing_chunks;
                for (let round = 0; ; round++) {
                    let sent = upload.total_chunks - missing.length;
                    for (const index of missing) {
                        ui.say(fill(w.sending, { percent: Math.round(sent / upload.total_chunks * 100) + '%' }));
                        const bytes = await file.slice(index * upload.chunk_size, (index + 1) * upload.chunk_size).arrayBuffer();
                        res = await call(base + '/chunks/' + index, bytes, { 'Content-Type': 'application/octet-stream', 'Upload-Chunk-Sha256': await hashBytes(bytes) });
                        if (res.status !== 200) throw refused(res, file);
                        sent++;
                        ui.progress(sent / upload.total_chunks);
                    }
                    ui.say(w.finishing);
                    res = await call(base + '/complete', null, {});
                    if (res.status === 200) return;
                    // Parts the server no longer has (its files moved to other storage) go once more.
                    if (round >= 2 || res.status !== 422 || res.json.code !== 'upload_incomplete') throw refused(res, file);
                    missing = res.json.missing_chunks;
                }
            }

            // A file the server refused or could not finish, said in the page's words. The server's own trouble is no refusal of
            // the file: what was sent waits, and choosing it again goes on from there. A full account (507 storage_full) is no
            // trouble of the server: the page says the link takes no more now.
            function refused(res, file) {
                return Object.assign(new Error(window.ElRequestFilesCore.refusal(res, w, { audio: isAudio(file), config: cfg, size: mb, rtl })), { said: true });
            }

            async function pump() {
                if (running) return;
                running = true;
                while (queue.length) {
                    const item = queue.shift();
                    try {
                        await send(item);
                        item.ui.done();
                        item.ui.say(w.sent, 'ok');
                    } catch (e) {
                        item.ui.done();
                        // Anything else (a file the browser can no longer read) gets the plain line, never the browser's words.
                        item.ui.say(e && e.said ? e.message : w.failed, 'bad');
                    }
                }
                running = false;
            }

            function add(files) {
                for (const file of Array.from(files || [])) {
                    const ui = row(file);
                    const problem = problemOf(file);
                    if (problem) {
                        ui.done();
                        ui.say(problem, 'bad');
                        continue;
                    }
                    ui.say(w.waiting);
                    queue.push({ file, ui });
                }
                pick.value = '';
                pump();
            }

            pick.addEventListener('change', () => add(pick.files));
            ['dragenter', 'dragover'].forEach((type) => drop.addEventListener(type, (e) => { e.preventDefault(); drop.classList.add('over'); }));
            ['dragleave', 'drop'].forEach((type) => drop.addEventListener(type, () => drop.classList.remove('over')));
            drop.addEventListener('drop', (e) => { e.preventDefault(); add(e.dataTransfer.files); });
            window.addEventListener('beforeunload', (e) => { if (running) { e.preventDefault(); e.returnValue = ''; } });
        })();
    </script>
@endsection
