// A file on its way from the upload to the finished recording (the Library's group Importing, the recording page's steps):
// what is known of it, worked out the way the computer app does (desktop/src/v2/library/readyIn.ts, lib/uploadsNow.ts), so
// both say the same minutes of the same file. Only measured numbers: while one of them isn't known nothing is said. Plain
// functions with no browser in them, so a test runs them under Node (tests/js/on-the-way-core.test.mjs); pages use them
// through window.ElOnTheWayCore.
(function (root, factory) {
    const core = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = core;
    } else {
        root.ElOnTheWayCore = core;
    }
})(typeof self !== 'undefined' ? self : this, function () {
    const MINUTE = 60000;
    const sum = (numbers) => numbers.reduce((a, b) => a + b, 0);

    /** The usual one: half are less, half are more, so a single odd one changes nothing. Of none: 0. */
    function median(numbers) {
        if (numbers.length === 0) return 0;
        const sorted = [...numbers].sort((a, b) => a - b);
        const half = sorted.length >> 1;
        return sorted.length % 2 ? sorted[half] : (sorted[half - 1] + sorted[half]) / 2;
    }

    // ---- The rest of an upload, by its measured speed -------------------------------------------------------------------

    /** A time left needs this much of the file… */
    const MEASURED_PERCENT = 10;
    /** …over this long, in two steps or more: one fast part says nothing about the rest. */
    const MEASURED_MS = 10000;
    /** The newest so much of the file says how fast it goes: less of it, and the time left would go up and down with each wave of the network. */
    const NEWEST_PERCENT = 40;
    /** A step this many times slower or faster than the usual one isn't at the same speed: a sleep, a pause or another network lies between. */
    const APART = 3;
    /** Nothing new for this many steps' time: the speed is not that speed any more, and the time goes. */
    const QUIET_STEPS = 3;

    /** Milliseconds for one percent. */
    const speed = (step) => step.ms / step.gain;
    const measured = (steps) => steps.length >= 2 && sum(steps.map((s) => s.gain)) >= MEASURED_PERCENT && sum(steps.map((s) => s.ms)) >= MEASURED_MS;

    /**
     * What was measured of one upload ({percent, at, steps}), with one more percent the server has: only steps of about one
     * speed are measured together. Where a sleep, a pause or another network lies between, it is measured anew from there.
     */
    function nextPace(pace, percent, at) {
        const anew = { percent, at, steps: [] };
        if (!pace || percent < pace.percent) return anew;
        if (percent === pace.percent) return pace;
        const step = { gain: percent - pace.percent, ms: at - pace.at };
        if (step.ms <= 0) return anew;
        const usual = pace.steps.length ? median(pace.steps.map(speed)) : speed(step);
        if (speed(step) > usual * APART) return anew;
        let steps = speed(step) * APART < usual ? [step] : [...pace.steps, step];
        while (measured(steps.slice(1)) && sum(steps.slice(1).map((s) => s.gain)) >= NEWEST_PERCENT) steps = steps.slice(1);
        return { percent, at, steps };
    }

    /** Seconds left at the speed of its newest steps, at the time [now]; null while too little is measured, or nothing came for a while. */
    function secondsLeft(pace, now) {
        if (!pace) return null;
        if (pace.percent >= 100) return 0;
        if (!measured(pace.steps)) return null;
        const since = now - pace.at;
        if (since > QUIET_STEPS * median(pace.steps.map((s) => s.ms))) return null;
        return Math.max(0, (100 - pace.percent) * median(pace.steps.map(speed)) - since) / 1000;
    }

    // ---- When it will be ready ------------------------------------------------------------------------------------------

    /** What a recording took says something of one so many times as long, not more. */
    const AS_LONG = 4;
    /** Over its time by more than this, nobody knows when it will be ready. */
    const OVER_S = 60;

    /** Seconds for a minute of sound, as the newest recordings most like it needed; null while none of them is long enough to tell. */
    function perMinute(took, sound) {
        const like = (took || []).filter((t) => t.sound * AS_LONG >= sound);
        if (like.length === 0) return null;
        return { words: median(like.map((t) => t.words / t.sound)), views: median(like.filter((t) => t.views > 0).map((t) => t.views / t.sound)) };
    }

    /** [left] seconds, or none left for a moment; null once it is long over. */
    const overdue = (left) => (left < -OVER_S ? null : Math.max(0, left));

    /**
     * Seconds until it is ready, from what is known of it: its step (upload, words, views), the seconds left of its upload,
     * the minutes of its sound, the server's own seconds left, how much of the step is done and for how long it has been so
     * far. Null while one of the numbers isn't known.
     */
    function secondsToReady(known, took) {
        const each = known.sound ? perMinute(took, known.sound) : null;
        if (!each) return null;
        const views = known.plain ? 0 : each.views * known.sound;
        if (known.step === 'views') return each.views > 0 ? overdue(each.views * known.sound * (1 - known.done) - known.since) : null;
        const eta = known.eta === null || known.eta === undefined ? null : known.eta;
        const words = overdue(known.step === 'words' && eta !== null ? eta : each.words * known.sound * (1 - known.done) - known.since);
        if (words === null || (known.step === 'upload' && known.upload === null)) return null;
        return (known.step === 'upload' ? known.upload : 0) + words + views;
    }

    /** Whether the server takes much longer than usual: half as long again, and a minute. Never where nobody knows what is usual. */
    function isLong(known, took) {
        if (!known.ran) return false;
        const each = known.sound ? perMinute(took, known.sound) : null;
        const usual = known.usual || (each && (known.step === 'views' ? each.views : each.words) * known.sound);
        return !!usual && known.ran > 1.5 * usual + OVER_S;
    }

    /** So long the numbers must say something else before it stands there… */
    const HOLDS_MS = 30000;
    /** …and where it is far off, the longer the more minutes are left: a part that was slow or fast is soon made up for. */
    const FAR_HOLDS_MS = 10000;
    const LONGEST_HOLD_MS = 180000;
    /** Over an hour a minute more or less says nothing. */
    const rounded = (minutes) => (minutes > 60 ? Math.ceil(minutes / 10) * 10 : Math.max(1, minutes));

    /**
     * The minutes that stand there ({minutes, at, lean}) when the numbers say [seconds] at [now]: rounded up. Another number
     * comes a minute after the last one at the earliest, and only once the numbers have said so for a while. A little later
     * than it says it stays, as a slow part makes up for itself.
     */
    function nextSaid(said, seconds, now) {
        const minutes = rounded(Math.ceil(seconds / 60));
        if (!said) return { minutes, at: now, lean: null };
        const up = minutes > said.minutes;
        const far = Math.max(2, said.minutes / 4);
        if (minutes === said.minutes || (up && minutes < said.minutes + far)) return said.lean ? { ...said, lean: null } : said;
        const lean = said.lean && said.lean.up === up ? { ...said.lean, to: up ? Math.min(said.lean.to, minutes) : Math.max(said.lean.to, minutes) } : { up, since: now, to: minutes };
        const holds = Math.abs(lean.to - said.minutes) >= far ? Math.min(LONGEST_HOLD_MS, Math.max(HOLDS_MS, said.minutes * FAR_HOLDS_MS)) : HOLDS_MS;
        return now - lean.since < holds || now - said.at < MINUTE ? { ...said, lean } : { minutes: lean.to, at: now, lean: null };
    }

    /**
     * One step at the server as the page remembers it, with the server's newest word ([fact]: step, done 0 to 1, left: its own
     * seconds left or null, ran: seconds the step has run, sound: minutes, plain) heard at [now]. What stays the same between
     * two words keeps its time, so a page that asks every few seconds counts on.
     */
    function nextStep(before, fact, now) {
        const was = before && before.step === fact.step ? before : null;
        const left = fact.left === undefined ? null : fact.left;
        return {
            step: fact.step, done: fact.done, sound: fact.sound, plain: !!fact.plain,
            since: was && was.done === fact.done ? was.since : now,
            // How long the step had run when it was first seen here (a page opened in the middle of it).
            ran: was ? was.ran : fact.ran || 0,
            began: was ? was.began : now,
            // How long it was to take by the server's first word. With nothing left by then it was over its time already: that
            // says nothing of what is usual.
            usual: was ? was.usual : (left ? (fact.ran || 0) + left : null),
            // Nothing left, said again at each look, is the same old word: its time goes on.
            eta: left === null ? null : (left === 0 && was && was.eta && was.eta.left === 0 ? was.eta : { left, at: now }),
        };
    }

    /** What is known of a step at [now] (secondsToReady, isLong). */
    function knownOf(step, now) {
        const so = (now - step.since) / 1000;
        return {
            step: step.step, upload: 0, sound: step.sound, done: step.done, plain: step.plain, usual: step.usual,
            eta: step.eta && step.eta.left - (now - step.eta.at) / 1000,
            since: step.done === 0 ? step.ran + so : so, ran: step.ran + (now - step.began) / 1000,
        };
    }

    /** What stands at its row's end: 'long', or {minutes, said}; null where nobody knows. [said]: what stood there before. */
    function lineFor(known, took, said, now) {
        if (!known) return { line: null, said };
        if (isLong(known, took)) return { line: 'long', said: null };
        const seconds = secondsToReady(known, took);
        if (seconds === null) return { line: null, said };
        const next = nextSaid(said, seconds, now);
        return { line: next.minutes, said: next };
    }

    // ---- The group --------------------------------------------------------------------------------------------------------

    /** More files than this stand behind one line. */
    const FEW = 3;
    /**
     * The rows left in sight of many ([rows]: {key, at}): the one that goes up now, else the first on its way, and the first
     * that need the person; before anything is sent the first few, as the person looks at what was chosen.
     */
    function folded(rows) {
        if (rows.length > 0 && rows.every((r) => r.at === 'chosen' || r.at === 'stopped')) return rows.slice(0, FEW);
        const now = rows.find((r) => r.at === 'up') || rows.find((r) => r.at !== 'stopped');
        const stopped = rows.filter((r) => r.at === 'stopped').slice(0, FEW);
        return rows.filter((r) => r === now || stopped.includes(r));
    }

    /** A film or a sound: by what the browser says of the file, else by its name (the server knows only the name). */
    function isFilm(name, type) {
        if (/^video\//.test(type || '')) return true;
        if (/^audio\//.test(type || '')) return false;
        return /\.(mp4|m4v|mov)$/i.test(name || '') || /^(whatsapp video|vid[-_])/i.test(name || '');
    }

    /** After this long without a new part, an upload that another browser began is taken as stopped. */
    const QUIET_S = 600;
    /**
     * How an unfinished upload of which this page has no file stands: 'up' while a page of this browser sends it ([held]),
     * 'stopped' when this browser began it ([mine]) and no page of it sends it any more, or when nothing new came for ten
     * minutes, or the server was told so ([said]); else 'quiet': it may go on in another browser, and nobody here can know.
     */
    function unfinished({ held, mine, quiet, said }) {
        if (held) return 'up';
        return mine || said || quiet >= QUIET_S ? 'stopped' : 'quiet';
    }

    /** A choice of language as the server keeps it: none is Automatic (LanguageChoice::normalize). */
    const spoken = (code) => (code && code !== 'auto' ? String(code).toLowerCase() : '');
    /**
     * What a chosen file is to an upload that stopped: 'goes', its rest, which goes on by itself, as its sound is the same
     * (each hash is of the whole file, the server's was said when the upload began) and it is meant for the same project and
     * language; 'same', the same sound but meant for somewhere else now, which waits for Upload; else 'other'. A name and a
     * size prove nothing: recorders give every file the same name.
     */
    function restOf(upload, file) {
        if (! upload.sha || ! file.sha || String(upload.sha).toLowerCase() !== String(file.sha).toLowerCase()) return 'other';
        return (upload.project || '') === (file.project || '') && spoken(upload.language) === spoken(file.language) ? 'goes' : 'same';
    }

    /**
     * A file's name in two parts, of which only the first gets shorter: its end tells it from the next one ("09.14.22 (1)").
     * Cut at the last space that leaves 5 to 12 letters; without one only between plain letters and digits, as Urdu letters
     * are joined. A short name stays one (the server's rows: OnTheWay::halves).
     */
    function halves(name) {
        const all = Array.from(name || '');
        if (all.length <= 24) return [name || '', ''];
        let cut = 0;
        for (let i = all.length - 13; i <= all.length - 6; i++) if (all[i] === ' ') cut = i + 1;
        if (! cut && /^[\w.()-]{2}$/.test(all[all.length - 11] + all[all.length - 10])) cut = all.length - 10;
        return cut ? [all.slice(0, cut).join(''), all.slice(cut).join('')] : [name, ''];
    }

    /**
     * The files of a page in the order they stand: those chosen while an upload that stopped stood here ([front]: in which
     * turn) directly under the bar that uploads them, the newest turn first and each turn in its own order; then, after the
     * person's others, the rest as they were chosen.
     */
    function inOrder(files) {
        return { first: files.filter((f) => f.front).sort((a, b) => b.front - a.front), rest: files.filter((f) => ! f.front) };
    }

    /**
     * Whether the server threw a file away that this page had sent in full ([sentAt] 0: not yet): over 20 MB it answers at
     * once and puts the file together later, and what is damaged or no sound goes then. [sentAt] is when the page asked it to,
     * not when it heard the answer. [item] is the server's newest word of the upload. One from before the file was sent (an earlier try had failed) counts for nothing; it writes whole seconds.
     */
    function thrownAway(item, sentAt) {
        return !! item && item.step === 'upload' && !! item.stopped && sentAt > 0 && item.at - item.quiet * 1000 >= sentAt - 1000;
    }

    /**
     * Looks again every [ms] with [ask], as long as something [waits]: start() after each answer, and by itself when one is
     * missed, so a server that was silent for a while does not end it. stop() when nothing waits or the page is left.
     */
    function lookAgain(ask, waits, ms, set = (run, after) => setTimeout(run, after), clear = (timer) => clearTimeout(timer)) {
        let timer = null;
        const stop = () => { if (timer !== null) clear(timer); timer = null; };
        const start = () => {
            stop();
            timer = set(() => { timer = null; if (waits()) { start(); ask(); } }, ms);
        };
        return { start, stop };
    }

    return { lookAgain, thrownAway, inOrder, halves, restOf, median, nextPace, secondsLeft, perMinute, secondsToReady, isLong, nextSaid, nextStep, knownOf, lineFor, FEW, folded, isFilm, QUIET_S, unfinished };
});
