// The call window's styles: the design values (tokens.css, shared with the v2 screens, loaded once) and its own.
import "../tokens.css";
import "./captions.css";

/** The faces come with the app, but the browser reads each one only when a first word needs it. Such a word is drawn in another
 *  face first, and its line jumps when the right one is there. So they are read at once: every face in every weight. */
const FACES: [face: string, letters: string, weights: number[]][] = [
  ["Inter", "a", [400]],
  ["IBM Plex Sans Arabic", "ا", [400, 500, 600, 700]],
  ["EL Nastaliq", "ا", [400]],
  // The signs around a name inside an Urdu line have a file of their own under the same name.
  ["EL Nastaliq", "\u2068", [400]],
  ["Caption Signs", "\u2068", [400]],
  // It draws nothing, but says how far down Urdu words stand (captions.css, --mdw-face-ur-line).
  ["EL Urdu Line", " ", [400]],
];
/** The first row with a picture beside Arabic letters makes WebKit stop: 20 ms on a quiet Mac, over 100 on a busy one, once for
 *  every weight. So such a row is drawn as the window opens, beyond its edge. A hidden one does not help: it is never drawn. */
function drawPicture(weight: number) {
  const row = document.createElement("span");
  row.className = "mdw";
  row.dataset.face = "ar";
  row.dir = "rtl";
  row.ariaHidden = "true";
  row.textContent = "م 👍";
  row.style.cssText = `position: fixed; top: 0; left: -999px; font-weight: ${weight}`;
  document.body.append(row);
  row.getBoundingClientRect();
  row.remove();
}

/** Each of them comes when it is there. What was drawn before that has other sizes then, and WebKit says it nowhere else. */
export const faces: readonly Promise<unknown>[] = FACES.flatMap(([face, letters, weights]) =>
  weights.map((weight) =>
    Promise.resolve(document.fonts?.load(`${weight} 1em "${face}"`, letters))
      .then(() => face === "IBM Plex Sans Arabic" && drawPicture(weight))
      .catch(() => {}),
  ),
);
