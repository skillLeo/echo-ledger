@php
    $data = $entry->getPlayerData();
    $audioTrash = $entry->audioTrash();
    // The new Library's own parts of the player (v2.0); the classic page's stays as it was, byte for byte.
    $offers = \App\Filament\Support\ConsoleV2::library();
    // On its way the steps over it say how far it is: here only where the words will be, and no word of the sound before it came.
    $coming = $offers && $entry->getRecord() instanceof \App\Models\CaptureSession && ($entry->getRecord()->status === \App\Enums\SessionStatus::Uploading || \App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable::isPending($entry->getRecord()));
    // The player is drawn anew once the sound is there. Put together here: Livewire reads a key written in the markup itself.
    $soundKey = $offers ? ' wire:'.'key="player-'.($data['audio_url'] ? 'sound' : 'none').'"' : '';
    // Madad (md_people): "Remember this for Khalid?" in place of today's words.
    $remembers = \App\Support\PlaceNames::isNew();
    // Since Madad, the Arabic view: while it is on for nobody, nothing of it is on the page.
    $arabic = \App\Services\Views\TranscriptViews::arabicForAnyone();
    // Not a directive in its place: Livewire marks those in the page, also when they show nothing.
    $arabicButton = $arabic ? "\n                ".'<button type="button" lang="ar" x-show="viewOffered(\'arabic\')" x-on:click="pickView(\'arabic\')" :aria-pressed="view === \'arabic\'" :data-unmade="viewReady(\'arabic\') ? null : \'\'">العربية</button>' : '';
    $addTerm = "\n            // The words an edit brought in, one at a time into the vocabulary (the apps' VocabularyOfferV2).\n"
        ."            async addTerm(term) {\n"
        ."                this.vocab = this.vocab.filter((t) => t !== term);\n"
        ."                try { const result = await \$wire.addToVocabulary(term); if (result && result.error) this.error = result.error; }\n"
        ."                catch (e) { this.error = ".\Illuminate\Support\Js::from(__('The word could not be added. Try again.'))."; }\n"
        ."            },";
    $nameVoice = "\n            // Who is who? One press names a voice of the version on the page; without a voice they cannot say who the others are.\n"
        ."            async nameVoice(label, name) {\n"
        ."                if (this.naming) return;\n"
        ."                const player = this.\$root, pressed = this.\$el; // Taken now: once the voice has its name, the button is gone, and \$root with it.\n"
        ."                this.naming = true; this.error = null;\n"
        ."                try {\n"
        ."                    const next = await \$wire.nameVoice(label, name, this.d.id);\n"
        ."                    if (next && next.segments) this.load(next);\n"
        ."                    if (next && next.error) this.error = next.error;\n"
        ."                } catch (e) { this.error = ".\Illuminate\Support\Js::from(__('The change could not be saved. Try again.'))."; }\n"
        ."                this.naming = false;\n"
        ."                // The keyboard goes on with the next voice, and after the last one with the transcript.\n"
        ."                this.\$nextTick(() => (pressed.isConnected ? pressed : player.querySelector('.el-voice .el-btn') || player).focus({ preventScroll: true }));\n"
        ."            },";
    // Madad: a translated line whose number may not be what was said says "Check amount" beside it, with the original's
    // words, and in every copy (App\Services\Views\CheckMarks has the words). The number itself is underlined.
    $checkCopies = "\n                // A line to check says so in every copy too; for a machine without the marks that keep a direction.\n"
        ."                const marked = this.markedLine, whole = this.transcriptText;\n"
        ."                this.transcriptText = (withTimes, forAi = false) => { this.forAi = forAi; return whole.call(this, withTimes, forAi); };\n"
        ."                this.markedLine = (i, style) => { const c = this.checkFor(i); return marked.call(this, i, style) + (c ? (this.forAi ? c.text.replace(/[\\u2068\\u2069]/g, '') : c.text) : ''); };";
    $checkMethods = "\n            // What to check in a line of the view shown, or null (a map of line numbers for each view).\n"
        ."            checkFor(i) { return this.view !== 'original' && this.viewReady(this.view) ? ((((this.d.views.check || {})[this.view] || {})[i]) || null) : null; },\n"
        ."            // The parts of a line cut at the places to check. A marked word stands as [?word] in the line's own text.\n"
        ."            checkParts(i, parts) {\n"
        ."                const places = ((this.checkFor(i) || {}).at || []).slice().sort((a, b) => a[0] - b[0]);\n"
        ."                if (!places.length) return parts;\n"
        ."                const out = [];\n"
        ."                let from = 0;\n"
        ."                for (const p of parts) {\n"
        ."                    const start = from + (p.u ? 2 : 0);\n"
        ."                    let at = 0;\n"
        ."                    for (const place of places) {\n"
        ."                        const a = Math.max(at, place[0] - start), b = Math.min(p.t.length, place[1] - start);\n"
        ."                        if (b <= a) continue;\n"
        ."                        if (a > at) out.push({ ...p, t: p.t.slice(at, a) });\n"
        ."                        out.push({ ...p, c: true, t: p.t.slice(a, b) });\n"
        ."                        at = b;\n"
        ."                    }\n"
        ."                    if (at < p.t.length) out.push({ ...p, t: p.t.slice(at) });\n"
        ."                    from = start + p.t.length + (p.u ? 1 : 0);\n"
        ."                }\n"
        ."                return out;\n"
        ."            },";
