// When something may be drawn at once and not only with the next frame. A new word takes the page longer to make ready (React,
// where everything stands) than the browser to paint. Begun when it comes, this work fills the wait for the frame; begun with
// the frame, it came behind that wait. What is seen, and in which frame at the latest, is the same.

/** So long after the wheel, a finger or a key the page may still move because of it. */
export const HAND_MS = 1000;

/** Something was drawn like this since the last frame. A second time would be work that nobody sees. */
let isDrawn = false;
let handUntil = -Infinity;
let listens = false;

/** While a hand moves the page, only a frame knows how far: WebKit scrolls by itself and tells the page with the next frame. Drawn
 *  before that, the page would be put back to where it was. */
function listen() {
  if (listens) return;
  listens = true;
  const touched = () => void (handUntil = performance.now() + HAND_MS);
  const held = ({ buttons }: MouseEvent) => buttons && touched();
  for (const type of ["wheel", "touchstart", "touchmove", "touchend", "keydown", "pointerdown", "pointerup"]) window.addEventListener(type, touched, { capture: true, passive: true });
  window.addEventListener("pointermove", held, { capture: true, passive: true });
}

/** Runs `draw` once, right after what goes on now, so that all that came in one moment is drawn together, and with the next frame at the
 *  latest. Says no when it has to be the frame: then nothing was asked for. */
export function soon(draw: () => void): boolean {
  listen();
  if (isDrawn || document.visibilityState !== "visible" || performance.now() < handUntil) return false;
  isDrawn = true;
  let isDue = true;
  const once = () => {
    if (isDue) draw();
    isDue = false;
  };
  setTimeout(once);
  requestAnimationFrame(() => {
    isDrawn = false;
    once();
  });
  return true;
}
