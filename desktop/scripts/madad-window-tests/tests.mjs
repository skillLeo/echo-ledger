// The window tests a browser can do. Each one plays a pretend call through the test page (page.tsx) and gives back what it found:
//   { problems: [], number: "what was measured", pictures: [] }: it is passed only without a problem.
// `not`: why it says nothing in this browser. What is missing in the call it needs stops it with an error, so a test can never
// pass because nothing happened.
import { plain } from "./plain.mjs";

const wait = (ms) => new Promise((done) => setTimeout(done, ms));
const share = (list, part) => [...list].sort((a, b) => a - b)[Math.min(list.length - 1, Math.floor(list.length * part))] ?? 0;
const seconds = (ms) => `${(ms / 1000).toFixed(1)} s`;
const need = (there, what) => {
  if (!there) throw new Error(`the call does not have what this test needs: ${what}`);
  return there;
};

/** Something the page did wrong that leaves nothing more to test. Any other error is one of the test itself. */
export class Finding extends Error {}

/** The page has everything the call has sent, and has drawn it. Gives how long that took. */
async function caughtUp(page, call, within = 15_000) {
  const start = performance.now();
  await page.waitForFunction((last) => window.madad.last() >= last, call.last(), { timeout: within, polling: 20 }).catch(async () => {
    throw new Finding(`${seconds(within)} later the page still stands at message ${await page.evaluate(() => window.madad.last())}, the call at ${call.last()}`);
  });
  // Six paints go at once, and what is left of the second is shared out (lineStore.ts): the next one can be 143 ms away, and two
  // frames later it stands on the screen. A busy machine draws later still. What is not there after a second is a fault.
  await page.evaluate(() => new Promise((done) => setTimeout(() => requestAnimationFrame(() => requestAnimationFrame(done)), 100)));
  for (const until = performance.now() + 1000; performance.now() < until && (await compare(page, call)).problems.length; ) await wait(20);
  return performance.now() - start;
}

/** The connection is back: waits until the page has asked for what it missed, and says what it got. */
async function answered(call, asked) {
  for (let i = 0; call.asked.length === asked; i++) {
    if (i > 300) throw new Finding("15 s after the connection is back the page has not asked for what it missed");
    await wait(50);
  }
  return call.asked[asked].gave;
}

/** So many of the newest lines of a side stand in the page for sure (it holds 60). */
const DRAWN = 50;

/** What the page knows and draws, against a reader who was there all the time. */
async function compare(page, call) {
  const { knows, drawn } = await page.evaluate(() => ({ knows: window.madad.knows(), drawn: window.madad.drawn() }));
  const problems = [];
  const lines = call.reader.inOrder();
  if (knows.skipped) problems.push(`${knows.skipped} messages could not be read`);
  if (knows.last !== call.last()) problems.push(`it stands at message ${knows.last}, the call at ${call.last()}`);
  const known = new Map(knows.lines.map((line) => [line.id, line]));
  for (const { id, rev, shown } of lines) {
    const mine = known.get(id);
    if (!mine) problems.push(`${id} is missing`);
    else if (mine.rev !== rev || mine.text !== shown.text) problems.push(`${id} is an older one: ${mine.rev}, not ${rev}`);
  }
  for (const { id } of knows.lines) if (!call.reader.lines.has(id)) problems.push(`${id} is not in the call any more`);
  let count = 0;
  // In a narrow window, or when the person wants it so, both sides stand in one column.
  const columns = drawn.all ? [["all", drawn.all]] : [["me", drawn.me], ["them", drawn.them]];
  for (const [name, list] of columns) {
    const wanted = lines.filter(({ side }) => name === "all" || (side === "me" ? "me" : "them") === name).slice(-DRAWN);
    const ids = list.map(({ id }) => id);
    count += ids.length;
    for (const { id, shown } of wanted) {
      const times = ids.filter((other) => other === id).length;
      if (times !== 1) problems.push(`${id} stands on the screen ${times} times`);
      else if (!list.find((line) => line.id === id).words.includes(plain(shown.text))) problems.push(`${id} shows other words`);
    }
    const order = wanted.map(({ id }) => id).filter((id) => ids.includes(id));
    if (ids.filter((id, i) => ids.indexOf(id) === i && order.includes(id)).join() !== order.join()) problems.push(`the lines of ${name} stand in another order`);
  }
  return { problems, count };
}

