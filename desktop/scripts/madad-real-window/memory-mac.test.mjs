// node --test desktop/scripts/madad-real-window/memory-mac.test.mjs
import assert from "node:assert/strict";
import { test } from "node:test";
import { footprints, grown, ofWebKit, together } from "./memory-mac.mjs";

const MB = 1_048_576;
/** What `top -l 1 -F -R -stats pid,mem` prints. */
const TOP = `Processes: 498 total, 3 running
2026/12/28 00:20:11
Load Avg: 6.09, 5.62, 7.63
PhysMem: 15G used (2101M wired), 1034M unused.

PID    MEM
4711   185M
4712   96M+
4713   7424K-
4714   2G
99     0B
`;
const page = (pid, rss) => ({ pid, rss: rss * MB, comm: "/System/Library/Frameworks/WebKit.framework/XPCServices/com.apple.WebKit.WebContent.xpc/Contents/MacOS/com.apple.WebKit.WebContent" });
const draws = (pid, rss) => ({ pid, rss: rss * MB, comm: "/System/…/com.apple.WebKit.GPU" });
const network = (pid, rss) => ({ pid, rss: rss * MB, comm: "/System/…/com.apple.WebKit.Networking" });

test("the footprint of every program is read from one look", () => {
  const all = footprints(TOP);
  assert.equal(all.size, 5);
  assert.equal(all.get(4711), 185 * MB);
  assert.equal(all.get(4712), 96 * MB, "a sign behind it says that it changed");
  assert.equal(all.get(4713), 7424 * 1024);
  assert.equal(all.get(4714), 2048 * MB);
  assert.equal(all.get(99), 0);
  assert.equal(footprints("").size, 0);
});

test("WebKit's programs are added up, and each kind is named", () => {
  assert.deepEqual(ofWebKit([page(4711, 300), page(4713, 90), draws(4712, 250), network(99, 20), { pid: 4714, rss: MB, comm: "/Applications/Other.app/Other" }], footprints(TOP)), {
    footprint: 288.3, resident: 660, each: "page 4711: 185; page 4713: 7.3; drawing 4712: 96; network 99: 0",
  });
});

test("a footprint that nobody measured is never the resident memory: that also counts what was given back", () => {
  const all = ofWebKit([page(4711, 300), draws(5000, 250)], footprints(TOP));
  assert.equal(all.footprint, null);
  assert.equal(all.resident, 550);
  assert.equal(all.each, "page 4711: 185; drawing 5000: not measured");
  assert.equal(ofWebKit([page(4711, 300)], new Map()).footprint, null);
});

const minutes = (...values) => values.map((mb, i) => ({ minute: i + 10, mb }));

test("what grew over the bound is wrong, and what was not measured is no pass", () => {
  assert.deepEqual(grown(minutes(532.1, 600, 810.9), "mb", 96), { from: 532.1, to: 810.9, change: 278.8, wrong: "grew" });
  assert.equal(grown(minutes(500, 700, 595.9), "mb", 96).wrong, null);
  assert.equal(grown(minutes(500, 596), "mb", 96).wrong, "grew", "the bound itself is too much");
  assert.equal(grown(minutes(500, 900), "mb", null).wrong, null, "without a bound it is only said");
  assert.equal(grown(minutes("", 600, 610), "mb", 96).wrong, "not measured");
  assert.equal(grown(minutes(500, 600, ""), "mb", 96).wrong, "not measured");
});

/** Programs and their footprints as they are at each look, one after the other; the last ones stay. */
const looks = (...all) => { let at = 0; return () => all[Math.min(at++, all.length - 1)]; };
const listed = (...programs) => new Map(programs.map((one) => [one.pid, one]));

test("a program that ends between the two looks does not empty the minute: both are taken once more", () => {
  const [stays, ends] = [page(4711, 300), page(5000, 40)];
  const seen = together(looks(listed(stays, ends), listed(stays)), looks(footprints(TOP)));
  assert.deepEqual([...seen.all.keys()], [4711]);
  assert.equal(ofWebKit([...seen.all.values()], seen.measured).footprint, 185);
});

test("what cannot be measured stays not measured, after three looks at most", () => {
  let asked = 0;
  const seen = together(() => { asked++; return listed(page(5000, 40)); }, () => new Map());
  assert.equal(asked, 3);
  assert.equal(ofWebKit([...seen.all.values()], seen.measured).footprint, null);
});
