// Runs inside a page: looks at a place every few points and says where the sign of the mouse is not the one that the kind of the thing
// asks for (src/pointers.css). It finds a wrong sign. It can't find a thing that hears a click and does not say so: scripts/pointerClicks.mjs does.
export function pointerSweep(step = 6) {
  const B = ["button", "submit", "reset", "checkbox", "radio", "range", "file", "color"].map((t) => `[type=${t}]`).join();
  const CLICK = `a[href],button,summary,select,label:has([type=checkbox],[type=radio]),input:is(${B}),[data-ptr=click],` +
    "button link menuitem menuitemcheckbox menuitemradio option tab switch checkbox radio treeitem slider".split(" ").map((r) => `[role=${r}]`).join();
  const TEXT = `textarea,[contenteditable]:not([contenteditable=false]),[data-ptr=text],input:not(${B})`;
  const OWN = { grab: "grab", col: "col-resize", row: "row-resize", ew: "ew-resize", ns: "ns-resize", nwse: "nwse-resize", nesw: "nesw-resize", area: "crosshair", zoom: "zoom-in", help: "help", idle: "default" };
  const want = (el) => {
    for (let e = el; e; e = e.parentElement) {
      if (e.matches(":disabled,[aria-disabled=true]")) return "default";
      if (OWN[e.dataset?.ptr]) return OWN[e.dataset.ptr];
      if (e.matches(TEXT)) return "text";
      if (e.matches(CLICK)) return "pointer";
    }
    return "default";
  };
  const wrong = new Map();
  let places = 0;
  let wrongPlaces = 0;
  for (let y = 3; y < innerHeight; y += step) for (let x = 3; x < innerWidth; x += step) {
    const el = document.elementFromPoint(x, y);
    if (!el) continue;
    places++;
    const is = getComputedStyle(el).cursor.replace("auto", "default");
    const w = want(el);
    if (is !== w) {
      wrongPlaces++;
      const key = `${el.tagName.toLowerCase()}.${String(el.className?.baseVal ?? el.className).split(" ")[0]} "${el.textContent.trim().slice(0, 30)}" is ${is}, must be ${w}`;
      if (!wrong.has(key)) wrong.set(key, [x, y]);
    }
  }
  // Beyond the places: words beside a check box, a choice, a switch or a file that stand in no common box with it (a label with "for").
  for (const label of document.querySelectorAll("label")) {
    const of = label.control ?? null;
    const r = label.getBoundingClientRect();
    if (!of || of.disabled || r.width < 2 || r.height < 2 || !(/^(checkbox|radio|file|color)$/.test(of.type ?? "") || of.getAttribute("role") === "switch")) continue;
    if (getComputedStyle(label).cursor !== "pointer") wrong.set(`label "${label.textContent.trim().slice(0, 30)}" belongs to a ${of.type ?? "switch"} and has no hand`, [r.left, r.top]);
  }
  return { places, wrongPlaces, wrong: [...wrong] };
}
