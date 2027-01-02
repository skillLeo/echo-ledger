{{--
    The group Importing in the page (filament.v2.importing): elImporting is the uploader of every design
    (filament.library.uploader-script: hashing, chunks, resume, cancel), with its own way of showing it. Nothing of how a
    file is sent, queued or tried again is changed here; what is added is what the person sees: one list of the files this
    page holds and of the person's other files that are not ready yet, what each says, when it will be ready, and the way of
    a ready one to its day. What a browser can't know is not said: a closed tab stops its uploads, so a page finds out with
    the browser's own locks whether another tab still sends a file (navigator.locks; they go with their tab, however it
    ended), and keeps the ids of the uploads begun in this browser, never a name. Once a page.
--}}
<script>
    window.elImporting = window.elImporting || ((config, words) => {
        const core = window.ElOnTheWayCore;
        const way = window.ElOnTheWay;
        const base = window.elUploader(config);
        const GOING = ['queued', 'hashing', 'starting', 'uploading', 'finishing', 'paused'];
        /** How long a file that became ready shows it where it stood, before it goes to its day: the eye reads its name first. */
        const READY_MS = 1200;
        /** Long enough to see where a row goes, too short to wait for. */
        const GLIDE_MS = 240;
        /** A file that was sent shows in the server's word within moments. */
        const SENT_MS = 90000;
        const uploads = way.uploads;
        const still = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        /** A row by its key, the same object as long as nothing of it is another: Alpine then leaves the other 119 alone. */
        const kept = new Map();
        const same = (key, id, f, item) => {
            const was = kept.get(key);
            if (was && was.id === id && was.f === f && was.item === item) return was;
            const row = { key, id, f, item };
            kept.set(key, row);
            return row;
        };
        /** Once Alpine has drawn a change, before the browser paints it ($nextTick waits for a timer: a frame may come between). */
        const drawn = () => Promise.resolve().then(() => {}).then(() => {});
        /**
         * The group itself (init). What a row's button calls has the button's own $wire, $refs and $root, looked up from
         * there each time: once its row is gone they find nothing, so what goes on after that is asked of the group.
         */
        let group = null;
        /** Why a file was refused, by the sentence that says it: the uploader keeps the sentence alone. */
        const codes = {};

        const own = {
            w: words,
            /** The server's files not ready yet, as the newest drawing of the page has them. */
            items: [],
            /** The list has no search, filter or view that leaves recordings out: with none in it, there is none yet. */
            first: false,
            /** What stands at each row's end, by its key. */
            soon: {},
            /** The uploads other pages of this browser send now (null: not asked yet, or a browser without locks). */
            held: null,
            /** The uploads of which the server can't know whether a page still sends them, and those of them it was told of. */
            asks: [],
            told: new Set(),
            /** The files the server knows were read once: until then their place is kept free (v2-way-room). */
            loaded: false,
            /** Many files stand behind their heading; Show all unfolds them. */
            unfolded: false,
            many: false,
            online: navigator.onLine,
            said: '',
            wants: null,
            /** An upload whose file can't be read any more, while another is chosen for it. */
            swap: null,
            /** The uploads the person took out, by their recordings, until the server has forgotten them. */
            taken: [],
            /** The recordings whose sound this page sent in full and the server threw away afterwards. */
            lost: [],
            /** The Upload page's look at a big file that is put together (read). */
            looking: core.lookAgain(() => { Promise.resolve(group.$wire.$refresh()).catch(() => {}); }, () => group.files.some((f) => f.state === 'done'), 5000),
            /** How often files were chosen while an upload that stopped stood here (core.inOrder). */
            turns: 0,
            /** When Upload was pressed last. */
            begun: 0,
            /** The time an upload of another browser is looked at again. */
            beat: 0,

            init() {
                base.init.call(this);
                group = this;
                this.off = [];
                for (const [name, online] of [['online', true], ['offline', false]]) {
                    const run = () => { this.online = online; };
                    window.addEventListener(name, run);
                    this.off.push(() => window.removeEventListener(name, run));
                }
                const id = this.$wire ? this.$wire.$id : null;
                this.off.push(window.Livewire.hook('morph', ({ component }) => { if (component.id === id && this.items.length) this.before = this.places(); }));
                this.off.push(window.Livewire.hook('morphed', ({ component }) => { if (component.id === id) this.read(); }));
                this.timer = setInterval(() => this.tick(), 1000);
                this.ask().then(() => { this.read(); this.look(); this.loaded = true; this.$watch('onTheWay', () => this.shout()); this.shout(); });
            },
            destroy() {
                clearInterval(this.timer);
                this.looking.stop();
                (this.off || []).forEach((off) => typeof off === 'function' && off());
            },

            // ---- What is known -----------------------------------------------------------------------------------------

            /** Which uploads a page of this browser sends now, this one's too. */
            async ask() {
                const now = await uploads.ask();
                if (now !== null && (this.held === null || now.join() !== this.held.join())) this.held = now;
                this.tell();
            },
            /** The tab of an upload begun in this browser is closed: the server hears it once, so Needs you counts it at once. Never one this page sends or has sent. */
            tell() {
                if (this.held === null || ! group || ! group.$wire) return;
                const mine = uploads.mine();
                this.held.forEach((id) => this.told.delete(id));
                const ended = this.asks.filter((id) => mine.includes(id) && ! this.held.includes(id) && ! this.told.has(id) && ! this.files.some((f) => f.session === id && (this.going(f) || f.state === 'done')));
                if (ended.length === 0) return;
                ended.forEach((id) => this.told.add(id));
                group.$wire.wayStopped(ended);
            },
            /** The page was drawn: what the server knows of the files now. */
            read() {
                const el = this.$root.parentElement?.querySelector('[data-importing-feed]');
                if (! el) return;
                let feed;
                try { feed = JSON.parse(el.dataset.importingFeed); } catch (e) { return; }
                const now = Date.now();
                way.learn(feed.took);
                this.asks = feed.asks || [];
                this.tell();
                // The Upload page has no list: what becomes of a file is the Library's to say. Only what stopped stands there.
                if (! feed.items) {
                    const all = feed.unfinished.map((i) => ({ ...i, at: now }));
                    this.handOver(all);
                    // Nothing asks by itself on that page: while a big file is put together it looks again, as that can still fail.
                    if (this.files.some((f) => f.state === 'done' && all.some((i) => i.id === f.session && i.there))) this.looking.start(); else this.looking.stop();
                    this.items = all.filter((i) => this.unfinished(i) === 'stopped' || this.files.some((f) => f.session === i.id));
                    return;
                }
                way.heard();
                this.first = !! feed.first;
                // One of which there is no news stays what it was, but for an upload: how long it has been quiet is news each time.
                const old = new Map(this.items.map((i) => [i.id, i]));
                const print = (i) => JSON.stringify([i.step, i.percent, i.line, i.name, i.project]);
                const next = new Map(feed.items.map((i) => [i.id, i.step !== 'upload' && old.has(i.id) && ! old.get(i.id).ready && print(old.get(i.id)) === print(i) ? old.get(i.id) : { ...i, at: now }]));
                const ended = new Map(feed.ended.map((i) => [i.id, i]));
                const ready = (item) => { this.leave(item.id); this.say(item.name, this.w.isReady); return { ...item, ready: ended.get(item.id) }; };
                const list = [];
                for (const item of this.items) {
                    if (next.has(item.id)) { list.push(next.get(item.id)); next.delete(item.id); } else if (item.ready) list.push(item); else if (ended.get(item.id)?.ready) list.push(ready(item));
                }
                list.push(...next.values());
                for (const f of this.files) {
                    if (f.state !== 'done' || ! f.session || list.some((i) => i.id === f.session)) continue;
                    // It was ready before the page heard of it; or it is its day's (it could not be transcribed, it was deleted).
                    if (ended.get(f.session)?.ready && ! f.gone) list.push(ready({ id: f.session, name: this.bare(f.name) }));
                    else if (ended.has(f.session) || now - f.doneAt > 10000) f.gone = true;
                }
                this.handOver(list);
                feed.items.forEach((i) => way.hear(i.id, i.step ? i : null, now));
                const before = this.before;
                const moved = list.length < this.items.length;
                this.before = null;
                this.items = list;
                this.hold();
                this.look();
                if (before && moved) drawn().then(() => this.glide(before));
            },
            /** A file this page sent in full and the server threw away: its row is the server's again, as after a reload. */
            handOver(items) {
                const gone = this.files.filter((f) => f.state === 'done' && core.thrownAway(items.find((i) => i.id === f.session), f.sentAt));
                if (gone.length === 0) return;
                for (const f of gone) {
                    this.letGo(f);
                    this.held = (this.held || []).filter((id) => id !== f.session);
                    this.lost = [...this.lost.filter((id) => id !== f.session), f.session];
                    const item = items.find((i) => i.id === f.session);
                    this.say(item.name, this.lineOf({ f: null, item }));
                }
                this.files = this.files.filter((f) => ! gone.includes(f));
            },
            /** Each second: how fast a file goes up, what its row's end says, and which uploads are sent from this browser. */
            tick() {
                if (this.rows.length === 0 && this.asks.length === 0) return;
                const now = Date.now();
                for (const f of this.files) {
                    if (f.state === 'uploading') f.pace = core.nextPace(f.pace, f.size ? (f.sent / f.size) * 100 : 0, now);
                    else if (! ['starting', 'finishing'].includes(f.state)) f.pace = null;
                    if (f.state === 'done' && ! f.doneAt) { f.doneAt = now; this.say(f.name, this.w.sent); }
                    if (f.state !== f.told) {
                        if (f.state === 'failed' && ! codes[f.message]) f.file.slice(0, 1).arrayBuffer().catch(() => { f.unreadable = true; });
                        if (['failed', 'refused'].includes(f.state)) this.say(f.name, this.lineOf({ f, item: null }));
                        f.told = f.state;
                    }
                    if (f.session && ! this.going(f)) this.letGo(f);
                }
                if (now - (this.asked || 0) > 5000) { this.asked = now; if (this.asks.length || this.items.some((i) => i.step === 'upload')) this.ask(); }
                if (now - this.beat > 30000 && this.items.some((i) => i.step === 'upload')) this.beat = now;
                this.look(now);
            },
            look(now = Date.now()) {
                for (const row of this.rows) {
                    const line = way.soon(way.lineOf(row.id || row.key, this.known(row, now), now));
                    if ((this.soon[row.key] || '') !== line) this.soon[row.key] = line;
                }
            },
            /** What this page knows of a row's time; undefined: the server's word counts. */
            known(row, now) {
                const { f, item } = row;
                if (item && item.ready) return null;
                if (item && item.step !== 'upload') return undefined;
                if (! f) return null;
                const upload = { step: 'upload', sound: f.duration ? f.duration / 60000 : null, eta: null, done: 0, since: 0, plain: !! f.language && f.language !== 'ur' };
                if (f.state === 'uploading') return { ...upload, upload: core.secondsLeft(f.pace, now) };
                if (f.state === 'finishing') return { ...upload, upload: 0 };
                if (f.state === 'done' && f.doneAt && now - f.doneAt <= SENT_MS) return { ...upload, upload: 0, since: (now - f.doneAt) / 1000 };
                return null;
            },
            say(name, line) { this.said = name + ': ' + line; },

            /**
             * The server didn't answer six times, with the internet there: the uploader has stopped and waits for a press. Only
             * without internet does it go on by itself, once that is back (elUploader init).
             */
            halted(f) { return f.state === 'paused' && this.online && ! f.running; },
            going(f) { return GOING.includes(f.state) && ! this.halted(f); },

            /** What a page above the list makes room for (Get started, filament.widgets.first-day): how many stand here, and whether one has begun. */
            get onTheWay() { const ats = this.rows.map((row) => this.at(row)); return ats.length + (ats.some((at) => at !== 'chosen') ? '+' : ''); },
            shout() { window.dispatchEvent(new CustomEvent('el-way', { detail: { rows: parseInt(this.onTheWay, 10), begun: this.onTheWay.endsWith('+') } })); },

            // ---- The rows ----------------------------------------------------------------------------------------------

            /** The files of this page in the order they were chosen, after the person's others; those chosen beside one that stopped, over them. None stands twice. */
            get rows() {
                const files = this.files.filter((f) => f.state !== 'cancelled' && ! f.gone);
                const here = new Map(files.filter((f) => f.session).map((f) => [f.session, f]));
                const items = new Map(this.items.map((i) => [i.id, i]));
                const own = core.inOrder(files);
                const rowOf = (f) => same('f' + f.key, f.session || null, f, (f.session && items.get(f.session)) || null);
                return [
                    ...own.first.map(rowOf),
                    ...this.items.filter((i) => ! here.has(i.id) && ! this.taken.includes(i.id)).map((item) => same('s' + item.id, item.id, null, item)),
                    ...own.rest.map(rowOf),
                ];
            },
            /** Where a row is: chosen, waiting, up, stopped, server. */
            at({ f, item }) {
                if (item && (item.ready || (item.step !== 'upload' && (! f || f.state === 'done')))) return 'server';
                if (f && this.halted(f)) return 'stopped';
                if (f) return { waiting: 'chosen', queued: 'waiting', failed: 'stopped', refused: 'stopped', duplicate: 'stopped', done: 'server' }[f.state] || 'up';
                if (item.there) return 'server';
                return { up: 'up', stopped: 'stopped', quiet: 'server' }[this.unfinished(item)];
            },
            unfinished(item) {
                return core.unfinished({ held: (this.held || []).includes(item.id), mine: this.held !== null && uploads.mine().includes(item.id), said: item.stopped, quiet: item.quiet + Math.max(0, this.beat - item.at) / 1000 });
            },
            get folds() { return this.many && (this.unfolded || this.inSight.length < this.rows.length); },
            get inSight() {
                const rows = this.rows;
                // Many files fold behind their heading and stay so until the last is through: one that ends never unfolds the rest.
                if (rows.length === 0) { queueMicrotask(() => { this.many = false; this.unfolded = false; }); return rows; }
                if (rows.length > core.FEW && ! this.many) queueMicrotask(() => { this.many = true; });
                if (this.unfolded || (! this.many && rows.length <= core.FEW)) return rows;
                const shown = new Set(core.folded(rows.map((row) => ({ key: row.key, at: this.at(row) }))).map((r) => r.key));
                return rows.filter((row) => shown.has(row.key));
            },
            get heading() {
                const ats = this.rows.map((row) => this.at(row));
                if (ats.length && ats.every((at) => at === 'chosen')) return this.w.chosen;
                // Stopped ones beside files that only were chosen: nothing of them goes up now.
                return ats.length && ats.every((at) => at === 'stopped' || at === 'chosen') ? this.w.notUploaded : this.w.importing;
            },
            /** A page can't send a file once its tab is closed; once all of this page's are sent, it can go. */
            get note() {
                if (this.files.some((f) => this.going(f))) return this.w.keepOpen;
                const sent = this.files.filter((f) => f.state === 'done' && ! f.gone);
                return sent.length && ! this.files.some((f) => ['waiting', 'failed'].includes(f.state) || this.halted(f)) && ! sent.every((f) => this.items.some((i) => i.id === f.session && i.ready))
                    && ! this.items.some((i) => this.lost.includes(i.id) && i.step === 'upload' && ! sent.some((f) => f.session === i.id)) ? this.w.mayClose : '';
            },
            fill: way.fill,
            /** A file's name as the server makes its title of it (ConsoleUploads::titleFromFileName). */
            bare(name) { return name.replace(/(.)\.[^.]*$/, '$1').replaceAll('_', ' ').trim().slice(0, 200); },
            nameOf({ f, item }) {
                // What kind of file it is says why it was refused.
                if (f && f.state === 'refused') return f.name;
                return item && item.ready ? item.ready.name : (item ? item.name : this.bare(f.name));
            },
            nameHalves: core.halves,
            /** Its name as the list shortens it: a file's in the middle, the title of a ready one at its end. */
            halvesOf(row) { return row.item?.ready && row.item.ready.name !== row.item.name ? [this.nameOf(row), ''] : core.halves(this.nameOf(row)); },
            /** Its sign: a film, a sound, or a file this page can't send. */
            signOf({ f, item }) {
                if (f && f.state === 'refused' && f.size > 0) return 'file';
                return (f ? core.isFilm(f.name, f.type) : item.film) ? 'film' : 'wave';
            },
            urlOf({ f, item }) { return (item && item.url) || (f && f.url) || null; },
            lineOf(row) {
                const { f, item } = row;
                const w = this.w;
                if (item && item.ready) return item.ready.from ? '' : item.ready.line;
                if (item && item.step !== 'upload' && (! f || f.state === 'done')) return item.line;
                if (f) {
                    const percent = this.percent(f) + '%';
                    switch (f.state) {
                        case 'waiting': return f.other ? this.fill(w.different, { size: this.size(f.size) }) : this.size(f.size);
                        case 'queued': return w.queued;
                        case 'hashing': return f.hashed === null ? w.hashing : this.fill(w.hashingPart, { percent: this.percent(f) });
                        case 'starting': return w.starting;
                        case 'uploading': return f.sent + f.inflight > 0 ? this.fill(w.uploading, { percent: Math.min(99, this.percent(f)) }) : w.starting;
                        case 'finishing': return w.checking;
                        case 'paused': return this.online ? w.noAnswer : w.offline;
                        case 'done': return this.$root.classList.contains('is-page') ? w.sentPage : w.sent;
                        case 'failed': if (f.unreadable) return w.unreadable;
                            return this.why(f) || (f.sent > 0 ? this.fill(w.interruptedAt, { percent: Math.min(99, parseInt(percent, 10)) }) : w.interrupted);
                        default: return f.message;
                    }
                }
                if (item.there) return w.checking;
                const at = this.unfinished(item);
                if (at === 'up') return item.percent ? this.fill(w.uploading, { percent: item.percent }) : w.starting;
                if (at === 'quiet') return item.percent ? this.fill(w.part, { percent: item.percent }) : w.queued;
                return item.percent ? this.fill(w.chooseAgainAt, { percent: item.percent }) : w.chooseAgain;
            },
            /** The same in fewer words, for a phone: the ring says how far it is. */
            shortOf({ f, item }) { return item && ! item.ready && item.step !== 'upload' && (! f || f.state === 'done') ? item.short : null; },
            /** The reason a person can use, in the server's words; null where the upload was interrupted and nobody can do more than try again. */
            why(f) {
                const { code, status } = codes[f.message] || {};
                if (code === 'budget_exceeded') return this.w.limit;
                return status === 0 || status === 429 || (status >= 500 && status !== 507) || ! status ? null : f.message;
            },
            /** The plan's month is used up: nothing went wrong, and trying again can't help. */
            limited(f) { return f.state === 'failed' && (codes[f.message] || {}).code === 'budget_exceeded'; },
            /** Signed out: the page has to be loaded again first, as its sentence says. */
            signedOut(f) { return [401, 419].includes((codes[f.message] || {}).status); },
            stoppedRed(row) { return this.at(row) === 'stopped' && ! (row.f && (row.f.state === 'duplicate' || this.limited(row.f))); },

            /** {value, still}: how far it is, null where nobody knows (an empty circle); no ring where nothing goes on. */
            ringOf(row) {
                const { f, item } = row;
                if (item && item.ready) return { value: 100 };
                if (item && item.step !== 'upload' && (! f || f.state === 'done')) return { value: item.percent };
                if (f) {
                    const some = f.sent > 0 ? this.percent(f) : null;
                    if (this.halted(f)) return null;
                    if (f.state === 'queued' || f.state === 'paused') return some === null ? null : { value: some, still: true };
                    if (f.state === 'hashing') return { value: null };
                    if (f.state === 'starting' || f.state === 'uploading') return { value: f.sent + f.inflight > 0 ? this.percent(f) : null };
                    return ['finishing', 'done'].includes(f.state) ? { value: 100 } : null;
                }
                if (item.there) return { value: 100 };
                const at = this.unfinished(item);
                return at === 'up' ? { value: item.percent || null } : (at === 'quiet' && item.percent ? { value: item.percent, still: true } : null);
            },
            /** As Alpine binds them: each reads its row (this.row) when it is asked, as the row of a key changes. */
            ringAttributes: {
                ['x-bind:class']() { return { 'is-still': !! this.ringOf(this.row)?.still, 'is-none': this.partOf(this.row) === null }; },
                ['x-bind:style']() { return { '--ring': String(this.partOf(this.row) ?? 0) }; },
                ['x-bind:role']() { return this.partOf(this.row) === null ? null : 'progressbar'; },
                ['x-bind:aria-hidden']() { return this.partOf(this.row) === null ? 'true' : null; },
                ['x-bind:aria-label']() { return this.partOf(this.row) === null ? null : this.fill(this.w.progress, { title: this.nameOf(this.row) }); },
                ['x-bind:aria-valuemin']() { return this.partOf(this.row) === null ? null : '0'; },
                ['x-bind:aria-valuemax']() { return this.partOf(this.row) === null ? null : '100'; },
                ['x-bind:aria-valuenow']() { return this.partOf(this.row); },
            },
            partOf(row) { return this.ringOf(row)?.value ?? null; },
            /** A recording the server makes the text of has what a row of the list has for its menu, the keys and a drag. */
            madeOf(row) { return !! row.item && ! row.item.ready && row.item.step !== 'upload'; },
            rowAttributes: {
                ['x-bind:data-way']() { return this.at(this.row); },
                ['x-bind:data-way-id']() { return this.row.id; },
                ['x-bind:class']() { return { 'is-ready': !! this.row.item?.ready, 'is-named': !! this.row.item?.ready && this.row.item.ready.name !== this.row.item.name,
                    // One of many that only wait, in the opened list: its name alone, its line said and not shown a hundred times.
                    'is-next': this.many && this.unfolded && this.row.f?.state === 'queued' && ! this.row.f.sent }; },
                ['x-bind:data-recording']() { return this.madeOf(this.row) ? this.row.id : null; },
                ['x-bind:data-state']() { return this.madeOf(this.row) ? 'transcribing' : null; },
                ['x-bind:data-project']() { return this.madeOf(this.row) ? this.row.item.project : null; },
                ['x-bind:draggable']() { return this.madeOf(this.row) ? 'true' : null; },
            },
            soonOf(row) { return this.soon[row.key] || ''; },

            // ---- What the person does ------------------------------------------------------------------------------------

            /** A row opens its recording, never while this page sends it: that would leave the page and stop it. */
            opens(row) { return !! this.urlOf(row) && ! (row.f && ! ['done', 'duplicate'].includes(row.f.state)) && this.at(row) !== 'up'; },
            openRow(row, e) {
                if (! row.id || this.$root.classList.contains('is-page') || ! window.matchMedia('(min-width: 1024px)').matches || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) return;
                e.preventDefault();
                this.$wire.selectRecording(row.id);
            },
            quietOf(row) {
                if (row.f) {
                    if (this.unsent(row.f)) return this.w.remove;
                    return (GOING.includes(row.f.state) && row.f.state !== 'finishing') || row.f.state === 'failed' ? this.w.cancel : '';
                }
                return row.item && ! row.item.ready && row.item.step === 'upload' && ! row.item.there && this.unfinished(row.item) === 'stopped' ? this.w.cancel : '';
            },
            /** Nothing of it is at the server: it only leaves this list. */
            unsent(f) { return ['waiting', 'refused', 'duplicate'].includes(f.state) || (f.state === 'failed' && ! f.id && ! f.session); },
            canAgain(row) {
                if (row.f) return (row.f.state === 'failed' && ! this.limited(row.f) && ! this.signedOut(row.f)) || this.halted(row.f);
                return this.at(row) === 'stopped';
            },
            /** What its button does: a browser can't open a file again by itself, so a page that has it no more asks for it. */
            againWord(row) { return row.f && ! row.f.unreadable ? this.w.again : this.w.choose; },
            async away(row, e) {
                // The second click of a double click on Upload (on a phone the rows come up under the finger).
                if (Date.now() - this.begun < 800) return;
                this.next(e);
                const { f, id, item } = row;
                if (f && this.unsent(f)) { this.dismiss(f); return; }
                // Only looked at so far: nothing of it was sent, and the upload that stopped stays as it is.
                if (f && f.maybe) { f.session = null; await base.cancel.call(group, f); return; }
                // Its Try again was refused before the server named the upload to it: what is there of it goes all the same.
                if (f && ! f.id && item && item.recording) f.id = item.recording;
                if (id) {
                    this.taken = [...this.taken, id];
                    uploads.keep(uploads.mine().filter((i) => i !== id));
                }
                // Without a file on this page: the uploader's own Cancel, by the upload's id.
                await base.cancel.call(group, f || { state: 'failed', id: item.recording });
                // One that was finished already stays, and the next drawing of the page has it again.
                if (id) setTimeout(() => { this.taken = this.taken.filter((i) => i !== id); }, 3000);
            },
            again(row, e) {
                this.next(e);
                if (row.f && ! row.f.unreadable) { group.retry(row.f); return; }
                if (row.f) this.swap = row.f; else this.wants = row.item;
                this.pick();
            },
            begin() {
                this.begun = Date.now();
                this.start();
                // The button goes with its line: the keyboard stands on the group's heading then, and a screen reader reads it.
                setTimeout(() => this.$refs.title.focus({ preventScroll: true }), 50);
            },
            /**
             * After a key (a click without a pointer has no count) whose row or button goes, the keyboard stays near: in a
             * row beside it, at the group's heading, or, when the group goes with its last file, at what stands there then.
             */
            next(e) {
                if (e.detail !== 0) return;
                const row = e.target.closest('.v2-way-row');
                const near = [row, row.nextElementSibling, row.previousElementSibling];
                setTimeout(() => {
                    if (document.activeElement && document.activeElement !== document.body && document.activeElement.isConnected && document.activeElement.offsetParent) return;
                    const beside = near.filter((el) => el && el.isConnected).flatMap((el) => Array.from(el.querySelectorAll('a, button')));
                    const list = group.$root.closest('.fi-ta-main');
                    const under = list ? list.querySelectorAll('.fi-ta-record a[href], .fi-ta-empty-state :is(a, button)') : [group.$root.querySelector('.el-drop')];
                    [...beside, group.$refs.title, ...under].find((el) => el && el.offsetParent !== null)?.focus({ preventScroll: true });
                }, 50);
            },

            // ---- The uploader's own steps, listened to ---------------------------------------------------------------------

            add(list) {
                const known = new Set(this.files.map((f) => f.key));
                // One that left this list (it is its day's, or not in the view that is open) can be chosen again.
                this.files = this.files.filter((f) => ! f.gone);
                const turn = this.rows.some((row) => this.at(row) === 'stopped') ? ++this.turns : 0;
                base.add.call(this, list);
                const added = this.files.filter((f) => ! known.has(f.key));
                const wants = this.wants;
                const swap = this.swap;
                this.wants = this.swap = null;
                if (swap && added.length) this.dismiss(swap);
                for (const f of added) {
                    Object.assign(f, { session: null, pace: null, doneAt: 0, told: '', gone: false, unreadable: false, maybe: null, waits: false, front: 0, asked: !! wants, other: false, sentAt: 0 });
                    if (f.state !== 'waiting') continue;
                    f.front = turn;
                    // It may be the rest of an upload that stopped: of the one whose row asked for it, or of one with its name and
                    // size. Only its hash says so (open): until then it is looked at, and nothing of it is sent.
                    const row = [wants, ...this.items].find((i) => i && i.step === 'upload' && i.size === f.size && (i === wants || i.file === f.name) && ! this.taken.includes(i.id) && this.unfinished(i) !== 'up');
                    if (row && ! this.files.some((o) => o !== f && [o.session, o.maybe].includes(row.id))) Object.assign(f, { maybe: row.id, session: row === wants ? row.id : null, state: 'queued', message: '' });
                    // Asked for by a stopped upload's Choose file, and not even as large: another file.
                    else if (! row) f.other = f.asked;
                }
                this.pump();
            },
            /** The uploader has its hash and would begin now. It goes on by itself only with the same sound, and into the project and language chosen now. */
            async open(f) {
                if (f.maybe) {
                    const upload = this.items.find((i) => i.id === f.maybe);
                    const is = upload ? core.restOf(upload, { sha: f.sha, project: this.clientId, language: this.language }) : 'other';
                    Object.assign(f, { maybe: null, session: is === 'other' ? null : upload.id, clientId: this.clientId || null, language: this.language || null });
                    if (is !== 'goes') {
                        f.other = is === 'other' && f.asked;
                        f.waits = true;
                        throw new Error('');
                    }
                }
                return base.open.call(this, f);
            },
            async run(f) {
                await base.run.call(this, f);
                // Another file, or meant for somewhere else now: it is ready to upload, as every file that was just chosen.
                if (f.waits) Object.assign(f, { waits: false, state: 'waiting', message: '' });
            },
            /** What the server says of a file from the moment it is asked to put it together counts (handOver): it may throw it away before its answer is heard. */
            call(f, method, url, ...more) {
                if (method === 'POST' && url.endsWith('/complete')) f.sentAt = Date.now();
                return base.call.call(this, f, method, url, ...more);
            },
            accept(f, state) {
                base.accept.call(this, f, state);
                if (! state.session_id) return;
                f.session = state.session_id;
                uploads.keep([...uploads.mine().filter((id) => id !== f.session), f.session]);
                this.grab(f);
            },
            failure(res) {
                const error = base.failure.call(this, res);
                codes[error.message] = { code: res.json && res.json.code, status: res.status };
                return error;
            },
            /** This page sends it: another one of this browser can see that, as long as this tab lives. */
            grab(f) {
                if (f.letGo || ! navigator.locks) return;
                f.letGo = () => {};
                navigator.locks.request(uploads.LOCK + f.session, { ifAvailable: true }, (lock) => (lock ? new Promise((done) => { f.letGo = done; }) : null)).catch(() => {});
            },
            letGo(f) {
                if (f.letGo) { f.letGo(); f.letGo = null; }
                if (f.state === 'done') uploads.keep(uploads.mine().filter((id) => id !== f.session));
            },

            // ---- The way of a ready one to its day -------------------------------------------------------------------------

            /** Ready: its row in the list waits until the eye has read it here. */
            leave(id) {
                setTimeout(() => {
                    const before = this.places();
                    this.items = this.items.filter((i) => i.id !== id);
                    this.files.filter((f) => f.session === id).forEach((f) => { f.gone = true; });
                    this.hold();
                    drawn().then(() => this.glide(before));
                }, READY_MS);
            },
            /** The rows that still stand in the group are not in the list; a heading over nothing else neither. */
            hold() {
                const list = this.$root.closest('.fi-ta-main');
                if (! list) return;
                list.querySelectorAll('[data-way-hold]').forEach((el) => el.removeAttribute('data-way-hold'));
                for (const { id } of this.items.filter((i) => i.ready)) {
                    const row = list.querySelector('[data-recording="' + CSS.escape(id) + '"]:not(.v2-way-row)')?.closest('.fi-ta-record, .fi-ta-row');
                    if (! row) continue;
                    row.setAttribute('data-way-hold', '');
                    const head = row.previousElementSibling;
                    const next = row.nextElementSibling;
                    if (head && head.matches('.fi-ta-group-header') && ! (next && next.matches('.fi-ta-record, .fi-ta-row'))) head.setAttribute('data-way-hold', '');
                }
            },
            /** Where the rows on screen are: by the element, and a file's by its id too, as another row takes over from it. */
            places() {
                const places = { of: new Map(), files: new Map() };
                if (still()) return places;
                const list = this.$root.closest('.fi-ta-main') || this.$root;
                for (const el of list.querySelectorAll('.v2-way-head, .v2-way-choice, .v2-way-row, .fi-ta-group-header, .fi-ta-record')) {
                    const { top, bottom, height } = el.getBoundingClientRect();
                    if (height === 0 || bottom < 0 || top > window.innerHeight) continue;
                    places.of.set(el, top);
                    if (el.dataset.wayId) places.files.set(el.dataset.wayId, top);
                }
                return places;
            },
            /** Every row that changed its place goes there in one short movement, the file over the rows between. */
            glide(before) {
                if (before.of.size === 0) return;
                for (const [el, top] of this.places().of) {
                    const id = el.querySelector('[data-recording]')?.dataset.recording;
                    const handed = before.of.has(el) || ! id ? undefined : before.files.get(id);
                    const from = before.of.get(el) ?? handed;
                    const ease = { duration: GLIDE_MS, easing: 'cubic-bezier(0.2, 0, 0, 1)' };
                    if (from === undefined) el.animate([{ opacity: 0 }, { opacity: 1 }], ease);
                    else if (Math.abs(from - top) >= 1) {
                        const moving = el.animate([{ transform: 'translateY(' + (from - top) + 'px)' }, { transform: 'none' }], ease);
                        if (handed !== undefined) {
                            el.setAttribute('data-way-over', '');
                            moving.onfinish = moving.oncancel = () => el.removeAttribute('data-way-over');
                        }
                    }
                }
            },
        };
        // Property by property, as both have getters: spread, they would be read once and never again.
        return Object.defineProperties({}, { ...Object.getOwnPropertyDescriptors(base), ...Object.getOwnPropertyDescriptors(own) });
    });
</script>
