// One mistake for each test, put into a copy of the code while it is built, never into the files themselves. With
// --mistakes every test runs once with its mistake inside and has to find it: a test that stays green then proves nothing.
// `from` has to stand in the file exactly once, so a mistake that no longer fits the code is said and never skipped.
export const MISTAKES = [
  {
    test: 8,
    what: "the old person's card stays when it is taken back",
    file: "src/madad/store/lineStore.ts",
    from: "return view.card?.id === message.data.card_id ? around({ card: undefined }) : undefined;",
    to: "return;",
  },
  {
    test: 8,
    what: "a snapshot without a sentence leaves the old sentence",
    file: "src/madad/store/lineStore.ts",
    from: "around({ state, agreed, card: known(card), say, sayGone",
    to: "around({ state, agreed, card: known(card), ...(say && { say }), sayGone",
  },
  {
    test: 6,
    what: "a line that is there already comes in a second time with the snapshot",
    file: "src/madad/store/lineStore.ts",
    from: "if (take(line)) fresh.push(line);",
    to: "take(line); fresh.push(line);",
  },
  {
    test: 6,
    what: "what comes after a gap is taken as if nothing was missing",
    file: "src/madad/web/source.ts",
    from: "stream.onmessage = ({ data }) => {",
    to: 'stream.onmessage = ({ data }) => { if (data.includes(\'"type":"call.snapshot"\')) return;',
  },
  {
    test: 2,
    what: "of a snapshot only the first part is read",
    file: "src/madad/store/lineStore.ts",
    from: "if (part !== snapshot?.next || seq !== snapshot.seq) {",
    to: "if (part > 1) return;\n    if (part !== snapshot?.next || seq !== snapshot.seq) {",
  },
  {
    test: 14,
    what: "the shown time is counted with the computer's clock",
    file: "src/madad/frame/clock.tsx",
    from: "const at = ms + (performance.now() - from);",
    to: "const at = ms + (Date.now() - started);",
    also: [["const from = performance.now();", "const started = Date.now();"]],
  },
  {
    test: 9,
    what: "long captions do not break into rows",
    file: "src/madad/captions.css",
    from: ".mdw-big { --mdw-row: var(--el-call-caption-big-line); margin: 0;",
    to: ".mdw-big { white-space: nowrap; --mdw-row: var(--el-call-caption-big-line); margin: 0;",
  },
  {
    test: 9,
    what: "the captions do not get the room that is there",
    file: "src/madad/captions/captionBox.css",
    from: ".mdb { container: mdb / size;",
    to: ".mdb { align-self: flex-start; block-size: 120px; container: mdb / size;",
  },
  {
    test: 12,
    what: "the lines go up at once and not softly",
    file: "src/madad/captions/stayPut.ts",
    from: "if (isFar || window.matchMedia",
    to: "if (true || window.matchMedia",
  },
  {
    test: 13,
    what: "the lines far above are drawn with all they have for every word",
    file: "src/madad/captions/stayPut.ts",
    from: "line.setAttribute(\"data-far\", \"\");",
    to: "",
  },
  {
    test: 13,
    what: "the two rows of a line above stand closer together than when it is seen",
    file: "src/madad/captions/captionBox.css",
    from: ".mdw-line[data-far] > :is(.mdw-small, .mdw-big):not(:first-child) { margin-block-start: var(--el-call-caption-rows-them); }",
    to: "",
  },
  {
    test: 13,
    what: "\"Listen again\" of a line above has a place of its own",
    file: "src/madad/captions/captionBox.css",
    from: "[data-far] .mdg-place { display: block; position: static; block-size: 0; }",
    to: "[data-far] .mdg-place { content-visibility: auto; contain-intrinsic-size: 1px; }",
  },
  {
    test: 13,
    what: "the buttons of a line above stand in a flex box",
    file: "src/madad/captions/captionBox.css",
    from: "[data-far] .mdg-place { display: block;",
    to: "[data-far] .mdg-place {",
  },
  {
    test: 13,
    what: "the rule for the lines above does not know \"Add a name\"",
    file: "src/madad/captions/captionBox.css",
    from: ".mdg-place :is(.mdg-again, .mdg-name) { display: block;",
    to: ".mdg-place .mdg-again { display: block;",
  },
  {
    test: 13,
    what: "\"Add a name\" of a line above has its name only in words that are not drawn there",
    file: "src/madad/again/AskAgain.tsx",
    from: "aria-label={named ? word(\"names.offer\", uiLang, { name: named.text }) : word(\"names.empty\", uiLang)}",
    to: "",
  },
  {
    test: 13,
    engine: "chromium",
    what: "the room between two lines hangs on the line before it",
    file: "src/madad/captions/captionBox.css",
    from: ".mdb-page > .mdw-lines > * { margin-block-start",
    to: ".mdb-page > .mdw-lines > * + * { margin-block-start",
  },
  {
    test: 13,
    what: "the lines stand in a flex column",
    file: "src/madad/captions/captionBox.css",
    from: ".mdb-page > .mdw-lines { display: flow-root;",
    to: ".mdb-page > .mdw-lines { display: flex;",
  },
  {
    test: 13,
    engine: "webkit",
    what: "on a Mac the list has a picture of its own",
    file: "src/madad/captions/captionBox.css",
    from: "[data-platform=\"macos\"] .mdb-page > .mdw-lines { will-change: auto; }",
    to: "",
  },
  {
    test: 16,
    engine: "webkit",
    what: "a row hands its line height down to its words",
    file: "src/madad/captions.css",
    from: "@property --mdw-row { syntax: \"*\"; inherits: false; }",
    to: "",
  },
  {
    test: 10,
    what: "every line of three hours stands in the page",
    file: "src/madad/store/lineList.ts",
    from: "export const PAGE_LINES = 60;",
    to: "export const PAGE_LINES = 100_000;",
  },
];

/** Puts one mistake into the files as the page is built. `done()` says whether it got in. */
export function build(mistake) {
  let isIn = false;
  return {
    done: () => isIn,
    plugin: {
      name: "a mistake on purpose",
      enforce: "pre",
      transform(code, id) {
        if (!id.split("?")[0].replaceAll("\\", "/").endsWith(`/desktop/${mistake.file}`)) return undefined;
        let next = code.replaceAll("\r\n", "\n");
        for (const [from, to] of [[mistake.from, mistake.to], ...(mistake.also ?? [])]) {
          if (next.split(from).length !== 2) throw new Error(`the mistake "${mistake.what}" does not fit ${mistake.file} any more: "${from}" stands there ${next.split(from).length - 1} times`);
          next = next.replace(from, () => to);
        }
        isIn = true;
        return { code: next, map: null };
      },
    },
  };
}
