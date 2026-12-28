// What the app and WebKit's programs need on a Mac, for soak-mac.mjs: the physical footprint, the number of the Activity Monitor.
// The resident memory is another number: it also counts what a program gave back and nobody else has wanted yet. In an hour of a
// call it grew by 205 MB while the footprint grew by 6 (the call window's page on macOS 27.2). So one never stands for the other.

/**
 * One look at every program. `vmmap` says the same number, but holds the program still for half a second and longer, and a recording
 * has a hole then; `top` only asks the system. Without -F and -R it would go through the memory of every program.
 */
export const LOOK = ["top", ["-l", "1", "-F", "-R", "-stats", "pid,mem"]];

const BYTES = { B: 1, K: 1024, M: 1_048_576, G: 1_073_741_824 };
const mb = (bytes) => Math.round((bytes / BYTES.M) * 10) / 10;

/** Bytes by pid, from what LOOK printed. */
export function footprints(text) {
  return new Map([...text.matchAll(/^(\d+)\s+(\d+)([BKMG])[+-]?\s*$/gm)].map(([, pid, size, unit]) => [Number(pid), Number(size) * BYTES[unit]]));
}

const KINDS = [["WebContent", "page"], ["GPU", "drawing"], ["Networking", "network"]];

/** All of WebKit's programs in MB, and each of them by its kind. `footprint` is null when one of them was not measured. */
export function ofWebKit(processes, measured) {
  const all = processes.filter(({ comm }) => comm.includes("com.apple.WebKit"));
  const rank = ({ comm }) => { const at = KINDS.findIndex(([name]) => comm.endsWith(name)); return at < 0 ? KINDS.length : at; };
  const sorted = all.map((one) => ({ ...one, rank: rank(one), needs: measured.get(one.pid) })).sort((a, b) => a.rank - b.rank);
  return {
    footprint: sorted.some(({ needs }) => needs === undefined) ? null : mb(sorted.reduce((sum, { needs }) => sum + needs, 0)),
    resident: mb(sorted.reduce((sum, { rss }) => sum + rss, 0)),
    each: sorted.map(({ pid, rank: at, needs }) => `${KINDS[at]?.[1] ?? "other"} ${pid}: ${needs === undefined ? "not measured" : mb(needs)}`).join("; "),
  };
}

/**
 * The list of all programs and their footprints, which belong together. They come from two looks: a WebKit program that ends in
 * between has no footprint any more, and then both are taken again, three times at most.
 */
export function together(list, measure) {
  for (let left = 2; ; left--) {
    const seen = { all: list(), measured: measure() };
    if (!left || ofWebKit([...seen.all.values()], seen.measured).footprint !== null) return seen;
  }
}

/** How a column changed from the first row to the last one. `wrong`: "grew" by the bound or more, "not measured" at one of the two ends. */
export function grown(rows, column, bound) {
  const [from, to] = [rows[0][column], rows.at(-1)[column]].map((value) => (value === "" || value === null || value === undefined ? NaN : Number(value)));
  const change = Math.round((to - from) * 10) / 10;
  return { from, to, change, wrong: bound === null ? null : Number.isNaN(change) ? "not measured" : change >= bound ? "grew" : null };
}
