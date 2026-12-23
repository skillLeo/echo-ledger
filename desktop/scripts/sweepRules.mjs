// The sweep's own rules (src/v2/gallery/sweepChecks.mjs), each on a small page made for it, so a change to a check
// can't quietly stop it seeing what it is for, or start saying what isn't wrong:
//   1. English on an Urdu page: a word the app has in Urdu is said; words marked as another language (lang="en") or as
//      kept as written (translate="no") are not.
//   2. Focus rings: a box that takes focus and holds the next control (a tab's panel) is judged by its own ring; a
//      control that looks the same with focus as without (a chosen swatch's ring that focus doesn't change) is said.
//   3. Controls over controls: a row scrolled past its list's edge is cut there, so it never lies over what comes after
//      the list; two buttons drawn over each other are said.
//   node scripts/sweepRules.mjs        (fails, listing each rule that doesn't hold)
import { chromium } from "playwright";
import { focusWalk, layoutAudit, sweepAudit } from "../src/v2/gallery/sweepChecks.mjs";

const RING = ".el-root :focus { outline: none; } .el-root :focus-visible { outline: 2px solid rgb(19, 135, 129); outline-offset: 2px; }";
const problems = [];
const expectEqual = (rule, got, want) => {
  if (JSON.stringify(got) !== JSON.stringify(want)) problems.push(`${rule}: ${JSON.stringify(got)}, not ${JSON.stringify(want)}`);
};

const browser = await chromium.launch();
try {
  const page = await browser.newPage({ viewport: { width: 800, height: 600 } });

  // 1. English on an Urdu page.
  await page.setContent(`<html lang="ur" dir="rtl"><body><div class="el-root">
    <p><span>Delete</span></p>
    <p><span lang="en">English</span></p>
    <p><span translate="no">Code</span>: <span>ریکارڈ نہیں ہوتی</span></p>
    <article lang="en"><p><strong>Transcribe</strong> writes the words.</p><table><tr><td>Save audio</td></tr></table></article>
    <button aria-label="Close">x</button>
  </div></body></html>`);
  const words = (await page.evaluate(sweepAudit, { scope: ".el-root", keys: ["Delete", "English", "Code", "Transcribe", "Save audio", "Close"], skip: ["[data-people]"] }))
    .filter((f) => f.startsWith("English on the Urdu page"));
  expectEqual("1. English on an Urdu page", words, ['English on the Urdu page: "Delete" (span. "Delete")', 'English on the Urdu page (aria-label): "Close"']);

  // 2. Focus rings.
  await page.setContent(`<html lang="en"><head><style>${RING}
    .el-root .chosen { outline: 2px solid rgb(15, 110, 106); outline-offset: 2px; }</style></head><body><div class="el-root">
    <div role="tablist"><button role="tab">Guides</button></div>
    <div role="tabpanel" tabindex="0" style="padding: 16px"><button>Find</button></div>
    <button class="chosen">Automatic</button>
    <button>Last</button>
  </div></body></html>`);
  const focus = await focusWalk(page, 5);
  expectEqual("2. Focus rings", focus.filter((f) => /ring/.test(f)), ['focus with no ring: button.chosen "Automatic"']);

  // 3. Controls over controls.
  await page.setContent(`<html lang="en"><body><div class="el-root" style="font: 16px sans-serif">
    <div style="display: flex; flex-direction: column; height: 300px; width: 300px">
      <div style="flex: 1; overflow: auto">${Array.from({ length: 12 }, (_, i) => `<button style="display: block; height: 40px; width: 100%">Row ${i + 1}</button>`).join("")}</div>
      <button style="height: 40px">Status</button>
    </div>
    <div><button style="width: 80px; margin-inline-end: -30px">One</button><button style="width: 80px">Two</button></div>
  </div></body></html>`);
  // The list scrolled so its seventh row is cut by the list's foot: three quarters of it drawn, the rest (not drawn)
  // where the status button below the list is.
  await page.evaluate(() => { document.querySelector('[style*="overflow: auto"]').scrollTop = 10; });
  const overlaps = (await page.evaluate(layoutAudit, { scope: ".el-root" })).filter((f) => f.startsWith("controls overlap"));
  expectEqual("3. Controls over controls", overlaps, ['controls overlap: button. "One" / button. "Two"']);
} finally {
  await browser.close();
}
if (problems.length) {
  console.error(problems.join("\n"));
  process.exit(1);
}
console.log("sweep rules: 3 of 3 hold");