/** The first message in which the call reads the file of another person, and the last one before the old one's things go. */
function changeOfFile({ messages }) {
  let file;
  for (const [i, { type, text }] of messages.entries()) {
    if (type !== "call.state") continue;
    const { file_id } = JSON.parse(text).data;
    if (file && file_id !== file) return { at: messages[i].at, before: messages[i].at - 1, old: file, now: file_id };
    file = file_id;
  }
  return need(null, "another file in the middle");
}

/** Moments at which a card and a sentence are open, up to `until`. */
function openMoments({ messages }, until) {
  const out = [];
  let [card, say] = [false, false];
  for (const [i, { at, type }] of messages.entries()) {
    if (at > until) break;
    if (type === "check.card") card = true;
    if (type === "check.gone") card = false;
    if (type === "say.text") say = true;
    if (type === "say.gone") say = false;
    if (card && say && messages[i + 1]?.at > at) out.push(at);
  }
  return out;
}

/** What stands around the lines: the strip, the name at the top, the colours on the lines. */
const around = (page) => page.evaluate(() => {
  const { card, say, agreed } = window.madad.knows();
  const marks = Object.values(window.madad.drawn()).flat().flatMap(({ id, marks }) => marks.map((mark) => `${mark} on ${id}`));
  return { strip: window.madad.strip(), top: document.querySelector(".mdf-top .mdf-file")?.textContent ?? "", marks, card: card?.id ?? null, say: say?.id ?? null, items: agreed?.items.length ?? 0, cards: document.querySelectorAll(".mdf-strip .mdc").length };
});

