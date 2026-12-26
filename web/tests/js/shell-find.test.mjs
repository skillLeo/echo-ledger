// Find a page in the sidebar (resources/views/filament/shell/head.blade.php, elShellSidebar) run in Node:
// node --test tests/js/shell-find.test.mjs (Pest runs it: tests/Feature/Admin/AppShellTest.php).
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import assert from 'node:assert/strict';

const blade = readFileSync(new URL('../../resources/views/filament/shell/head.blade.php', import.meta.url), 'utf8');
const source = blade.match(/window\.elShellSidebar = window\.elShellSidebar \|\| (\(\(config\) => \(\{[\s\S]*?\n {4}\}\)\));/)?.[1];
assert.ok(source, 'the page\'s head has the sidebar\'s behaviour');
assert.ok(! /\{\{|\{!!|@js\(/.test(source), 'it has no Blade in it, so it runs as it is');
const sidebar = new Function(`return ${source}`)();

const page = (id, label) => ({ id, label, group: '', words: '', url: `/${id}` });
const found = (pages, query) => Object.assign(sidebar({ pages, open: [] }), { query }).found().map((p) => p.id);

test('a page whose name begins with the typed letters comes first', () => {
    assert.deepEqual(found([page('b', 'Your Google account'), page('a', 'Google sign-in')], 'goo'), ['a', 'b']);
});

test('so does an Urdu name that begins with a Latin word, whose right-to-left mark is not seen', () => {
    assert.deepEqual(found([page('b', 'آپ کا Google اکاؤنٹ'), page('a', '\u200FGoogle سے سائن اِن')], 'goo'), ['a', 'b']);
});
