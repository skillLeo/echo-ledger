{{--
    When a recording on its way will be ready ("Ready in about 6 min"), on a page of the console: the Library's and a
    project's rows, the recording page and the group Importing. An element with data-on-the-way carries what the server knows
    of its recording now (OnTheWay::of, its id and, once on the page, took); its data-ready-in child says the minutes, worked
    out here by resources/js/on-the-way-core.cjs. Nothing is asked of the server: each drawing of the page brings its word,
    and in between the clock counts on. Without news for a while nothing is said. Once a page (it is not sent again with
    each redraw).
--}}
<script>
    {!! file_get_contents(resource_path('js/on-the-way-core.cjs')) !!}
</script>
<script>
    (() => {
        if (window.ElOnTheWay) return;
        const core = window.ElOnTheWayCore;
        const words = @js(\App\Filament\Support\ImportingWords::ready());
        /** What the server said has to be this new: a page that hears nothing says nothing. */
        const NEWS_MS = 150000;
        const LOOK_MS = 5000;
        const steps = new Map();
        const said = new Map();
        let took = [];
        let heardAt = 0;

        /** A value in its sentence; right to left each in a piece of its own, a share with its percent sign ("42%", never "%42"). */
        const fill = (sentence, values) => sentence.replace(/:([a-z]+)(%?)/g, (whole, name, sign) => {
            if (! (name in values)) return whole;
            return document.documentElement.dir === 'rtl' ? '\u2068' + values[name] + sign + '\u2069' : values[name] + sign;
        });
        /** "Ready in about 6 min", "… 1 h 20 min", "Taking longer than usual"; '' for nothing. */
        const soon = (line) => {
            if (line === 'long') return words.long;
            if (! line) return '';
            const h = Math.floor(line / 60);
            const m = line % 60;
            return fill(words.readyIn, { time: [h ? fill(words.hours, { n: h }) : '', m || ! h ? fill(words.minutes, { n: m }) : ''].filter(Boolean).join(' ') });
        };
        /** The server's newest word of the recording [id]; null once it is not on its way any more. */
        const hear = (id, fact, now = Date.now()) => {
            if (fact === null || fact.step === 'upload') {
                if (steps.delete(id) || fact === null) said.delete(id);
                return;
            }
            steps.set(id, core.nextStep(steps.get(id) || null, fact, now));
        };
        /** What stands at [id]'s row now, by its step at the server or by what the page itself [known]s of its upload. */
        const lineOf = (id, known = undefined, now = Date.now()) => {
            const step = steps.get(id);
            const k = known !== undefined ? known : (step && now - heardAt <= NEWS_MS ? core.knownOf(step, now) : null);
            const next = core.lineFor(k, took, said.get(id) || null, now);
            if (next.said) said.set(id, next.said); else said.delete(id);
            return next.line;
        };
        const draw = () => {
            document.querySelectorAll('[data-on-the-way]').forEach((el) => {
                const at = el.querySelector('[data-ready-in]');
                if (! at) return;
                const text = soon(lineOf(el.dataset.onTheWayId));
                if (at.textContent !== text) at.textContent = text;
                el.toggleAttribute('data-soon', text !== '');
            });
        };
        /** The page was drawn: each element's word is the newest. */
        const read = () => {
            heardAt = Date.now();
            const here = new Set();
            document.querySelectorAll('[data-on-the-way]').forEach((el) => {
                let fact = null;
                try { fact = JSON.parse(el.dataset.onTheWay); } catch (e) { return; }
                if (fact.took) took = fact.took;
                here.add(el.dataset.onTheWayId);
                hear(el.dataset.onTheWayId, fact, heardAt);
            });
            document.querySelectorAll('[data-on-the-way-took]').forEach((el) => { try { took = JSON.parse(el.dataset.onTheWayTook); } catch (e) { /* none */ } });
            stopped();
            askAgain();
            draw();
        };
        /**
         * The uploads of this browser: the ids of those begun in it (never a name), and which a page of it sends now (null:
         * not asked yet, or a browser without locks). A page holds a lock for each file it sends, and the browser takes it
         * back with the tab, however that ended.
         */
        const MINE = 'el-uploads';
        const uploads = {
            LOCK: 'el-upload:',
            held: null,
            mine: () => { try { return JSON.parse(localStorage.getItem(MINE) || '[]'); } catch (e) { return []; } },
            keep: (ids) => { try { localStorage.setItem(MINE, JSON.stringify(ids.slice(-200))); } catch (e) { /* private window */ } },
            async ask() {
                if (! navigator.locks || ! navigator.locks.query) return null;
                try {
                    const { held } = await navigator.locks.query();
                    uploads.held = held.filter((l) => l.name.startsWith(uploads.LOCK)).map((l) => l.name.slice(uploads.LOCK.length)).sort();
                } catch (e) { /* a page without them */ }
                return uploads.held;
            },
        };
        /** The recording page of an upload from a browser: whether it still goes up, or stopped with its tab. */
        const stopped = () => document.querySelectorAll('[data-way-upload]').forEach((el) => {
            const id = el.dataset.wayUpload;
            el.toggleAttribute('data-stopped', core.unfinished({ held: (uploads.held || []).includes(id), mine: uploads.held !== null && uploads.mine().includes(id), quiet: Number(el.dataset.quiet) }) === 'stopped');
        });
        const askAgain = () => { if (document.querySelector('[data-way-upload]')) uploads.ask().then(stopped); };
        window.ElOnTheWay = { uploads, soon, hear, lineOf, fill, learn: (numbers) => { if (numbers.length) took = numbers; }, heard: () => { heardAt = Date.now(); } };
        const start = () => { window.Livewire.hook('morphed', read); read(); };
        if (window.Livewire) start(); else document.addEventListener('livewire:init', () => { window.Livewire.hook('morphed', read); document.addEventListener('livewire:initialized', read, { once: true }); }, { once: true });
        setInterval(() => { if (! document.hidden && steps.size) draw(); }, LOOK_MS);
    })();
</script>