export const TESTS = [
  {
    number: 8,
    name: "Another person in the middle of the call: nothing of the old one stays",
    async run({ open, picture, make }) {
      const problems = [];
      const pictures = [];
      let compared = 0;
      const ways = [
        ["watched", (change) => ({ cutAt: null, start: change.before })],
        // Away for a moment around the change: the messages come later.
        ["away for a moment", (change) => ({ cutAt: change.before, back: change.at + 20_000 })],
        // Away for more than two minutes, from a moment with a card and a sentence: a snapshot, in which neither is named.
        ["away for two minutes", (change, call) => {
          const cutAt = need(openMoments(call, change.at - 121_000).at(-1), "a card and a sentence, two minutes before the change");
          return { cutAt, back: change.at + 500 };
        }],
      ];
      for (const [way, plan] of ways) {
        const { page, call } = await open({ call: make("all-wrong") });
        const change = changeOfFile(call);
        const { cutAt, back } = plan(change, call);
        await call.play(cutAt ?? change.before, 40);
        await caughtUp(page, call);
        const old = await around(page);
        need(old.card && old.say && old.cards >= 2, `an open card and a sentence before the change (${way})`);
        if (way === "watched") pictures.push(await picture(page, "before"));
        if (cutAt === null) await call.play(change.at + 500, 5);
        else {
          const asked = call.asked.length;
          call.cut();
          await call.play(back, 60);
          call.back();
          const gave = await answered(call, asked);
          if (gave !== (way === "away for a moment" ? "messages" : "snapshot")) throw new Error(`the late reader got ${gave}: this is not the case it should be`);
        }
        await caughtUp(page, call);
        if (way === "watched") pictures.push(await picture(page, "after"));
        // A second page that never saw the old person says what may stand there, now and at the end of the call.
        const { page: fresh } = await open({ on: call });
        for (const until of [call.position(), change.at + 8_000, change.at + 30_000, call.end - 5_000]) {
          await call.play(until, 40);
          await Promise.all([caughtUp(page, call), caughtUp(fresh, call)]);
          // What was only just taken away fades for a moment.
          await wait(600);
          const [mine, theirs] = [await around(page), await around(fresh)];
          compared++;
          for (const part of Object.keys(mine)) {
            const [a, b] = [JSON.stringify(mine[part]), JSON.stringify(theirs[part])];
            if (a !== b) problems.push(`${way}, ${seconds(until - change.at)} after: ${part} is ${a.slice(0, 160)}, and ${b.slice(0, 160)} on a page that never saw ${change.old}`);
          }
          problems.push(...(await compare(page, call)).problems.map((problem) => `${way}: ${problem}`));
        }
        await Promise.all([page.close(), fresh.close()]);
        await call.close();
      }
      return { problems, pictures, number: `${ways.length} ways, ${compared} moments compared with a page that never saw the old one` };
    },
  },
  {
    number: 6,
    name: "The connection is away for two minutes: every line is there once",
    async run({ open, picture, make }) {
      const problems = [];
      const pictures = [];
      const took = [];
      const missed = [];
      let lines = 0;
      for (const [name, bytes, from, until] of [["all-wrong", make("all-wrong"), 60_000, Infinity], ["three-hours", make("three-hours", { minutes: 25 }), 90_000, 590_000]]) {
        const { page, call } = await open({ call: bytes });
        const goesOn = (to, speed) => call.play(to, speed).then(() => caughtUp(page, call));
        await goesOn(from, 40);
        const before = (await page.evaluate(() => window.madad.knows())).lines.length;
        // Two minutes and a bit, then half a minute: a snapshot, then the messages again.
        for (const [away, gives] of [[125_000, "snapshot"], [30_000, "messages"]]) {
          const [start, had, asked] = [call.position(), call.last(), call.asked.length];
          call.cut();
          await call.play(start + away, 40);
          await page.waitForFunction(() => window.madad.status() === "lost", undefined, { timeout: 5_000 }).catch(() => problems.push(`${name}: the page does not know that the connection is gone`));
          const while_ = await page.evaluate(() => window.madad.knows());
          if (while_.last > had) throw new Error("the page still got messages: the connection was not gone");
          if (while_.lines.length < before) problems.push(`${name}: lines went away with the connection`);
          if (gives === "snapshot" && name === "all-wrong") pictures.push(await picture(page, "away"));
          missed.push(need(call.last() - had, "something that is said while the connection is gone"));
          const start_ = performance.now();
          call.back();
          const gave = await answered(call, asked);
          if (gave !== gives) throw new Error(`the late reader got ${gave}, not ${gives}`);
          await caughtUp(page, call);
          took.push(performance.now() - start_);
          problems.push(...(await compare(page, call)).problems.map((problem) => `${name}, back after ${seconds(away)}: ${problem}`));
          if (gives === "snapshot" && name === "all-wrong") pictures.push(await picture(page, "back"));
          await goesOn(call.position() + 15_000, 40);
          problems.push(...(await compare(page, call)).problems.map((problem) => `${name}, 15 s later: ${problem}`));
        }
        await goesOn(Math.min(call.end, until), 60);
        const { problems: last, count } = await compare(page, call);
        problems.push(...last.map((problem) => `${name}, at the end: ${problem}`));
        lines += count;
        await page.close();
        await call.close();
      }
      return { problems, pictures, number: `${missed.join(", ")} messages missed, whole again after ${took.map(seconds).join(", ")}; ${lines} lines, each once` };
    },
  },
  {
    number: 2,
    name: "The page starts again in the middle of a call: every line is back in 2 seconds",
    async run({ open, picture, make }) {
      // Long enough that a snapshot of it comes in more than one part.
      const { page, call } = await open({ call: make("three-hours", { minutes: 40 }) });
      await call.play(2_300_000, 200);
      await caughtUp(page, call);
      const asked = call.asked.length;
      const start = performance.now();
      await page.reload();
      await page.waitForFunction(({ last, lines }) => window.madad?.last() >= last && window.madad.knows().lines.length >= lines && document.querySelector(".mdw-line"), { last: call.last(), lines: call.reader.lines.size }, { timeout: 15_000, polling: 20 })
        .catch(async () => { throw new Finding(`15 s later the page has ${await page.evaluate(() => window.madad?.knows().lines.length)} lines of ${call.reader.lines.size}`); });
      const took = performance.now() - start;
      const { parts } = call.asked[asked];
      need(parts > 1, "a snapshot in more than one part");
      const { problems } = await compare(page, call);
      if (took > 2_000) problems.push(`it took ${seconds(took)}`);
      const pictures = [await picture(page, "back")];
      await call.close();
      return { problems, pictures, number: `${call.reader.lines.size} lines in ${parts} parts, all there after ${seconds(took)}` };
    },
  },
  {
    number: 14,
    name: "The computer's clock jumps by an hour: times and lines stay right",
    async run({ open, picture, make }) {
      const { page, call } = await open({ call: make("all-wrong"), layout: "column", clock: true });
      const problems = [];
      const toMs = (text) => text.split(":").reduce((sum, part) => sum * 60 + Number(part), 0) * 1000;
      const times = async () => Object.fromEntries((await page.evaluate(() => window.madad.drawn())).all.map(({ id, time }) => [id, time]));
      await call.play(60_000, 40);
      await caughtUp(page, call);
      let furthest = 0;
      for (const [hours, name] of [[1, "an hour forward"], [-1, "an hour back"], [-1, "an hour before the call"]]) {
        const before = await times();
        need(Object.keys(before).length >= 3, "three lines with their times");
        await page.evaluate((ms) => window.moveClock(ms), hours * 3_600_000);
        // At the call's own pace: the shown time counts by itself between two messages.
        const [from, started] = [call.position(), performance.now()];
        const playing = call.play(from + 6_000, 1);
        for (let i = 0; i < 20; i++) {
          await wait(250);
          const at = Math.min(from + 6_000, from + performance.now() - started);
          const shown = toMs(await page.evaluate(() => window.madad.clock()));
          const by = Math.abs(shown - (at - call.stood()));
          furthest = Math.max(furthest, by);
          if (by > 3_000) problems.push(`${name}: the window says ${shown / 1000} s at ${Math.round(at / 1000)} s of the recording`);
        }
        await playing;
        await caughtUp(page, call);
        const after = await times();
        for (const [id, time] of Object.entries(before)) if (after[id] !== undefined && after[id] !== time) problems.push(`${name}: the time of ${id} went from ${time} to ${after[id]}`);
        await call.play(call.position() + 30_000, 40);
        await caughtUp(page, call);
      }
      const pictures = [await picture(page, "after")];
      // Somebody who was away over the jump gets the same call.
      call.cut();
      await page.evaluate(() => window.moveClock(3_600_000));
      await call.play(call.position() + 20_000, 40);
      call.back();
      await caughtUp(page, call);
      await call.play(call.end, 60);
      await caughtUp(page, call);
      const knows = await page.evaluate(() => window.madad.knows());
      const wanted = call.reader.inOrder();
      if (knows.lines.length !== wanted.length || knows.lines.some(({ id, rev }, i) => id !== wanted[i].id || rev !== wanted[i].rev)) problems.push("at the end the page has other lines than the call");
      await call.close();
      return { problems: [...new Set(problems)], pictures, number: `4 jumps, the shown time never more than ${seconds(furthest)} off` };
    },
  },
  {
    number: 9,
    name: "Arabic and Urdu, 200% letters, 1024 wide: nothing cut off over a whole call",
    async run({ open, picture, make }) {
      const problems = [];
      const pictures = [];
      let looks = 0;
      const cases = ["ar", "ur"].flatMap((lang) => [
        [`${lang}, 1024`, { lang, size: [1024, 700] }],
        [`${lang}, 1024 at 200%`, { lang, size: [1024, 700], zoom: 2 }],
        [`${lang}, 1024, largest captions`, { lang, size: [1024, 700], letters: 44 }],
      ]);
      await Promise.all(cases.map(async ([name, how]) => {
        const { page, call } = await open({ call: make(`story-${how.lang}`), still: true, ...how });
        const card = need(openMoments(call, Infinity).at(-1), "a card and a sentence");
        await page.evaluate(() => window.madad.look());
        await call.play(card, 20);
        await caughtUp(page, call);
        const file = name.replace(/[ ,%]+/g, "-");
        pictures.push(await picture(page, file));
        await call.play(call.end, 20);
        await caughtUp(page, call);
        // The end stays on the screen: whatever is cut there stays cut.
        pictures.push(await picture(page, `${file}-end`));
        const found = await page.evaluate(() => { window.madad.stop(); return [...window.madad.problems]; });
        looks += call.end / 20 / 200;
        for (const [problem, { times, at }] of found) problems.push(`${name}: ${problem} (${times} times, first at ${at})`);
        await page.close();
        await call.close();
      }));
      return { problems, pictures: pictures.sort(), number: `${cases.length} windows, about ${Math.round(looks)} looks at a call of ten minutes` };
    },
  },
  {
    number: 12,
    name: "The processor 4 times slower, two fast speakers: no line jumps",
    not: { webkit: "only Chromium can be slowed down from outside" },
    async run({ open, picture, make, fast }) {
      const { page, call } = await open({ call: make("fast-speaker"), slower: 4 });
      // Only while the call is on: when it ends the window changes its rows, and the captions get another height.
      const ends = call.messages.find(({ type, text }) => type === "call.state" && ["after", "ended"].includes(JSON.parse(text).data.state));
      const until = fast ? 60_000 : need(ends, "an end").at - 1;
      await page.evaluate(() => window.madad.watch());
      const playing = call.play(until, 1);
      const late = [];
      while (call.position() < until) {
        await wait(500);
        const last = await page.evaluate(() => window.madad.last());
        late.push(Math.max(0, call.position() - (call.messages.find(({ seq }) => seq > last)?.at ?? call.position())));
      }
      await playing;
      await caughtUp(page, call, 60_000);
      const seen = await page.evaluate(() => { window.madad.stop(); return { ...window.madad.seen, busy: window.madad.busy }; });
      need(seen.lines > 10, "more than ten lines on the screen");
      const problems = [...seen.down.map((one) => `came down: ${one}`), ...seen.jumps.map((one) => `jumped: ${one}`), ...seen.hidden.map((one) => `not seen: ${one}`)];
      const pictures = [await picture(page, "end")];
      await call.close();
      return {
        problems, pictures,
        number: `${seen.down.length} lines came down, ${seen.jumps.length} jumped, ${seen.words.length} words moved in ${Math.round(until / 1000)} s; ${seen.off.length} times not at the newest words; late by ${seconds(share(late, 0.95))} (95 of 100), ${seconds(Math.max(...late))} at most; one paint ${share(seen.busy, 0.5).toFixed(0)} ms, ${Math.max(...seen.busy).toFixed(0)} ms at most; ${Math.max(...seen.frames).toFixed(0)} ms at most between two pictures of the screen`,
      };
    },
  },
  {
    number: 13,
    name: "A new word after an hour: the browser has no more to do for it than in the first minutes",
    async run({ open, make, engine }) {
      const { page, call } = await open({ call: make("three-hours"), again: true });
      const problems = [];
      const counted = [];
      for (const minute of [6, 60]) {
        await call.play(minute * 60_000, 400);
        // Two lines more as fast as people talk: what goes up at the top has gone, and the words come one by one.
        await call.play(minute * 60_000 + 12_000, 2);
        await caughtUp(page, call);
        const sides = await page.evaluate(() => [...document.querySelectorAll(".mdb-box")].map((box) => {
          const lines = [...box.querySelectorAll(".mdw-line")];
          const { top, bottom } = box.getBoundingClientRect();
          const isSeen = (line) => { const at = line.getBoundingClientRect(); return at.bottom > top && at.top < bottom; };
          const list = getComputedStyle(box.querySelector(".mdw-lines"));
          // A rule that hangs a line on the one before it, or on its place among them ("a + b", ":first-child").
          const rules = (from) => [...from].flatMap((rule) => [...(rule.selectorText ? [rule.selectorText] : []), ...(rule.cssRules ? rules(rule.cssRules) : [])]);
          const hangs = [...document.styleSheets].flatMap((sheet) => rules(sheet.cssRules)).filter((rule) => /[+~]|:(first|last|only|nth)-/.test(rule) && [...box.querySelectorAll(".mdw-lines > *")].some((line) => line.matches(rule)));
          // The lines above are plain blocks. As high as they are when somebody scrolls up to them, or everything would jump.
          const plain = lines.filter((line) => line.closest("[data-far]"));
          const places = () => plain.map((line) => [line, ...line.querySelectorAll(".mdw-top, .mdw-small, .mdw-big")].map((part) => { const at = part.getBoundingClientRect(); return [at.top, at.height, at.left, at.width].map((px) => Math.round(px * 10) / 10).join(" "); }).join(", "));
          const [marked, as] = [plain.map((line) => line.closest("[data-far]")), places()];
          for (const one of marked) one.removeAttribute("data-far");
          const were = places();
          for (const one of marked) one.setAttribute("data-far", "");
          const moved = plain.flatMap((line, i) => (as[i] === were[i] ? [] : [`"${line.textContent.slice(0, 40)}": ${as[i]}, else ${were[i]}`]));
          const nameless = plain.flatMap((line) => [...line.querySelectorAll("button")]).filter((button) => !button.getAttribute("aria-label")).length;
          // What the browser looks at one by one, whatever is in it: a place of its own, a picture of its own, a part that may be drawn or not.
          const own = (el) => { const its = getComputedStyle(el); return its.position !== "static" || its.opacity !== "1" || its.contentVisibility === "auto"; };
          return { lines: lines.length, seen: lines.filter(isSeen).length, hangs, display: list.display, ownPicture: list.willChange !== "auto", whole: lines.length - plain.length, moved, nameless, costly: plain.filter((line) => [line, ...line.querySelectorAll(".mdg-place, .mdg-again")].some(own)).length };
        }));
        counted.push({ minute, sides });
      }
      const [first, later] = counted.map(({ sides }) => sides);
      need(first.length === 2 && later.every(({ lines }) => lines >= DRAWN), "two sides with more lines than are seen");
      for (const [i, { lines, seen, whole, hangs, display, ownPicture, moved, nameless, costly }] of later.entries()) {
        const side = i ? "them" : "me";
        for (const rule of hangs) problems.push(`${side}: "${rule}" hangs a line on the one before it: for each that comes or goes Chromium takes several times as long to put the lines in their places`);
        if (/flex|grid/.test(display)) problems.push(`${side}: the lines stand in a ${display} box, and the browser looks at each of them for every word`);
        if (engine === "webkit" && ownPicture) problems.push(`${side}: the list has a picture of its own, as high as all its lines, and every word is drawn into it`);
        if (whole < seen || whole === lines) problems.push(`${side}: ${whole} of the ${lines} lines of the page are drawn with all they have, ${seen} are seen`);
        for (const one of moved.slice(0, 3)) problems.push(`${side}: a line above stands elsewhere than when it is seen: ${one}`);
        if (nameless) problems.push(`${side}: ${nameless} buttons of the lines above have no name for a screen reader`);
        if (costly) problems.push(`${side}: ${costly} of the lines above have a place or a picture of their own, and the browser looks at each of them for every word`);
        // A window may show a line or two more at one moment than at another.
        if (whole > first[i].whole + 3) problems.push(`${side}: ${whole} lines are drawn with all they have after an hour, ${first[i].whole} after six minutes`);
      }
      await call.close();
      return { problems, number: counted.map(({ minute, sides }) => `after ${minute} minutes ${sides.map(({ lines, seen, whole }) => `${whole} of ${lines} with all they have, ${seen} seen`).join(" and ")}`).join("; ") };
    },
  },
  {
    number: 15,
    name: "Three thousand times and words that came and went: the page keeps none of them",
    alone: true,
    not: {
      chromium: "this is about what WebKit keeps of a text; test 10 watches the memory of both",
      ...(process.platform !== "darwin" && { webkit: "only a Mac says what the page's process needs" }),
    },
    async run({ open, make, memoryOf }) {
      const { page, call } = await open({ call: make("three-hours") });
      // The app's styles and nothing else on the page: only the texts can add to its memory then.
      const styles = await page.evaluate(() => [...document.styleSheets].map(({ href }) => href).filter(Boolean));
      need(styles.length, "the app's styles");
      await page.setContent(`<!doctype html><html data-platform="macos">${styles.map((href) => `<link rel="stylesheet" href="${href}">`).join("")}`, { waitUntil: "load" });
      // Words as large as the captions, and a clock as in the pill and the main window: each text is new and stands for one frame.
      const draw = (many) => page.evaluate(async (many) => {
        const box = document.getElementById("texts") ?? document.body.appendChild(Object.assign(document.createElement("div"), { id: "texts" }));
        box.style.cssText = "position: fixed; inset: 0; z-index: 9; background: canvas; font-variant-numeric: tabular-nums";
        while (box.children.length < 20) box.append(Object.assign(document.createElement(box.children.length % 2 ? "p" : "button"), { style: `margin: 0; font-size: ${box.children.length % 4 < 2 ? 13 : 24}px` }));
        window.drawnTexts ??= 0;
        for (const end = window.drawnTexts + many; window.drawnTexts < end;) {
          for (const place of box.children) place.textContent = new Date(window.drawnTexts++ * 1000).toISOString().slice(11, 19);
          await new Promise(requestAnimationFrame);
        }
      }, many);
      await draw(400);
      const start = await memoryOf(page);
      await draw(TEXTS.many);
      const end = await memoryOf(page);
      await call.close();
      const more = end.mb - start.mb;
      need(Number.isFinite(more), "the memory before and after the texts");
      const problems = [];
      if (more > TEXTS.mb) problems.push(`the page needs ${more.toFixed(1)} MB more after ${TEXTS.many} texts that are gone, ${TEXTS.mb} are allowed`);
      return { problems, number: `${start.mb.toFixed(0)} MB, after ${TEXTS.many} texts ${end.mb.toFixed(0)} MB`, samples: [start, end] };
    },
  },
  {
    number: 16,
    name: "Four thousand lines that came and went: the page keeps nothing of how they looked",
    alone: true,
    not: {
      chromium: "this is about the finished styles that WebKit keeps; test 10 watches the memory of both",
      ...(process.platform !== "darwin" && { webkit: "only a Mac says what the page's process needs" }),
    },
    async run({ open, make, memoryOf }) {
      const { page, call } = await open({ call: make("three-hours") });
      await call.play(6 * 60_000, 400);
      await caughtUp(page, call);
      // The box with its real lines and the app's styles, and no script behind it: only lines come and go.
      const held = await page.evaluate(() => ({
        styles: [...document.styleSheets].map(({ href }) => href).filter(Boolean),
        root: Object.entries({ ...document.documentElement.dataset }),
        box: document.querySelector(".mdw.mdb")?.outerHTML,
      }));
      need(held.styles.length && held.box, "the app's styles and the box with the captions");
      await page.setContent(`<!doctype html><html>${held.styles.map((href) => `<link rel="stylesheet" href="${href}">`).join("")}<body style="display: flex; block-size: 100vh">${held.box}`, { waitUntil: "load" });
      await page.evaluate((root) => { for (const [name, value] of root) document.documentElement.dataset[name] = value; }, held.root);
      // The same words each time, so that nothing but the looks of the new lines can stay behind.
      const pass = (many) => page.evaluate(async (many) => {
        const lists = [...document.querySelectorAll(".mdw-lines")];
        window.madeOf ??= lists.map((list) => [...list.children].slice(-12).map((line) => line.outerHTML));
        for (let gone = 0; gone < many;) {
          for (const [i, list] of lists.entries()) for (const html of window.madeOf[i]) {
            list.insertAdjacentHTML("beforeend", html);
            // A row keeps its height when its words get fewer (stayPut.ts), and no two have the same one.
            for (const row of list.lastElementChild.querySelectorAll(".mdw-small, .mdw-big")) row.style.minBlockSize = `${20 + (window.rowsSoFar = (window.rowsSoFar ?? 0) + 1) / 1000}px`;
            list.firstElementChild.remove();
            gone++;
          }
          await new Promise(requestAnimationFrame);
        }
        return document.querySelectorAll(".mdw-line .mdw-big").length;
      }, many);
      // WebKit clears the looks that only one line ever had a minute after there are a hundred of them. What is there after that stays.
      // It clears while it works, so the rows that are there go on moving a little, as they do in a call.
      const settled = async () => {
        await page.requestGC();
        await page.evaluate(async (frames) => {
          const rows = [...document.querySelectorAll(".mdw-small, .mdw-big")];
          for (let i = 0; i < frames; i++) {
            for (const row of rows) row.style.transform = i % 2 ? "" : "translateY(1px)";
            await new Promise(requestAnimationFrame);
          }
        }, LINES.moves);
        await page.waitForTimeout(LINES.sweep);
        return memoryOf(page);
      };
      need((await pass(800)) > 24, "lines of the call");
      const start = await settled();
      await pass(LINES.many);
      const end = await settled();
      await call.close();
      const more = end.mb - start.mb;
      need(Number.isFinite(more), "the memory before and after the lines");
      const problems = [];
      if (more > LINES.mb) problems.push(`the page needs ${more.toFixed(1)} MB more after ${LINES.many} lines that are gone, ${LINES.mb} are allowed`);
      return { problems, number: `${start.mb.toFixed(0)} MB, after ${LINES.many} lines ${end.mb.toFixed(0)} MB`, samples: [start, end] };
    },
  },
  {
    number: 10,
    name: "Three hours: the memory stays flat after 10 minutes, no freeze over 0.05 s",
    alone: true,
    async run({ open, picture, make, engine, speed, fast, memoryOf }) {
      const { page, call } = await open({ call: make("three-hours") });
      const MINUTE = 60_000;
      const end = fast ? 80 * MINUTE : call.end;
      const samples = [];
      for (let minute = 10; ; minute += 10) {
        const to = Math.min(end, minute * MINUTE);
        await call.play(to, speed);
        await caughtUp(page, call);
        const { freezes, elements } = await page.evaluate(() => ({ freezes: window.madad.freezes.splice(0), elements: document.querySelectorAll("*").length }));
        samples.push({ minute, elements, freezes, ...(await memoryOf(page)) });
        // The clean-up itself stops the page, and nobody asks for one in a call.
        await page.evaluate(() => window.madad.freezes.splice(0));
        if (to === end) break;
      }
      const problems = [];
      const [start, last] = [samples[0], samples.at(-1)];
      // Before the call the window itself opens, with everything it needs.
      const freezes = samples.flatMap(({ freezes }) => freezes).filter(({ at }) => at !== "before");
      const hours = (last.minute - start.minute) / 60;
      const perHour = (last.mb - start.mb) / hours;
      const most = LIMITS[engine];
      // Another WebKit that starts or ends at that moment, and there is no number: then nothing was measured.
      need(process.platform === "win32" || Number.isFinite(perHour), "the memory after 10 minutes and at the end");
      if (perHour > most.mbAnHour && (engine === "chromium" || process.platform === "darwin")) problems.push(`the memory grows by ${perHour.toFixed(1)} MB an hour, ${most.mbAnHour} are allowed`);
      for (const [held, what] of [["nodes", "pieces of a page"], ["listeners", "listeners"]]) if (last[held] > start[held] * 1.1) problems.push(`the page still holds ${last[held]} ${what} after a clean-up, ${start[held]} after 10 minutes`);
      if (last.elements > start.elements * 1.1) problems.push(`the page has ${last.elements} elements, ${start.elements} after 10 minutes`);
      const { lines } = await page.evaluate(() => window.madad.knows());
      if (lines.length !== call.reader.lines.size) problems.push(`${lines.length} lines at the end, the call has ${call.reader.lines.size}`);
      const pictures = [await picture(page, "end")];
      await call.close();
      // A shared test machine can hold any page up for a moment. A freeze of the page's own comes again at the same place: the
      // call is played once more on a new page, until two minutes after the last one, and what comes again there counts.
      const own = [];
      if (freezes.length) {
        // What the window's clock showed; before the call and after it there is none.
        const inTime = (at) => (/^\d+(:\d\d)+$/.test(at) ? at.split(":").reduce((all, part) => all * 60 + Number(part), 0) * 1000 : at === "before" ? 0 : end);
        const second = await open({ call: make("three-hours") });
        await second.call.play(Math.min(end, Math.max(...freezes.map(({ at }) => inTime(at))) + 2 * MINUTE), speed);
        await caughtUp(second.page, second.call);
        const again = await second.page.evaluate(() => window.madad.freezes.splice(0));
        await second.call.close();
        own.push(...freezes.filter(({ at }) => again.some((one) => Math.abs(inTime(one.at) - inTime(at)) <= 10_000)));
      }
      if (own.length) problems.push(`${own.length} freezes over 50 ms, the longest ${Math.max(...own.map(({ ms }) => ms)).toFixed(0)} ms: ${own.slice(0, 6).map(({ ms, at }) => `${ms.toFixed(0)} ms at ${at}`).join(", ")}`);
      return { problems, pictures, samples, number: `${speed} times as fast; ${most.what} ${start.mb.toFixed(1)} MB after 10 minutes, ${last.mb.toFixed(1)} MB at the end (${perHour.toFixed(1)} an hour); ${start.before ? `without a clean-up up to ${Math.max(...samples.map(({ before }) => before)).toFixed(0)} MB; ` : `${start.nodes} and ${last.nodes} pieces and ${start.listeners} and ${last.listeners} listeners held; `}${start.elements} and ${last.elements} elements; ${freezes.length} freezes${freezes.length ? `, ${own.length} of them again at the same place` : ""}` };
    },
  },
];

/** So many new texts, and what the page may need more after them. What WebKit keeps for one is about 4 KB: 12 MB for these. */
const TEXTS = { many: 3000, mb: 5 };
/** Lines that come and go, and how much memory may stay behind. As long as the lines handed down values of their own it was 33 MB.
 *  `sweep`: a little longer than WebKit waits before it clears. */
const LINES = { many: 4000, mb: 10, sweep: 65_000, moves: 400 };

/**
 * What a page may grow in an hour. The words of three hours are kept on purpose, so that one can scroll back to them: 1.5 MB an
 * hour in Chromium. For WebKit it is the whole process as the system sees it, which only says something on a Mac.
 */
const LIMITS = { chromium: { what: "words and page", mbAnHour: 4 }, webkit: { what: "the page's process", mbAnHour: 32 } };
