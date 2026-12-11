// The frame's script itself (resources/views/filament/v2/frame-script.blade.php, elV2Frame) run in Node on a small page
// that keeps count of its listeners, with Filament's sidebar store as it behaves (stores/sidebar.js: the phone's drawer
// under 1024 px, closed, on each livewire:navigated and as the window crosses 1024 px). node --test
// tests/js/frame-script.test.mjs (Pest runs it: PanelFlyoutTest).
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';

const require = createRequire(import.meta.url);
const coreSource = readFileSync(require.resolve('../../resources/js/frame-core.cjs'), 'utf8');
const blade = readFileSync(new URL('../../resources/views/filament/v2/frame-script.blade.php', import.meta.url), 'utf8');
// The frame's own script: the one that registers elV2Frame (no Blade in it, so it runs as it is).
const frameSource = blade.split('<script>').map((part) => part.split('</script>')[0]).find((part) => part.includes("Alpine.data('elV2Frame'"));
assert.ok(frameSource, 'the frame script registers elV2Frame');
assert.ok(! /\{\{|\{!!|@js\(/.test(frameSource), 'the frame script has no Blade in it');

class FakeElement {
    constructor(page, name) { this.page = page; this.name = name; this.connected = true; this.inert = false; }
    get isConnected() { return this.connected; }
    closest(selector) { return selector === '[inert]' && this.inert ? this : null; }
    getClientRects() { return this.connected ? [{}] : []; }
    focus() { this.page.document.activeElement = this; }
    querySelector() { return null; }
    toggleAttribute() {}
}

// A listener list as the DOM keeps one (each listener once, in the order added).
class Target {
    constructor() { this.listeners = new Map(); }
    addEventListener(type, fn) {
        const list = this.listeners.get(type) ?? [];
        if (! list.includes(fn)) list.push(fn);
        this.listeners.set(type, list);
    }
    removeEventListener(type, fn) {
        this.listeners.set(type, (this.listeners.get(type) ?? []).filter((f) => f !== fn));
    }
    dispatch(type, event = {}) { [...(this.listeners.get(type) ?? [])].forEach((fn) => fn(event)); }
    count(type) { return (this.listeners.get(type) ?? []).length; }
}

function storage() {
    const s = {};
    Object.defineProperties(s, {
        getItem: { value: (k) => (Object.prototype.hasOwnProperty.call(s, k) ? s[k] : null) },
        setItem: { value: (k, v) => { s[k] = String(v); } },
        removeItem: { value: (k) => { delete s[k]; } },
    });
    return s;
}

/** A page at a window width, with the frame's script loaded once and Filament's sidebar store started. */
function page(width) {
    const timers = [];
    const ticks = [];
    const queries = [];
    const hooks = [];
    const document = new Target();
    const win = new Target();
    const p = { timers, ticks, queries, hooks, document, window: win };
    document.body = new FakeElement(p, 'body');
    document.activeElement = document.body;
    document.documentElement = { dataset: {}, style: { setProperty() {}, removeProperty() {} } };
    document.querySelector = () => null;
    document.querySelectorAll = () => [];
    const tokens = { '--el-breakpoint-medium': '1024px', '--el-breakpoint-flyout': '1100px' };
    const px = (query) => Number(/min-width: (\d+)px/.exec(query)[1]);
    const stores = {};
    const data = {};
    // Filament's sidebar store (vendor/filament/filament/resources/js/stores/sidebar.js), its persisting left out.
    const sidebar = {
        isMobile: false, isOpen: true, isOpenDesktop: true, query: null, onQuery: null,
        init() {
            this.setUp();
            document.addEventListener('livewire:navigated', () => this.setUp());
        },
        setUp() {
            this.query?.removeEventListener('change', this.onQuery);
            this.query = win.matchMedia('(min-width: 1024px)');
            this.isMobile = ! this.query.matches;
            this.onQuery = ({ matches }) => {
                this.isMobile = ! matches;
                if (this.isMobile) {
                    this.isOpenDesktop = this.isOpen;
                    if (this.isOpen) this.close();
                } else {
                    this.isOpen = this.isOpenDesktop;
                }
            };
            this.query.addEventListener('change', this.onQuery);
            if (this.isMobile) {
                if (this.isOpen) { this.isOpenDesktop = true; this.close(); }
            } else {
                this.isOpen = this.isOpenDesktop;
            }
        },
        close() { this.isOpen = false; if (! this.isMobile) this.isOpenDesktop = false; },
        open() { this.isOpen = true; if (! this.isMobile) this.isOpenDesktop = true; },
    };
    Object.assign(win, {
        innerWidth: width,
        matchMedia(query) {
            const q = new Target();
            q.media = query;
            q.matches = win.innerWidth >= px(query);
            queries.push(q);
            return q;
        },
        Alpine: {
            data(name, factory) { data[name] = factory; },
            store(name, value) { if (value === undefined) return stores[name]; stores[name] = value; return value; },
            $data() { return null; },
        },
        Livewire: { hook(name, fn) { hooks.push(fn); return () => { const at = hooks.indexOf(fn); if (at >= 0) hooks.splice(at, 1); }; } },
        document,
        localStorage: storage(),
        sessionStorage: storage(),
        location: { pathname: '/app/sessions', search: '', hash: '', origin: 'https://echoledger.test', href: '' },
        navigator: { platform: 'MacIntel' },
        HTMLElement: FakeElement,
        Element: FakeElement,
        getComputedStyle: () => ({ getPropertyValue: (name) => tokens[name] ?? '', direction: 'ltr' }),
        setTimeout: (fn) => { timers.push(fn); },
    });
    win.window = win;
    win.Alpine.store('sidebar', sidebar);
    sidebar.init();
    const context = vm.createContext(win);
    vm.runInContext(coreSource, context);
    vm.runInContext(frameSource, context);
    // Loaded twice (a page reached by wire:navigate runs the page's scripts again): once only.
    vm.runInContext(frameSource, context);
    Object.assign(p, { sidebar, data, win });
    // What a frame drawn with this config does: Alpine's $root, $watch and $nextTick, then init().
    p.frame = (config) => {
        const f = data.elV2Frame(config);
        f.$root = new FakeElement(p, 'frame');
        f.$watch = () => {};
        f.$nextTick = (fn) => ticks.push(fn);
        f.init();
        return f;
    };
    // Alpine updates the page and the browser draws it: the frame inert while Filament's sidebar is the phone's drawer,
    // closed (filamentSidebar's isHidden), and focus in it falls to the body.
    p.draw = () => {
        const inert = sidebar.isMobile && ! sidebar.isOpen;
        p.inside?.forEach((el) => { el.inert = inert; });
        if (inert && p.inside?.includes(document.activeElement)) document.activeElement = document.body;
    };
    // What waited for the next tick (after Alpine's update), then the timers, until nothing waits.
    p.settle = () => {
        for (let round = 0; round < 10 && (timers.length || ticks.length); round++) {
            p.draw();
            ticks.splice(0).forEach((fn) => fn());
            timers.splice(0).forEach((fn) => fn());
        }
        p.draw();
    };
    // The window made this wide: each query that changes says so, oldest first (as browsers do).
    p.resize = (to) => {
        win.innerWidth = to;
        [...queries].forEach((q) => {
            const matches = to >= px(q.media);
            if (matches !== q.matches) { q.matches = matches; q.dispatch('change', { matches }); }
        });
        p.draw();
    };
    // Livewire's navigated event, on each page (the first one too): its listeners, then the browser draws.
    p.navigated = () => { document.dispatch('livewire:navigated'); p.draw(); };
    p.counts = () => ({
        queries: queries.reduce((n, q) => n + q.count('change'), 0),
        navigated: document.count('livewire:navigated'),
        pagehide: win.count('pagehide'),
        popstate: win.count('popstate'),
        commit: hooks.length,
    });
    return p;
}

const scope = 'aaaaaaaaaaaa.11111111';
const config = (more = {}) => ({ place: 'library', panels: ['library', 'projects', 'settings'], scope, flyouts: true, show: 'Show the Library panel', ...more });

test('a page reached by wire:navigate starts a new frame without adding to what the last one listened to', () => {
    for (const flyouts of [true, false]) {
        const p = page(900);
        let frame = p.frame(config({ flyouts }));
        p.navigated();
        p.settle();
        const first = p.counts();
        // Each width the frame decides at, the pages, the address and the Library's requests.
        assert.ok(first.pagehide === 1 && first.popstate === 1 && first.commit === 1, JSON.stringify(first));
        assert.ok(first.queries >= (flyouts ? 4 : 2), JSON.stringify(first));
        for (let n = 0; n < 5; n++) {
            // Livewire swaps the page: Alpine destroys the old frame, starts the new one, then says navigated.
            frame.destroy();
            frame = p.frame(config({ flyouts }));
            p.navigated();
            p.settle();
            assert.deepEqual(p.counts(), first, `flyouts ${flyouts}, page ${n + 2}`);
        }
        // The last frame gone: only Filament's own listeners stay (its query at 1024 px and its navigated).
        frame.destroy();
        assert.deepEqual(p.counts(), { queries: 1, navigated: 1, pagehide: 0, popstate: 0, commit: 0 }, `flyouts ${flyouts}`);
    }
});

test('a panel pinned in a small window stays open beside the page on each page under 1024 px, focus where it was', () => {
    for (const width of [760, 900, 1023, 1100]) {
        const p = page(width);
        p.win.localStorage.setItem('el-nav:' + scope + ':pinned:small', '1');
        const frame = p.frame(config());
        const link = new FakeElement(p, 'panel link');
        p.inside = [link, frame.$root];
        link.focus();
        p.navigated();
        assert.equal(frame.mode, 'dock', String(width));
        assert.equal(p.sidebar.isOpen, true, `${width}: the pinned panel closed on the page's first navigated`);
        assert.equal(p.sidebar.isMobile, false, `${width}: the rail is the phone's drawer (inert)`);
        p.settle();
        assert.equal(p.sidebar.isOpen, true, String(width));
        assert.equal(p.document.activeElement, link, `${width}: focus left the panel`);
        // A place whose panel was hidden stays hidden (⊟ in the top bar shows it).
        p.win.localStorage.setItem('el-nav:' + scope + ':panel:library', 'closed');
        p.navigated();
        p.settle();
        assert.equal(p.sidebar.isOpen, false, `${width}: a hidden panel opened`);
    }
});

test('an open flyout stays open on livewire:navigated and across 1024 px, and closes when the way changes', () => {
    const p = page(1100);
    const frame = p.frame(config());
    assert.equal(frame.mode, 'flyout');
    const link = new FakeElement(p, 'flyout link');
    p.inside = [link, frame.$root];
    frame.openFlyout('projects', null);
    link.focus();
    p.navigated();
    p.settle();
    assert.equal(frame.flyout, 'projects', 'navigated closed the flyout');
    assert.equal(p.sidebar.isMobile, false);
    // Narrower than 1024 px: Filament's sidebar is the phone's drawer for a moment (the frame inert, focus on the body).
    p.resize(1000);
    assert.equal(p.document.activeElement, p.document.body, 'the page did not lose focus for a moment');
    p.settle();
    assert.equal(frame.mode, 'flyout');
    assert.equal(frame.flyout, 'projects', 'crossing 1024 px closed the flyout');
    assert.equal(p.sidebar.isMobile, false);
    assert.equal(p.document.activeElement, link, 'focus did not come back to the flyout');
    // Docked from 1200 px: a new way, the flyout closes; the drawer under 760 px.
    p.resize(1250);
    p.settle();
    assert.equal(frame.mode, 'dock');
    assert.equal(frame.flyout, null);
    assert.equal(p.sidebar.isOpen, true);
    frame.openFlyout('projects', null);
    p.resize(700);
    p.settle();
    assert.equal(frame.mode, 'drawer');
    assert.equal(frame.flyout, null);
    assert.equal(p.sidebar.isMobile, true);
    assert.equal(p.sidebar.isOpen, false);
});
