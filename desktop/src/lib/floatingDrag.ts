// Where a press on a floating window's header (the captions' header, the Live Assist card's bar) drags the window from:
// a primary press anywhere on it but its buttons and other controls, which stay what they are.

/** Whether a press with `button` on `target` starts a drag of the window (pure). */
export function dragsFromHeader(target: EventTarget | null, button: number): boolean {
  return button === 0 && target instanceof Element && !target.closest("button, a, input, select, textarea, [role='button'], [role='menu'], [role='menuitem']");
}