@endphp
<x-dynamic-component :component="$getEntryWrapperView()" :entry="$entry">
    <div class="el-player" wire:ignore{!! $soundKey !!} tabindex="0" role="group"
        aria-label="{{ __('Transcript player. Space or K plays and pauses, J and L jump 10 seconds, the arrow keys 5 seconds.') }}"
        x-on:keydown="onKey($event)"
        x-on:el-transcript-updated.window="load($event.detail)"
        x-on:el-seek.window="seekTo($event.detail.ms)"
        x-on:el-copy-for-ai.window="copy(false, true)"
        x-data="{
            d: @js($data), active: -1, word: -1, raf: null, playing: false, now: 0, rate: 1, slowEnd: null, skipSilence: false, follow: true,
            editing: false, saving: null, error: null, copied: null, view: 'original', find: '', hitAt: 0, peaks: null,
            learn: [],{!! $offers ? ' vocab: [], vocabProject: null, forAi: false, naming: false,' : '' !!} deciding: null, panel: 'transcript', shot: null, picked: false,
            typed: [], typedCount: 0, field: null, held: null,
            init() {{!! $offers ? $checkCopies : '' !!}
                // Show as: open in the default view (Settings) when it is made for this recording.
                if (this.d.views && this.d.views.status === 'ready' && this.d.views.default && this.d.views[this.d.views.default]) this.view = this.d.views.default;
                // Since v1.6 (P5.5): Send to WhatsApp sends the view being read; the page learns it with its next request.
                if (this.d.tells_view) { const tell = (v) => $wire.$set('readingView', v, false); tell(this.view); this.$watch('view', tell); }
                const a = this.$refs.audio;
                if (!a) return;
                a.addEventListener('play', () => { this.playing = true; this.tick(); });
                ['pause', 'ended'].forEach(e => a.addEventListener(e, () => { this.playing = false; cancelAnimationFrame(this.raf); this.endSlow(); this.sync(); }));
                a.addEventListener('seeked', () => this.sync());
                a.addEventListener('loadedmetadata', () => {
                    const t = Number(new URLSearchParams(window.location.search).get('t'));
                    if (Number.isFinite(t) && t > 0) { a.currentTime = t / 1000; this.sync(); }
                });
                this.loadPeaks();
            },
            // Since v1.5 (Phase 1C) the default view swaps in once it is made, unless the person chose one, and the line at
            // the top of the window stays where it was (Roman Urdu is longer than Urdu letters: no jump).
            load(next) {
                // Another version has other lines. While one of them has the keyboard (field) it waits until the person leaves that
                // line: no field gets another line's words under their hands.
                if (next.id !== this.d.id && this.editing && this.field !== null) { this.held = next; return; }
                this.held = null;
                const root = this.$el && this.$el.querySelectorAll ? this.$el : null;
                const anchor = root ? [...root.querySelectorAll('[data-seg]')].find(el => el.getBoundingClientRect().bottom > 0) : null;
                const seg = anchor ? anchor.dataset.seg : null, top = anchor ? anchor.getBoundingClientRect().top : 0;
                const isOther = next.id !== this.d.id, typing = isOther ? this.typed.find(t => !t.waits) : null;
                this.d = next; this.active = -1; this.word = -1;
                // Another version of the text has other lines: what was typed waits under the one at the same moment. Nothing waits
                // without words, nor once they stand in their line.
                if (isOther) this.typed.forEach(t => { t.waits = true; t.i = Math.max(0, next.segments.filter(s => s.start_ms <= t.middle).length - 1); });
                this.typed = this.typed.filter(t => !t.waits || (t.text.trim() && !this.same(t.text, (next.segments[t.i] || { text: '' }).text)));
                if (!this.picked && !this.editing && next.views && next.views.status === 'ready' && next.views.default && next.views[next.views.default]) this.view = next.views.default;
                this.$nextTick(() => {
                    const again = root && seg !== null ? root.querySelector('[data-seg=\'' + seg + '\']') : null;
                    if (again) window.scrollBy(0, again.getBoundingClientRect().top - top);
                    this.sync();
                });
                if (typing) this.showTyped(typing);
            },
            name(s) { return this.d.speaker_names[s.speaker] || s.speaker; },
            initial(s) { return (this.name(s) || '?').trim().charAt(0).toUpperCase(); },
            clock(ms) { const t = Math.max(0, Math.floor(ms / 1000)), h = Math.floor(t / 3600), m = Math.floor((t % 3600) / 60), s = t % 60;
                return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(s).padStart(2, '0'); },
            pct(ms) { return Math.min(100, Math.max(0, ms / this.d.duration_ms * 100)) + '%'; },
            // Consecutive lines of the same speaker form one block.
            blocks() {
                const out = [];
                this.d.segments.forEach((s, i) => {
                    const last = out[out.length - 1];
                    if (last && last.speaker === s.speaker) { last.items.push(i); } else { out.push({ speaker: s.speaker, channel: s.channel, start: s.start_ms, items: [i] }); }
                });
                return out;
            },
            // The waveform: the audio's own peaks when they could be read, otherwise how much is said in each slice.
            bars() {
                const n = 72;
                if (this.peaks && this.peaks.length === n) return this.peaks;
                const out = [], step = this.d.duration_ms / n;
                for (let b = 0; b < n; b++) {
                    const from = b * step, to = from + step;
                    let said = 0;
                    for (const s of this.d.segments) { said += Math.max(0, Math.min(to, s.end_ms) - Math.max(from, s.start_ms)); }
                    const jitter = Math.abs(Math.sin((b + 1) * 12.9898) * 43758.5453) % 1;
                    out.push(said > 0 ? Math.round(28 + 72 * Math.min(1, said / step) * (0.55 + 0.45 * jitter)) : 10);
                }
                return out;
            },
            async loadPeaks() {
                if (!this.d.audio_url || !this.d.audio_bytes || this.d.audio_bytes > 25 * 1024 * 1024 || !window.AudioContext) return;
                try {
                    const buffer = await (await fetch(this.d.audio_url, { credentials: 'same-origin' })).arrayBuffer();
                    const ctx = new AudioContext(), audio = await ctx.decodeAudioData(buffer), n = 72, peaks = [];
                    const channels = [...Array(audio.numberOfChannels).keys()].map(c => audio.getChannelData(c)), size = Math.floor(audio.length / n);
                    for (let b = 0; b < n; b++) {
                        let max = 0;
                        for (const data of channels) { for (let k = b * size; k < (b + 1) * size; k += 64) { const v = Math.abs(data[k] || 0); if (v > max) max = v; } }
                        peaks.push(max);
                    }
                    const top = Math.max(...peaks) || 1;
                    this.peaks = peaks.map(p => Math.max(8, Math.round(p / top * 100)));
                    ctx.close();
                } catch (e) { this.peaks = null; }
            },
            tick() {
                this.sync();
                const a = this.$refs.audio;
                if (a && this.slowEnd !== null && a.currentTime >= this.slowEnd) { this.endSlow(); a.pause(); }
                if (this.skipSilence && a && !a.paused) {
                    const t = a.currentTime * 1000, next = this.d.segments.find(s => s.start_ms > t);
                    const inSpeech = this.d.segments.some(s => s.start_ms <= t && s.end_ms >= t);
                    if (!inSpeech && next && next.start_ms - t > 1500) a.currentTime = (next.start_ms - 200) / 1000;
                }
                this.raf = requestAnimationFrame(() => this.tick());
            },
            sync() {
                const a = this.$refs.audio; if (!a) return;
                const t = a.currentTime * 1000; this.now = t;
                let lo = 0, hi = this.d.segments.length - 1, i = -1;
                while (lo <= hi) { const m = (lo + hi) >> 1; if (this.d.segments[m].start_ms <= t) { i = m; lo = m + 1; } else { hi = m - 1; } }
                let w = -1;
                if (i >= 0) { const words = this.d.segments[i].words; for (let k = 0; k < words.length; k++) { if (words[k].s <= t) w = k; else break; } }
                this.word = w;
                if (i === this.active) return;
                this.active = i;
                if (i >= 0 && this.follow && !this.editing) {
                    const row = this.$refs.list && this.$refs.list.querySelector('[data-seg=\'' + i + '\']');
                    if (row) row.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                }
            },
            seekTo(ms) { const a = this.$refs.audio; if (!a) return; this.endSlow(); a.currentTime = ms / 1000; a.play(); },
            jump(seconds) { const a = this.$refs.audio; if (!a) return; this.endSlow(); a.currentTime = Math.max(0, a.currentTime + seconds); this.sync(); },
            toggle() { const a = this.$refs.audio; if (!a) return; if (a.paused) { a.play(); } else { a.pause(); } },
            // Listen again: one line once more, slower and with the same voice, until its end (slowEnd, in seconds). Then the speed
            // that was chosen is back.
            listenAgain(i) {
                const a = this.$refs.audio, s = this.d.segments[i]; if (!a || !s) return;
                this.endSlow();
                a.currentTime = s.start_ms / 1000;
                this.slowEnd = Math.max(s.end_ms, s.start_ms + 1000) / 1000;
                a.preservesPitch = true; a.playbackRate = 0.8;
                Promise.resolve(a.play()).catch(() => this.endSlow());
            },
            endSlow() { if (this.slowEnd === null) return; this.slowEnd = null; if (this.$refs.audio) this.$refs.audio.playbackRate = this.rate; },
            setRate(r) { this.rate = Number(r); this.slowEnd = null; if (this.$refs.audio) this.$refs.audio.playbackRate = this.rate; },
            onTimeline(e) {
                const box = e.currentTarget.getBoundingClientRect();
                this.seekTo(Math.max(0, (e.clientX - box.left) / box.width) * this.d.duration_ms);
            },
            onKey(e) {
                // A screen opened large: the arrows move between screens, Escape closes it.
                if (this.shot !== null) {
                    if (e.key === 'Escape') { e.preventDefault(); this.shot = null; }
                    else if (e.key === 'ArrowLeft') { e.preventDefault(); this.moveShot(-1); }
                    else if (e.key === 'ArrowRight') { e.preventDefault(); this.moveShot(1); }
                    return;
                }
                const tag = (e.target && e.target.tagName) || '';
                if (['INPUT', 'TEXTAREA', 'SELECT'].includes(tag) || (e.target && e.target.isContentEditable)) return;
                const onControl = ['BUTTON', 'AUDIO', 'A'].includes(tag);
                const key = e.key.toLowerCase();
                if ((key === ' ' && !onControl) || key === 'k') { e.preventDefault(); this.toggle(); }
                else if (key === 'j') { e.preventDefault(); this.jump(-10); }
                else if (key === 'l') { e.preventDefault(); this.jump(10); }
                else if (e.key === 'ArrowLeft' && !onControl) { e.preventDefault(); this.jump(-5); }
                else if (e.key === 'ArrowRight' && !onControl) { e.preventDefault(); this.jump(5); }
            },
            // What is typed in a line is kept with the words it was typed over, until the server has it. When others stand there by
            // now, on another device or in a better version, those are shown and the typed ones wait under them (waits).
            typing(i) { return this.typed.find(t => t.i === i && !t.waits); },
            waiting(i) { return this.typed.filter(t => t.i === i && t.waits); },
            draft(i) { return (this.typing(i) || this.d.segments[i] || { text: '' }).text; },
            type(i, text) {
                const t = this.typing(i), s = this.d.segments[i];
                if (t) { t.text = text; return; }
                this.typed.push({ key: ++this.typedCount, i, text, was: s.text, middle: (s.start_ms + s.end_ms) / 2, waits: false, sent: false, lost: false, why: null });
            },
            drop(t) { this.typed = this.typed.filter(w => w.key !== t.key); },
            same(a, b) { const words = t => t.replace(/\s+/g, ' ').trim(); return words(a) === words(b); },
            showTyped(t) {
                const list = this.$refs.list; // Taken now: once other lines are drawn, the field it began in is gone, and $refs with it.
                this.$nextTick(() => {
                    const box = list && list.querySelector('[data-typed=\'' + t.key + '\']');
                    if (box) box.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                });
            },
            async leave(i, text) {
                this.field = null;
                await this.save(i, text);
                if (this.held) this.load(this.held);
            },
            async save(i, text) {
                const now = this.d.segments[i].text;
                if (!this.typing(i) && this.same(text, now)) return;
                this.type(i, text);
                const t = this.typing(i);
                // The old words typed back, or the ones that stand there by now: nothing to save. After a try whose answer got lost
                // the server may have that one by now, so they are sent.
                if (!t.lost && [t.was, now].some(w => w.trim() === text.trim())) { this.drop(t); return; }
                await this.send(t, t.was);
            },
            // Try again: over the words that stand there now. When they have changed once more, the typed ones wait on.
            async again(t) { await this.send(t, this.d.segments[t.i].text); },
            async send(t, was) {
                this.saving = t.i; t.sent = true; this.error = null;
                try {
                    const next = await $wire.saveSegment(t.i, t.text, was, this.d.id);
                    if (next && next.error) { this.error = next.error; }
                    else if (next && next.clash) { t.waits = true; this.load(next); this.showTyped(t); }
                    else if (next) { this.drop(t); this.load(next); this.learn = next.learn || [];{!! $offers ? ' this.vocab = next.vocab || []; this.vocabProject = next.vocab_project || null;' : '' !!} }
                } catch (e) { t.lost = true; this.error = @js(__('The change could not be saved. Try again.')); }
                this.saving = null; t.sent = false; t.why = this.error;
            },
            // Always write X as Y for this project? (after an edit of a recording in a project)
            async teach(index, yes) {
                const rule = this.learn[index];
                this.learn = this.learn.filter((r, k) => k !== index);
                if (!yes || !rule) return;
                try { const result = await $wire.learnRule(rule.from, rule.to); if (result && result.error) this.error = result.error; }
                catch (e) { this.error = @js(__('The rule could not be saved. Try again.')); }
            },{!! $offers ? $addTerm.$nameVoice : '' !!}
            // Suggested fixes: Accept changes the words in that line (an edit), Dismiss only hides the mark.
            suggFor(i) { return this.view === 'original' && !this.editing ? (this.d.suggestions || []).filter(s => s.line === i) : []; },
            async decide(id, accept) {
                this.deciding = id; this.error = null;
                try {
                    const next = await $wire.decideFix(id, accept, this.d.id);
                    if (next && next.segments) this.load(next);
                    if (next && next.error) this.error = next.error;
                } catch (e) { this.error = @js(__('That suggestion could not be saved. Try again.')); }
                this.deciding = null;
            },
            // Show as: a view that is not made yet is made on the queue; the page swaps it in when it is ready.
            async pickView(v) {
                this.picked = true;
                if (v === 'original' || this.viewReady(v)) { this.view = v; this.editing = v === 'original' && this.editing; return; }
                if (!this.d.views || this.d.views.status === 'making') return;
                // Since v1.6.2: a view the plan leaves out opens the upgrade sheet.
                if (this.d.views_locked) { $wire.mountAction('upgradeViews'); return; }
                try { const views = await $wire.makeViews(); if (views) { this.d.views = views; if (this.viewReady(v)) this.view = v; } }
                catch (e) { this.error = @js(__('The views could not be started. Try again.')); }
            },
            // Same text format as the desktop and Android apps: '[m:ss] Speaker: text', speaker omitted when there is only one.
            // Copies mark unsure words as [?word] (or the console style); Copy for AI starts with the note line (plan A4).
            markedLine(i, style) {
                const s = this.d.segments[i];
                let raw = s.text;
                if (this.view !== 'original' && this.viewReady(this.view)) {
                    raw = this.lineText(i);
                } else if (s.words.length) {
                    // The line keeps its own text; each unsure word is found in order and wrapped where it stands.
                    let out = '', at = 0;
                    for (const w of s.words) {
                        const pos = w.t ? s.text.indexOf(w.t, at) : -1;
                        if (pos < 0) continue;
                        out += s.text.slice(at, pos) + (w.u && !w.t.startsWith('[') ? '[?' + w.t + ']' : w.t);
                        at = pos + w.t.length;
                    }
                    raw = out + s.text.slice(at);
                }
                return style === 'suffix' ? raw.replace(/\[\?([^\]]+)\]/g, '$1(?)') : (style === 'off' ? raw.replace(/\[\?([^\]]+)\]/g, '$1') : raw);
            },
            transcriptText(withTimes, forAi = false) {
                const u = this.d.unsure || { style: 'brackets', note: true, note_text: '' };
                const style = forAi && u.style === 'off' ? 'brackets' : u.style;
                const single = new Set(this.d.segments.map(s => s.speaker)).size <= 1;
                // Copy for AI (v1.5): '[Screen 7 at 14:32: description]' before the first line that starts after it.
                const shots = forAi ? (this.d.screens || []) : [], lines = [];
                let k = 0;
                this.d.segments.forEach((s, i) => {
                    while (k < shots.length && shots[k].at_ms < s.start_ms) { lines.push(this.shotLine(shots[k++])); }
                    lines.push((withTimes ? '[' + this.clock(s.start_ms) + '] ' : '') + (single ? '' : this.name(s) + ': ') + this.markedLine(i, style));
                });
                while (k < shots.length) { lines.push(this.shotLine(shots[k++])); }
                const body = lines.join('\n');
                const note = (u.note_text || 'Note: [?word] = the transcription is unsure about this word; [unclear] = inaudible audio.').replace('[?word]', style === 'suffix' ? 'word(?)' : '[?word]');
                const marked = /\[\?[^\]]+\]|\[unclear|\(\?\)/.test(body);
                return forAi || (u.note && style !== 'off' && marked) ? note + '\n\n' + body : body;
            },
            // A line on screen as text parts (rendered with x-text, never as HTML): its [?word] marks become underlined
            // parts, open suggested fixes marked parts, and words that match Find highlighted parts. A part can have several marks.
            // No double quotes in here: it sits inside x-data.
            lineParts(i) {
                let parts = this.lineText(i).split(/(\[\?[^\]]+\])/).filter(p => p !== '').map(p => {
                    const m = /^\[\?([^\]]+)\]$/.exec(p);
                    return m ? { t: m[1], u: true } : { t: p, u: false };
                });
{!! $offers ? "                parts = this.checkParts(i, parts);\n" : '' !!}                // The words as transcribed have no [?word] marks: those the engine was not sure of are found in the line, in order.
                const own = this.d.segments[i], doubts = [];
                if (this.lineText(i) === own.text) {
                    const text = parts.map(p => p.t).join('');
                    let end = 0;
                    for (const w of own.words) {
                        const from = w.t ? text.indexOf(w.t, end) : -1;
                        if (from < 0) continue;
                        end = from + w.t.length;
                        if (w.u) doubts.push([from, end, { u: true, at: w.s }]);
                    }
                }
                parts = this.cutParts(parts, doubts);
                for (const s of this.suggFor(i)) { parts = this.markParts(parts, s.from, { s: s.id }); }
                const q = this.find.trim();
                if (q.length > 1) parts = this.markParts(parts, q, { f: true }, true);
                return parts;
            },
            // Marks the parts where [needle] stands in the whole line, also across the marks that are there.
            markParts(parts, needle, mark, anyCase = false) {
                const fold = t => anyCase ? t.toLowerCase() : t;
                const text = fold(parts.map(p => p.t).join('')), key = fold(needle), places = [];
                for (let k = key ? text.indexOf(key) : -1; k >= 0; k = text.indexOf(key, k + key.length)) places.push([k, k + key.length, mark]);
                return this.cutParts(parts, places);
            },
            // Cuts the parts at [places] ([from, to, mark], in order): a piece gets the mark beside those it has, and no letter changes.
            cutParts(parts, places) {
                const out = [];
                let from = 0;
                for (const p of parts) {
                    let at = 0;
                    for (const [start, end, mark] of places) {
                        const a = Math.max(at, start - from), b = Math.min(p.t.length, end - from);
                        if (b <= a) continue;
                        if (a > at) out.push({ ...p, t: p.t.slice(at, a) });
                        out.push({ ...p, ...mark, t: p.t.slice(a, b) });
                        at = b;
                    }
                    if (at < p.t.length) out.push({ ...p, t: p.t.slice(at) });
                    from += p.t.length;
                }
                return out;
            },
            // Find: the lines that hold the words, as they are shown (without the brackets of a mark), the current one, and moving between them.
            isHit(i) { const q = this.find.trim().toLowerCase(); return q.length > 1 && this.lineText(i).replace(/\[\?([^\]]+)\]/g, '$1').toLowerCase().includes(q); },
            hits() { return this.d.segments.map((s, i) => i).filter(i => this.isHit(i)); },
            findMove(step) {
                const hits = this.hits(); if (!hits.length) return;
                this.hitAt = (this.hitAt + step + hits.length) % hits.length;
                const row = this.$refs.list && this.$refs.list.querySelector('[data-seg=\'' + hits[this.hitAt] + '\']');
                if (row) row.scrollIntoView({ block: 'center', behavior: 'smooth' });
            },
            wordHit(w) { const q = this.find.trim().toLowerCase(); return q.length > 1 && w.t.toLowerCase().includes(q); },
            // Show as: a line in the chosen view (Roman Urdu or English) when it is made, else its own words.
            viewReady(v) { return !!(this.d.views && this.d.views.status === 'ready' && this.d.views[v]); },
            viewOffered(v) { return !!(this.d.views && (this.d.views.available || []).includes(v)); },
            lineText(i) { return this.view !== 'original' && this.viewReady(this.view) ? (this.d.views[this.view][i] ?? this.d.segments[i].text) : this.d.segments[i].text; },
            // A line whose view failed the checks twice shows the original words, with a note (plan A3).
            keptLine(i) { return this.view !== 'original' && this.viewReady(this.view) && ((this.d.views.kept || {})[this.view] || []).includes(i); },{!! $offers ? $checkMethods : '' !!}
            useWords(i) { return this.d.segments[i].words.length && this.view === 'original' && !this.suggFor(i).length && !this.find.trim(); },
            // Something on this line stays unclear, as it is shown now.
            unclear(i) {
                const s = this.d.segments[i];
                return this.lineText(i) === s.text ? !!s.uncertain || s.words.some(w => w.u) : /\[\?[^\]]+\]/.test(this.lineText(i));
            },
            // Screen moments (v1.5): each shows under the line it falls in (from that line's start to the next one's).
            screensAt(i) {
                const from = i < 0 ? -Infinity : this.d.segments[i].start_ms;
                const to = i + 1 < this.d.segments.length ? this.d.segments[i + 1].start_ms : Infinity;
                return (this.d.screens || []).filter(s => s.at_ms >= from && s.at_ms < to);
            },
            screenLabel(s) { return @js(__('Screen :n')).replace(':n', s.index) + ' · ' + this.clock(s.at_ms); },
            openScreenLabel(s) { return @js(__('Open Screen :n at :clock')).replace(':n', s.index).replace(':clock', this.clock(s.at_ms)); },
            shotLine(s) { return '[Screen ' + s.index + ' at ' + this.clock(s.at_ms) + (s.description ? ': ' + s.description : '') + ']'; },
            openShot(k) { this.shot = k; this.$nextTick(() => this.$refs.shotClose && this.$refs.shotClose.focus()); },
            moveShot(step) { const n = (this.d.screens || []).length; if (this.shot !== null) this.shot = Math.min(n - 1, Math.max(0, this.shot + step)); },
            playShot() { const s = this.d.screens[this.shot]; this.shot = null; this.panel = 'transcript'; this.seekTo(s.at_ms); },
            async copy(withTimes, forAi = false) {
                try { await navigator.clipboard.writeText(this.transcriptText(withTimes, forAi)); this.copied = forAi ? 'ai' : (withTimes ? 'times' : 'text'); }
                catch (e) { this.copied = 'failed'; }
                setTimeout(() => this.copied = null, 2000);
            },
        }">
        <style>
            /* Urdu in Nastaliq, Arabic in Naskh (Noto, OFL: public/fonts); only Arabic-script letters use them. */
            @font-face { font-family: "EL Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
            @font-face { font-family: "Noto Naskh Arabic"; src: url("{{ asset('fonts/noto-naskh-arabic-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
            .el-player .el-list[lang="ur"] .el-line, .el-player .el-list[lang="ur"] .el-edit, .el-player .el-list[lang="ur"] .el-line-waiting-words { font-family: "EL Nastaliq", var(--font-sans-stack); font-size: 19px; line-height: 38px; }
            .el-player .el-list[lang="ar"] .el-line, .el-player .el-list[lang="ar"] .el-edit, .el-player .el-list[lang="ar"] .el-line-waiting-words { font-family: "Noto Naskh Arabic", var(--font-sans-stack); font-size: 18px; line-height: 30px; }
            /* Light theme first; .dark (set by Filament on <html>) swaps the palette. The values are the phone's tokens
               (resources/css/filament/admin/theme.css), the accent the brand's teal since launch (2.3), me in it and the
               other side in the text colour as in the new console; text colours meet WCAG AA (4.5:1), also on the
               active line. */
            .el-player { --el-border: #E8E8EC; --el-bg: #FFFFFF;
                --el-text: #1C2024; --el-muted: #60646C; --el-me: #0F6E6A; --el-client: #1C2024; --el-hover: #F0F0F3;
                --el-active: #E6F2F1; --el-bar: #0F6E6A; --el-focus: #0F6E6A; --el-btn-border: #D9D9E0;
                --el-btn-bg: #F0F0F3; --el-btn-hover: #E8E8EC; --el-word: rgba(255,197,61,.45); --el-unsure: #AB6400; --el-wave: #D9D9E0;
                --el-hit: rgba(255,197,61,.55); --el-sugg: #0F6E6A; --el-danger: #CE2C31;
                color: var(--el-text); position: relative; display: flex; flex-direction: column; gap: 16px; outline: none; }
            .dark .el-player { --el-border: #272A2D; --el-bg: #18191B;
                --el-text: #EDEEF0; --el-muted: #B0B4BA; --el-me: #3FB8AF; --el-client: #EDEEF0; --el-hover: #212225;
                --el-active: #0B1F1E; --el-bar: #3FB8AF; --el-focus: #3FB8AF; --el-btn-border: #363A3F;
                --el-btn-bg: #212225; --el-btn-hover: #272A2D; --el-word: rgba(255,202,22,.3); --el-unsure: #FFCA16; --el-wave: #363A3F;
                --el-hit: rgba(255,202,22,.35); --el-sugg: #3FB8AF; --el-danger: #FF9592; }
            .el-player :focus-visible, .el-player:focus-visible { outline: 2px solid var(--el-focus); outline-offset: 2px; }
            .el-player .el-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px 16px; }
            .el-player .el-meta-line { font-size: 13px; line-height: 18px; color: var(--el-muted); }
            .el-player .el-tools { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
            .el-player .el-spacer { flex: 1; }
            .el-player .el-btn { display: inline-flex; align-items: center; gap: 6px; min-height: 36px; padding: 0 14px; border-radius: 999px; border: 0;
                background: var(--el-btn-bg); color: var(--el-text); font-size: 14px; font-weight: 600; cursor: pointer; transition: background-color .12s; white-space: nowrap; }
            .el-player .el-btn:hover, .el-player .el-btn[aria-pressed=true] { background: var(--el-btn-hover); }
            .el-player .el-btn-text { background: transparent; color: var(--el-me); padding: 0 8px; }
            .el-player .el-btn-text:hover { background: var(--el-active); }
            .el-player .el-btn .el-i { width: 18px; height: 18px; }
            .el-player .el-find { display: inline-flex; align-items: center; gap: 4px; min-height: 36px; padding: 0 6px 0 12px; border-radius: 999px; background: var(--el-btn-bg); }
            .el-player .el-find input { width: 9rem; border: 0; background: transparent; color: var(--el-text); font-size: 14px; outline: none; box-shadow: none; padding: 0; }
            .el-player .el-find .el-i { width: 16px; height: 16px; color: var(--el-muted); flex: none; }
            .el-player .el-find button { display: inline-flex; padding: 4px; border-radius: 999px; color: var(--el-muted); }
            .el-player .el-find button:hover { background: var(--el-btn-hover); color: var(--el-text); }
            /* The field draws no ring of its own: its box shows where focus is (FIX-09). */
            .el-player .el-find:focus-within { outline: 2px solid var(--el-focus); outline-offset: 2px; }
            .el-player .el-find-count { font-size: 12px; color: var(--el-muted); font-variant-numeric: tabular-nums; min-width: 3.5rem; text-align: end; }
            .el-player .el-time { font-variant-numeric: tabular-nums; color: var(--el-muted); font-size: 13px; }
            .el-player .el-chips { display: flex; flex-wrap: wrap; gap: 8px; }
            .el-player .el-chip { display: inline-flex; gap: 6px; align-items: baseline; min-height: 32px; padding: 6px 12px; border-radius: 10px;
                border: 1px solid var(--el-btn-border); background: transparent; color: var(--el-text); font-size: 13px; cursor: pointer; }
            .el-player .el-chip:hover { background: var(--el-hover); }
            .el-player .el-chip-pause { cursor: default; color: var(--el-muted); }
            .el-player .el-note { color: var(--el-muted); }
            .el-player .el-list { margin: 0; padding: 2px; display: flex; flex-direction: column; gap: 20px; }
            .el-player .el-block { display: grid; grid-template-columns: 36px minmax(0, 1fr); column-gap: 12px; }
            .el-player .el-avatar { display: inline-flex; align-items: center; justify-content: center; width: 36px; height: 36px; border-radius: 999px;
                font-size: 14px; font-weight: 600; background: var(--el-hover); }
            .el-player .el-block-1 .el-avatar { color: var(--el-me); } .el-player .el-block-2 .el-avatar { color: var(--el-client); }
            .el-player .el-who { display: flex; gap: 8px; align-items: baseline; min-height: 36px; align-items: center; }
            .el-player .el-spk { font-weight: 600; font-size: 14px; }
            .el-player .el-spk-1 { color: var(--el-me); } .el-player .el-spk-2 { color: var(--el-client); }
            .el-player .el-lines { grid-column: 2; display: flex; flex-direction: column; gap: 2px; }
            .el-player .el-line { display: block; width: 100%; text-align: start; border: 0; background: transparent; color: inherit; font: inherit;
                font-size: 15px; line-height: 24px; padding: 2px 8px; margin-inline-start: -8px; border-radius: 8px; cursor: pointer; overflow-wrap: anywhere; unicode-bidi: plaintext; }
            .el-player .el-line:hover { background: var(--el-hover); }
            .el-player .el-line[data-active] { background: var(--el-active); }
            .el-player .el-line[data-hit] { box-shadow: inset 3px 0 0 var(--el-unsure); }
            .el-player .el-w[data-on] { background: var(--el-word); border-radius: 3px; }
            .el-player [data-hit] > .el-w[data-hit], .el-player span[data-f] { background: var(--el-hit); border-radius: 3px; }
            /* Words the engine was not sure of: kept as heard, with the wave of the call window; a click plays them. A line that is
               unclear as a whole says it in small words below. */
            .el-player .el-w[data-u] { text-decoration: underline wavy var(--el-danger); text-decoration-thickness: 1.5px; text-decoration-skip-ink: none; text-underline-offset: 5px; }
            /* Whoever copies the words copies only the words. */
            .el-player .el-unclear { -webkit-user-select: none; user-select: none; }
            .el-player .el-again { padding: 0; border: 0; background: transparent; color: inherit; font: inherit; text-decoration: underline; text-underline-offset: 3px; cursor: pointer; }
            .el-player .el-again:hover { color: var(--el-text); }
            .el-player .el-w[data-u] { cursor: help; }
            /* A suggested fix: a quiet dashed mark on the words, with Accept and Dismiss under the line. */
            .el-player .el-w[data-sugg] { text-decoration: underline dashed var(--el-sugg); text-decoration-thickness: 2px; text-underline-offset: 5px; }
            /* With a doubtful word in it, this line goes up to the letters: the wave stands below it, where it always does. */
            .el-player .el-line:has([data-sugg] > [data-u]) [data-sugg]{!! $offers ? ', .el-player .el-line:has([data-c] > [data-u]) [data-c]' : '' !!} { text-underline-offset: 1px; }
            .el-player .el-sugg-row { display: flex; flex-wrap: wrap; align-items: center; gap: 2px 8px; margin: 0 0 4px; font-size: 13px; color: var(--el-muted); }
            .el-player .el-sugg-row strong { color: var(--el-text); font-weight: 600; }
            .el-player .el-check { margin: 0 0 4px; font-size: 13px; color: var(--el-muted); unicode-bidi: plaintext; }
            .el-player .el-kept { font-size: 12px; color: var(--el-muted); }
            .el-player .el-check-who { font-weight: 600; }
@if ($offers)
            /* A number to check in a translated line: underlined where it stands, the words beside the line. */
            .el-player .el-line span[data-c] { text-decoration: underline solid var(--el-unsure); text-decoration-thickness: 2px; text-underline-offset: 5px; }
            .el-player .el-check-mark { display: inline-block; font-family: {!! \App\Services\Views\CheckMarks::FACE !!}; font-size: 13px; font-weight: 600; color: var(--el-unsure); }
            {!! \App\Services\Views\CheckMarks::faces('.el-player .el-check-mark bdi') !!}
@endif
            .el-player textarea.el-edit { width: 100%; font: inherit; font-size: 15px; line-height: 24px; color: var(--el-text); background: var(--el-bg);
                border: 1px solid var(--el-btn-border); border-radius: 12px; padding: 6px 10px; resize: vertical; unicode-bidi: plaintext; }
            /* Words that were not saved, under a line that has a newer text by now; clear of the docked player when they come into sight. */
            .el-player .el-line-waiting { display: grid; justify-items: start; gap: 6px; margin: 4px 0 8px; padding: 10px 14px; border-radius: 12px;
                background: var(--el-hover); color: var(--el-muted); font-size: 13px; scroll-margin: 120px 0; }
            .el-player .el-line-waiting-words { max-width: 100%; color: var(--el-text); font-size: 15px; line-height: 24px; text-align: start; overflow-wrap: anywhere; }
            .el-player .el-line-waiting-tools { display: flex; flex-wrap: wrap; gap: 8px; }
            .el-player .el-line-waiting .el-btn:not(.el-btn-text, :hover) { background: var(--el-bg); }
            .el-player .el-empty { color: var(--el-muted); font-size: 14px; padding: 12px 0; }
            .el-player .el-error { color: var(--el-danger); font-size: 14px; margin: 0; }
            .el-player .el-learn { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; padding: 12px 16px; border-radius: 14px; background: var(--el-active); font-size: 14px; }
            .el-player .el-learn strong { font-weight: 600; }
            .el-player .el-learn > span { flex: 1; min-width: 12rem; }
            .el-player .el-sr { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
            /* The segmented Show as switch. */
            .el-player .el-views { display: inline-flex; gap: 2px; padding: 3px; border-radius: 999px; background: var(--el-btn-bg); }
            .el-player .el-views button { min-height: 30px; padding: 0 12px; border-radius: 999px; font-size: 13px; font-weight: 500; color: var(--el-muted); }
            .el-player .el-views button[aria-pressed=true] { background: var(--el-bg); color: var(--el-text); box-shadow: 0 1px 2px rgba(0,0,0,.08); }
            .el-player .el-views button:lang(ur) { font-family: "EL Nastaliq", var(--font-sans-stack); font-size: 14px; }@if ($arabic)

            .el-player .el-views button:lang(ar) { font-family: "Noto Naskh Arabic", var(--font-sans-stack); font-size: 14px; }@endif

            .el-player .el-views button[data-unmade] { font-style: normal; opacity: .75; }
            .el-player .el-views .el-views-lock { display: inline-flex; align-items: center; padding: 0 6px; }
            /* The docked player: it stays at the bottom of the window while the transcript scrolls under it. */
            .el-player .el-dock { position: sticky; bottom: 12px; z-index: 5; display: grid; align-items: center; gap: 6px 12px;
                grid-template-columns: auto auto auto auto minmax(0, 1fr) auto auto auto; grid-template-areas: 'play back fwd now wave total speed more';
                padding: 10px 14px; border-radius: 20px; background: var(--el-bg); border: 1px solid var(--el-border); box-shadow: 0 4px 16px rgba(0,0,0,.10), 0 1px 2px rgba(0,0,0,.06); }
            .dark .el-player .el-dock { box-shadow: none; border-color: #363A3F; background: #212225; }
            .el-player .el-dock audio { display: none; }
            .el-player .el-play { grid-area: play; display: inline-flex; align-items: center; justify-content: center; width: 44px; height: 44px; border-radius: 999px; background: var(--el-bar); color: #fff; cursor: pointer; }
            .dark .el-player .el-play { background: #3FB8AF; color: #0B1F1E; }
            .el-player .el-play .el-i { width: 22px; height: 22px; }
            .el-player .el-back { grid-area: back; } .el-player .el-fwd { grid-area: fwd; }
            .el-player .el-back, .el-player .el-fwd { display: inline-flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 999px; color: var(--el-muted); font-size: 12px; font-weight: 600; }
            .el-player .el-back:hover, .el-player .el-fwd:hover { background: var(--el-hover); color: var(--el-text); }
            .el-player .el-now { grid-area: now; } .el-player .el-total { grid-area: total; }
            .el-player .el-wave { grid-area: wave; position: relative; height: 40px; cursor: pointer; }
            .el-player .el-wave-bars { position: absolute; inset: 0; display: flex; align-items: center; gap: 2px; }
            .el-player .el-wave-bars > span { flex: 1 1 0; min-width: 0; border-radius: 2px; background: var(--el-wave); }
            .el-player .el-wave-played { position: absolute; inset: 0; pointer-events: none; }
            .el-player .el-wave-played .el-wave-bars > span { background: var(--el-bar); }
            .el-player .el-tick { position: absolute; top: -3px; width: 6px; height: 6px; border-radius: 999px; background: var(--el-unsure); transform: translateX(-50%); }
            .el-player .el-tick-pause { background: var(--el-muted); }
            .el-player .el-speed { grid-area: speed; font: inherit; font-size: 13px; border: 0; border-radius: 999px; background: var(--el-btn-bg); color: var(--el-text); padding: 4px 26px 4px 10px; }
            .el-player .el-more { grid-area: more; position: relative; }
            .el-player .el-more-panel { position: absolute; bottom: calc(100% + 10px); right: 0; display: flex; flex-direction: column; gap: 10px; min-width: 11rem; padding: 12px 14px;
                border-radius: 14px; background: var(--el-bg); border: 1px solid var(--el-border); box-shadow: 0 4px 16px rgba(0,0,0,.10), 0 1px 2px rgba(0,0,0,.06); font-size: 14px; }
            .el-player .el-more-panel label { display: flex; gap: 8px; align-items: center; cursor: pointer; white-space: nowrap; }
            .el-player .el-icon { display: inline-flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 999px; color: var(--el-muted); }
            .el-player .el-icon:hover, .el-player .el-icon[aria-expanded=true] { background: var(--el-hover); color: var(--el-text); }
            .el-player .el-icon .el-i { width: 20px; height: 20px; }
            @media (max-width: 640px) {
                .el-player .el-dock { grid-template-columns: 34px 44px 34px minmax(0, 1fr) auto auto; grid-template-areas: 'now wave wave wave wave total' 'back play fwd . speed more';
                    bottom: calc(76px + env(safe-area-inset-bottom)); padding: 8px 12px; }
                .el-player .el-play { justify-self: center; }
                .el-player .el-find input { width: 6.5rem; }
                .el-player .el-tools .el-btn { padding: 0 12px; font-size: 13px; }
            }
            @media (min-width: 641px) and (max-width: 1023.98px) { .el-player .el-dock { bottom: calc(76px + env(safe-area-inset-bottom)); } }
            /* Screen moments (v1.5): a thumbnail under its line, the Screens tab's gallery, and a screen opened large. */
            .el-player .el-panels { display: inline-flex; align-self: flex-start; gap: 2px; padding: 3px; border-radius: 999px; background: var(--el-btn-bg); }
            .el-player .el-panels button { min-height: 30px; padding: 0 14px; border-radius: 999px; font-size: 13px; font-weight: 500; color: var(--el-muted); }
            .el-player .el-panels button[aria-selected=true] { background: var(--el-bg); color: var(--el-text); box-shadow: 0 1px 2px rgba(0,0,0,.08); }
            .el-player .el-screen { display: flex; gap: 12px; align-items: center; width: 100%; max-width: 520px; margin: 6px 0 10px; padding: 6px;
                border: 1px solid var(--el-border); border-radius: 12px; background: var(--el-bg); color: inherit; text-align: start; cursor: zoom-in; }
            .el-player .el-screen:hover { background: var(--el-hover); }
            .el-player .el-screen img { flex: none; width: 160px; height: auto; aspect-ratio: 16 / 9; object-fit: cover; border-radius: 8px; background: var(--el-hover); }
            .el-player .el-screen-cap { display: flex; flex-direction: column; gap: 2px; min-width: 0; font-size: 13px; line-height: 18px; color: var(--el-muted); unicode-bidi: plaintext; }
            .el-player .el-screen-cap strong { color: var(--el-text); font-weight: 600; font-variant-numeric: tabular-nums; }
            .el-player .el-gallery { display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap: 12px; }
            .el-player .el-gallery .el-screen { flex-direction: column; align-items: stretch; max-width: none; margin: 0; }
            .el-player .el-gallery .el-screen img { width: 100%; }
            .el-player .el-shot { position: fixed; inset: 0; z-index: 60; display: flex; align-items: center; justify-content: center; padding: 24px; background: rgba(0,0,0,.72); }
            .el-player .el-shot-box { display: flex; flex-direction: column; gap: 12px; max-width: min(1200px, 100%); max-height: 100%; margin: 0; padding: 16px;
                border-radius: 16px; background: var(--el-bg); overflow: auto; }
            .el-player .el-shot-box img { max-width: 100%; max-height: 70vh; object-fit: contain; border-radius: 8px; }
            .el-player .el-shot-box figcaption { display: flex; flex-direction: column; gap: 4px; font-size: 14px; color: var(--el-muted); unicode-bidi: plaintext; }
            .el-player .el-shot-box figcaption strong { color: var(--el-text); }
            .el-player .el-shot-tools { display: flex; flex-wrap: wrap; gap: 8px; }
            @media (max-width: 640px) { .el-player .el-screen img { width: 112px; } .el-player .el-shot { padding: 12px; } }
            @media (prefers-reduced-motion: reduce) { .el-player .el-btn { transition: none; } }
        </style>

        <div class="el-head">
            <p class="el-meta-line"{!! $coming ? ' x-show="d.segments.length"' : '' !!}>
                <span x-text="d.kind === 'live' ? {{ Js::from(__('Live captions (final transcript pending)')) }} : {{ Js::from(__('Final transcript')) }}"></span>
                <span x-show="d.status && d.status !== 'completed'" x-text="'· ' + (d.status_label || '')"></span>
                <span x-text="'· ' + d.language"></span>
                <span x-show="d.edited">· {{ __('edited') }}</span>
                <span x-show="view !== 'original'" x-text="'· ' + ({roman: {{ Js::from(__('Roman Urdu')) }}, english: {{ Js::from(__('English')) }}, urdu: 'اردو'{!! $arabic ? ", arabic: 'العربية'" : '' !!}}[view] || '') + {{ Js::from(__(' view')) }}"></span>
                <span x-show="d.views && d.views.status === 'making'">· {{ __('making the views…') }}</span>
            </p>
            {{-- Show as: Roman Urdu · اردو · English · العربية (where offered) · Original. A view not made yet is made when it is chosen. --}}
            <span class="el-views" role="group" aria-label="{{ __('Show as') }}" x-show="d.views && (d.views.available || []).length" x-cloak>
                <button type="button" x-show="viewOffered('roman')" x-on:click="pickView('roman')" :aria-pressed="view === 'roman'" :data-unmade="viewReady('roman') ? null : ''">{{ __('Roman Urdu') }}</button>
                <button type="button" lang="ur" x-show="viewOffered('urdu')" x-on:click="pickView('urdu')" :aria-pressed="view === 'urdu'" :data-unmade="viewReady('urdu') ? null : ''">اردو</button>
                <button type="button" x-show="viewOffered('english')" x-on:click="pickView('english')" :aria-pressed="view === 'english'" :data-unmade="viewReady('english') ? null : ''">{{ __('English') }}</button>{!! $arabicButton !!}
                <button type="button" x-on:click="pickView('original')" :aria-pressed="view === 'original'">{{ __('Original') }}</button>
                @if (($data['views_locked'] ?? false) && ($viewsBadge = \App\Filament\Support\PlanLock::lowestBadge('views')))<button type="button" class="el-views-lock" x-show="d.views_locked" x-cloak x-on:click="$wire.mountAction('upgradeViews')" aria-label="{{ __('Roman Urdu, English and Urdu views are not in your plan. See plans') }}" data-views-locked>{!! $viewsBadge->toHtml() !!}</button>@endif
            </span>
        </div>

        <div class="el-tools">
            <label class="el-find" x-show="d.segments.length">
                <span class="el-i el-i-search" aria-hidden="true"></span>
                <input type="search" x-model="find" x-on:input="hitAt = 0" x-on:keydown.enter.prevent="findMove($event.shiftKey ? -1 : 1)" x-on:keydown.escape="find = ''"
                    placeholder="{{ __('Find') }}" aria-label="{{ __('Find in the transcript') }}">
                <span class="el-find-count" x-show="find.trim().length > 1" x-text="hits().length ? (hitAt + 1) + {{ Js::from(__(' of ')) }} + hits().length : {{ Js::from(__('None')) }}"></span>
                <button type="button" x-show="hits().length > 1" x-on:click="findMove(-1)" aria-label="{{ __('Previous match') }}"><span class="el-i el-i-up" aria-hidden="true"></span></button>
                <button type="button" x-show="hits().length > 1" x-on:click="findMove(1)" aria-label="{{ __('Next match') }}"><span class="el-i el-i-down" aria-hidden="true"></span></button>
            </label>
            <span class="el-spacer"></span>
            <button type="button" class="el-btn" x-show="d.editable && view === 'original'" x-on:click="editing = !editing" :aria-pressed="editing" x-text="editing ? {{ Js::from(__('Done editing')) }} : {{ Js::from(__('Edit text')) }}"></button>
            <button type="button" class="el-btn" x-show="d.segments.length" x-on:click="copy(false)" x-text="copied === 'text' ? {{ Js::from(__('Copied')) }} : {{ Js::from(__('Copy text')) }}"></button>
            <button type="button" class="el-btn" x-show="d.segments.length" x-on:click="copy(true)" x-text="copied === 'times' ? {{ Js::from(__('Copied')) }} : (copied === 'failed' ? {{ Js::from(__('Copy failed')) }} : {{ Js::from(__('Copy with timestamps')) }})"></button>
            <button type="button" class="el-btn el-btn-text" x-show="d.segments.length" x-on:click="copy(false, true)" title="{{ __('Unsure words marked [?word], with a first line that tells an AI what the marks mean') }}" x-text="copied === 'ai' ? {{ Js::from(__('Copied')) }} : {{ Js::from(__('Copy for AI')) }}"></button>
            <span class="el-sr" role="status" aria-live="polite" x-text="copied === 'failed' ? {{ Js::from(__('Copy failed')) }} : (copied ? {{ Js::from(__('Copied to the clipboard')) }} : (saving !== null ? {{ Js::from(__('Saving')) }} : ''))"></span>
        </div>

        {{-- After an edit of a recording in a project: teach the project the words that were wrong. --}}
        <template x-for="(r, ri) in learn" :key="'learn' + ri">
            <div class="el-learn" {!! $remembers ? 'role="group" aria-label="'.e(__('Remember this')).'"' : 'role="status"' !!}>
                <span>{!! $remembers
                    ? __('Remember this for :project? From now on “:from” is written “:to”.', ['from' => '<bdi><strong x-text="r.from"></strong></bdi>', 'to' => '<bdi><strong x-text="r.to"></strong></bdi>', 'project' => '<bdi x-text="r.client_name"></bdi>'])
                    : __('Always write :from as :to for :project?', ['from' => '“<strong x-text="r.from"></strong>”', 'to' => '“<strong x-text="r.to"></strong>”', 'project' => '<span x-text="r.client_name"></span>']) !!}</span>
                <button type="button" class="el-btn" x-on:click="teach(ri, true)">{{ __('Yes') }}</button>
                <button type="button" class="el-btn el-btn-text" x-on:click="teach(ri, false)">{{ __('No') }}</button>
            </div>
        </template>{!! $offers ? view($remembers ? 'filament.v2.remember-offer' : 'filament.v2.vocabulary-offer')->render().view('filament.v2.who-is-who')->render() : '' !!}

        <p class="el-error" role="alert" x-show="error" x-text="error"></p>

        <div class="el-chips" x-show="d.markers.length || d.pauses.length" aria-label="{{ __('Bookmarks and pauses') }}">
            <template x-for="(m, i) in d.markers" :key="'mc' + i">
                <button type="button" class="el-chip" x-on:click="seekTo(m.at_ms)" :aria-label="{{ Js::from(__('Play from the bookmark at :time')) }}.replace(':time', clock(m.at_ms))">
                    <span class="el-time" x-text="clock(m.at_ms)"></span><span x-text="m.tag || {{ Js::from(__('Bookmark')) }}"></span><span class="el-note" x-show="m.note" x-text="m.note"></span>
                </button>
            </template>
            <template x-for="(p, i) in d.pauses" :key="'pc' + i">
                <span class="el-chip el-chip-pause" x-text="{{ Js::from(__('Paused at ')) }} + clock(p.at_ms) + {{ Js::from(__(' for ')) }} + clock(p.paused_ms)"></span>
            </template>
        </div>

        {{-- Screen moments (v1.5): the transcript with the screens between its lines, or all of them as a gallery. --}}
        <div class="el-panels" role="tablist" aria-label="{{ __('Transcript and screens') }}" x-show="(d.screens || []).length" x-cloak>
            <button type="button" role="tab" :aria-selected="panel === 'transcript'" x-on:click="panel = 'transcript'">{{ __('Transcript') }}</button>
            <button type="button" role="tab" :aria-selected="panel === 'screens'" x-on:click="panel = 'screens'" x-text="{{ Js::from(__('Screens ')) }} + (d.screens || []).length">{{ __('Screens') }}</button>
        </div>
        <div class="el-gallery" x-show="panel === 'screens'" x-cloak aria-label="{{ __('Screens of this recording') }}">
            <template x-for="(s, k) in (d.screens || [])" :key="'g' + s.id">
                <button type="button" class="el-screen" x-on:click="openShot(k)" :aria-label="openScreenLabel(s)">
                    <img :src="s.thumb" alt="" loading="lazy">
                    <span class="el-screen-cap"><strong x-text="screenLabel(s)"></strong><span x-show="s.description" x-text="s.description"></span></span>
                </button>
            </template>
        </div>
        <div class="el-empty" x-show="panel === 'transcript' && !d.segments.length">{{ $coming ? __('The transcript appears here when it is ready.') : __('No transcript yet.') }}</div>
        <div class="el-list" x-ref="list" x-show="panel === 'transcript' && d.segments.length" :lang="view === 'original' ? d.language_code : (view === 'urdu' ? 'ur' : {!! $arabic ? "view === 'arabic' ? 'ar' : " : '' !!}null)" aria-label="{{ __('Transcript. Choose a line to play from there.') }}">
            <template x-for="s in screensAt(-1)" :key="'sb' + s.id">
                <button type="button" class="el-screen" x-on:click="openShot(s.index - 1)" :aria-label="openScreenLabel(s)">
                    <img :src="s.thumb" alt="" loading="lazy">
                    <span class="el-screen-cap"><strong x-text="screenLabel(s)"></strong><span x-show="s.description" x-text="s.description"></span></span>
                </button>
            </template>
            <template x-for="(b, bi) in blocks()" :key="'b' + bi + '-' + b.start">
                <div class="el-block" :class="'el-block-' + b.channel">
                    <span class="el-avatar" aria-hidden="true" x-text="initial(d.segments[b.items[0]])"></span>
                    <div class="el-who"><span class="el-spk" :class="'el-spk-' + b.channel" x-text="name(d.segments[b.items[0]])"></span><span class="el-time" x-text="clock(b.start)"></span></div>
                    <div class="el-lines">
                        <template x-for="i in b.items" :key="'s' + i">
                            <div :data-seg="i">
                                <template x-if="!editing">
                                    <button type="button" class="el-line" :data-active="active === i ? '' : null" :aria-current="active === i ? 'true' : null" x-on:click="seekTo(d.segments[i].start_ms)"
                                        :data-hit="isHit(i) ? '' : null"
                                        :data-u="d.segments[i].uncertain ? '' : null" :title="d.segments[i].uncertain ? {{ Js::from(__('The engine was not sure of this line. Click to hear it.')) }} : null">
                                        <template x-if="useWords(i)">
                                            <span><template x-for="(w, wi) in d.segments[i].words" :key="wi"><span><span class="el-w" :data-on="active === i && word === wi ? '' : null"
                                                :data-u="w.u ? '' : null" :title="w.u ? {{ Js::from(__('Not sure of this word. Click to hear it.')) }} : null"
                                                x-on:click="if (w.u) { $event.stopPropagation(); seekTo(w.s); }" x-text="w.t"></span> </span></template></span>
                                        </template>
                                        <template x-if="!useWords(i)"><span><template x-for="(p, pi) in lineParts(i)" :key="pi"><span :class="p.s !== undefined ? 'el-w' : null" :data-sugg="p.s !== undefined ? '' : null" :data-f="p.f ? '' : null"{!! $offers ? ' :data-c="p.c ? \'\' : null"' : '' !!} :title="p.s !== undefined ? {{ Js::from(__('A suggested fix: see below the line')) }} : null"><span
                                            :class="p.u ? 'el-w' : null" :data-u="p.u ? '' : null" :title="p.at !== undefined ? {{ Js::from(__('Not sure of this word. Click to hear it.')) }} : null"
                                            x-on:click="if (p.at !== undefined) { $event.stopPropagation(); seekTo(p.at); }" x-text="p.t"></span></span></template><span class="el-kept" x-show="keptLine(i)" title="{{ __('This line could not be written in the view, so it shows the words as transcribed.') }}"> · original words</span>{!! $offers ? '<template x-for="(n, ni) in ((checkFor(i) || {}).notes || [])" :key="\'c\' + ni"><span>&ensp;<bdi class="el-check-mark"><span x-text="n.say"></span><template x-if="n.heard"><span>: <bdi :lang="d.language_code" x-text="n.heard"></bdi></span></template></bdi></span></template>' : '' !!}</span></template>
                                    </button>
                                </template>
                                <template x-for="s in suggFor(i)" :key="'sg' + s.id">
                                    <p class="el-sugg-row">
                                        <span>{{ __('Suggested:') }} {!! app()->getLocale() === 'ur' ? '<bdi>' : '' !!}“<strong x-text="s.from"></strong>”{!! app()->getLocale() === 'ur' ? '</bdi>' : '' !!} {{ app()->getLocale() === 'ur' ? '←' : '→' }} {!! app()->getLocale() === 'ur' ? '<bdi>' : '' !!}“<strong x-text="s.to"></strong>”{!! app()->getLocale() === 'ur' ? '</bdi>' : '' !!}{!! app()->getLocale() === 'ur' ? '<span x-show="s.reason"> · </span><bdi x-show="s.reason" x-text="s.reason"></bdi>' : '<span x-show="s.reason" x-text="\' · \' + s.reason"></span>' !!}</span>
                                        <button type="button" class="el-btn el-btn-text" :disabled="deciding === s.id" x-on:click="decide(s.id, true)">{{ __('Accept') }}</button>
                                        <button type="button" class="el-btn el-btn-text" :disabled="deciding === s.id" x-on:click="decide(s.id, false)">{{ __('Dismiss') }}</button>
                                    </p>
                                </template>
                                <template x-if="unclear(i) && (d.segments[i].uncertain || d.audio_url)">
                                    <p class="el-check el-unclear">
                                        <span x-show="d.segments[i].uncertain">{{ __('Not heard clearly') }}</span>
                                        <button type="button" class="el-again" x-show="d.audio_url" x-on:click="listenAgain(i)">{{ __('Listen again') }}</button>
                                    </p>
                                </template>
                                <template x-if="d.segments[i].check && !editing">
                                    <p class="el-check" dir="auto"><span class="el-check-who" x-text="d.segments[i].check.label + ' heard:'"></span> <span x-text="d.segments[i].check.text"></span></p>
                                </template>
                                {{-- Under its English line, also where the console reads from the right (console.css turns every p). --}}
                                <template x-if="d.segments[i].mended && !editing">
                                    <p class="el-check" :style="view === 'original' ? 'text-align: left; padding-inline-end: 16px' : null"><span class="el-check-who">{{ __('The engine wrote:') }}</span> <bdi lang="en" x-text="d.segments[i].mended"></bdi></p>
                                </template>
                                <template x-if="editing">
                                    <textarea class="el-edit" rows="2" :aria-label="{{ Js::from(__('Line at :time')) }}.replace(':time', clock(d.segments[i].start_ms))" :disabled="!!(typing(i) || {}).sent"
                                        :value="draft(i)" x-on:focus="field = i" x-on:input="type(i, $el.value)" x-on:blur="leave(i, $el.value)"
                                        x-on:keydown.ctrl.enter.prevent="$el.blur()" x-on:keydown.meta.enter.prevent="$el.blur()"></textarea>
                                </template>
                                <template x-for="w in waiting(i)" :key="'w' + w.key">
                                    <div class="el-line-waiting" role="group" :aria-labelledby="'el-line-waiting-' + w.key" :data-typed="w.key">
                                        <span role="alert" :id="'el-line-waiting-' + w.key">{{ __("This line has a newer text now. What you typed wasn't saved:") }}</span>
                                        <span class="el-line-waiting-words" dir="auto" x-text="w.text"></span>
                                        <span class="el-error" x-show="w.why" x-text="w.why"></span>
                                        <span class="el-line-waiting-tools">
                                            <button type="button" class="el-btn" :disabled="w.sent" x-on:click="again(w)">{{ __('Try again') }}</button>
                                            <button type="button" class="el-btn el-btn-text" :disabled="w.sent" x-on:click="drop(w)">{{ __('Discard') }}</button>
                                        </span>
                                    </div>
                                </template>
                                <template x-for="s in screensAt(i)" :key="'sc' + s.id">
                                    <button type="button" class="el-screen" x-on:click="openShot(s.index - 1)" :aria-label="openScreenLabel(s)">
                                        <img :src="s.thumb" alt="" loading="lazy">
                                        <span class="el-screen-cap"><strong x-text="screenLabel(s)"></strong><span x-show="s.description" x-text="s.description"></span></span>
                                    </button>
                                </template>
                            </div>
                        </template>
                    </div>
                </div>
            </template>
        </div>

        {{-- A screen opened large, with the screens before and after it. --}}
        <div class="el-shot" x-show="shot !== null" x-cloak role="dialog" aria-modal="true" aria-label="{{ __('Screen') }}" x-trap.noscroll="shot !== null" x-on:click.self="shot = null">
            <template x-if="shot !== null && d.screens[shot]">
                <figure class="el-shot-box">
                    <img :src="d.screens[shot].image" :alt="screenLabel(d.screens[shot]) + (d.screens[shot].description ? ': ' + d.screens[shot].description : '')">
                    <figcaption><strong x-text="screenLabel(d.screens[shot])"></strong><span x-show="d.screens[shot].description" x-text="d.screens[shot].description"></span></figcaption>
                    <div class="el-shot-tools">
                        <button type="button" class="el-btn" :disabled="shot === 0" x-on:click="moveShot(-1)">{{ __('Previous') }}</button>
                        <button type="button" class="el-btn" :disabled="shot === d.screens.length - 1" x-on:click="moveShot(1)">{{ __('Next') }}</button>
                        <button type="button" class="el-btn" x-show="$refs.audio" x-on:click="playShot()" x-text="{{ Js::from(__('Play from ')) }} + clock(d.screens[shot].at_ms)"></button>
                        <span class="el-spacer"></span>
                        <button type="button" class="el-btn el-btn-text" x-ref="shotClose" x-on:click="shot = null">{{ __('Close') }}</button>
                    </div>
                </figure>
            </template>
        </div>

        @if ($data['audio_url'])
            <div class="el-dock" role="group" aria-label="{{ __('Player') }}">
                <audio x-ref="audio" preload="metadata" src="{{ $data['audio_url'] }}"></audio>
                <button type="button" class="el-play" x-on:click="toggle()" :aria-label="playing ? {{ Js::from(__('Pause')) }} : {{ Js::from(__('Play')) }}">
                    <span class="el-i el-i-play" x-show="!playing" aria-hidden="true"></span>
                    <span class="el-i el-i-pause" x-show="playing" x-cloak aria-hidden="true"></span>
                </button>
                <button type="button" class="el-back" x-on:click="jump(-10)" aria-label="{{ __('Back 10 seconds') }}">−10</button>
                <button type="button" class="el-fwd" x-on:click="jump(10)" aria-label="{{ __('Forward 10 seconds') }}">+10</button>
                <span class="el-time el-now" x-text="clock(now)"></span>
                <div class="el-wave" x-on:click="onTimeline($event)" role="slider" aria-label="{{ __('Position') }}" aria-valuemin="0" :aria-valuemax="Math.round(d.duration_ms / 1000)"
                    :aria-valuenow="Math.round(now / 1000)" :aria-valuetext="{{ Js::from(__(':now of :total')) }}.replace(':now', clock(now)).replace(':total', clock(d.duration_ms))">
                    <div class="el-wave-bars"><template x-for="(h, bi) in bars()" :key="'w' + bi"><span :style="'height:' + h + '%'"></span></template></div>
                    <div class="el-wave-played" :style="'clip-path: inset(0 ' + (100 - parseFloat(pct(now))) + '% 0 0)'"><div class="el-wave-bars"><template x-for="(h, bi) in bars()" :key="'p' + bi"><span :style="'height:' + h + '%'"></span></template></div></div>
                    <template x-for="(p, i) in d.pauses" :key="'p' + i"><span class="el-tick el-tick-pause" :style="'left:' + pct(p.at_ms)"></span></template>
                    <template x-for="(m, i) in d.markers" :key="'m' + i"><span class="el-tick" :style="'left:' + pct(m.at_ms)"></span></template>
                </div>
                <span class="el-time el-total" x-text="clock(d.duration_ms)"></span>
                <select class="el-speed" x-on:change="setRate($event.target.value)" aria-label="{{ __('Playback speed') }}">
                    <template x-for="r in [0.5, 0.75, 1, 1.25, 1.5, 1.75, 2]" :key="r"><option :value="r" :selected="r === rate" x-text="r + '×'"></option></template>
                </select>
                <div class="el-more" x-data="{ open: false }" x-on:click.outside="open = false" x-on:keydown.escape.stop="open = false">
                    <button type="button" class="el-icon" x-on:click="open = !open" :aria-expanded="open" aria-label="{{ __('Player options') }}"><span class="el-i el-i-sliders" aria-hidden="true"></span></button>
                    <div class="el-more-panel" x-show="open" x-cloak x-transition.opacity>
                        <label><input type="checkbox" x-model="skipSilence"> {{ __('Skip silence') }}</label>
                        <label><input type="checkbox" x-model="follow"> {{ __('Follow') }}</label>
                    </div>
                </div>
            </div>
        @elseif ($audioTrash !== null)
            {{-- Its own styles, only on a page that shows it: every other page keeps its HTML (ClassicGoldenTest). --}}
            <style>
                .el-player .el-audio-trash { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; margin-top: 12px; padding: 8px 8px 8px 14px;
                    border-radius: 12px; background: var(--el-btn-bg); color: var(--el-text); font-size: 14px; line-height: 20px; }
                .el-player .el-audio-trash-icon { width: 18px; height: 18px; color: var(--el-muted); flex: none; }
            </style>
            <div class="el-audio-trash" role="status" data-state="{{ $audioTrash }}" x-data="{ busy: false }">
                <x-filament::icon :icon="$audioTrash === 'gone' ? \Filament\Support\Icons\Heroicon::OutlinedInformationCircle : \Filament\Support\Icons\Heroicon::OutlinedTrash" class="el-audio-trash-icon" />
                <span>{{ $audioTrash === 'gone' ? __('This audio was deleted for good. The transcript stays.') : __('Audio is in the Trash. The transcript stays.') }}</span>
                @if ($audioTrash === 'trash' && $entry->canRestoreAudio())
                    <span class="el-spacer"></span>
                    <button type="button" class="el-btn" x-bind:disabled="busy" x-on:click="busy = true; $wire.restoreAudio().finally(() => busy = false)">
                        <span x-show="! busy">{{ __('Restore audio') }}</span><span x-show="busy" x-cloak>{{ __('Restoring…') }}</span>
                    </button>
                @endif
            </div>
        @elseif (! $coming || $entry->savedWithoutAudio())
            <div class="el-empty">{{ $entry->savedWithoutAudio() ? __('No audio in this recording') : __('Audio is not available (still uploading, deleted, or retention expired).') }}</div>
        @endif
    </div>
</x-dynamic-component>
