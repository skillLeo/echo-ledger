import { useEffect, useId, useLayoutEffect, useRef, useState, type CSSProperties, type KeyboardEvent, type ReactNode } from "react";
import { Icon } from "./Button";
import { CheckIcon, ChevronDownIcon } from "./icons";
import { Layer, placeMenu, regionOf, type MenuPlace } from "./Menu";
import { useEscFromNothing } from "../../lib/overPage";

/**
 * `dir` for labels with no letters ("1.5×"), which otherwise follow the page's direction. `end`: what the option shows at
 * its end (a plan's tag, "Not available"), its words in `name` (the option's accessible name, else its label).
 * `disabled`: shown, never picked.
 */
export type SelectOption = { value: string; label: string; dir?: "ltr" | "rtl"; end?: ReactNode; name?: string; disabled?: boolean };

export type SelectProps = {
  /** The visible label above the control, or, with `hideLabel`, only its accessible name. */
  label: ReactNode;
  hideLabel?: boolean;
  options: SelectOption[];
  value: string;
  onChange: (value: string) => void;
  disabled?: boolean;
  className?: string;
  /** What the closed control says, when not the chosen option's label ("30 days" for "Plan default (30 days)"). */
  shown?: string;
};

/**
 * A select-only combobox: one press anywhere on the control or on its label opens the list (not only the arrow). Arrow keys, Home and
 * End move, Enter or Space picks, Esc closes without a change, typing a letter jumps to the next match (and opens a closed
 * list there). Every letter typed on it is its own, never a shortcut of the window. Focus stays on the control; the
 * highlighted option is its active descendant. The list floats in its own layer above the page (D-235:
 * inside a dialog, whose body scrolls and clips, it was cut off), placed from the control as a button's menu is: under
 * it, or over it when there is more room above, at least as wide as the control, inside the window.
 */
export function Select({ label, hideLabel, options, value, onChange, disabled, className, shown }: SelectProps) {
  const id = useId();
  const [open, setOpen] = useState(false);
  const selected = Math.max(0, options.findIndex((o) => o.value === value));
  const [active, setActive] = useState(selected);
  const root = useRef<HTMLDivElement>(null);
  const control = useRef<HTMLButtonElement>(null);
  const list = useRef<HTMLUListElement>(null);
  const [place, setPlace] = useState<(MenuPlace & { width: number }) | null>(null);

  // Placed from the control before it is drawn, and again when the window or what scrolls under it moves.
  useLayoutEffect(() => {
    if (!open) {
      setPlace(null);
      return;
    }
    const put = () => {
      const el = list.current;
      const at = control.current;
      if (!el || !at) return;
      const anchor = at.getBoundingClientRect();
      const box = el.getBoundingClientRect();
      const size = { width: Math.max(box.width, anchor.width), height: Math.max(box.height, el.scrollHeight) };
      const rightToLeft = getComputedStyle(at).direction === "rtl";
      const next = { ...placeMenu({ anchor, size, region: regionOf(at), view: { width: window.innerWidth, height: window.innerHeight }, align: "start", rtl: rightToLeft }), width: anchor.width };
      setPlace((now) => (now && now.left === next.left && now.top === next.top && now.up === next.up && now.room === next.room && now.width === next.width ? now : next));
    };
    put();
    window.addEventListener("resize", put);
    document.addEventListener("scroll", put, true);
    return () => {
      window.removeEventListener("resize", put);
      document.removeEventListener("scroll", put, true);
    };
  }, [open]);

  useEffect(() => {
    if (!open) return;
    // The list is in its own layer, not inside the control's box: a press on it is not "away".
    const away = (e: PointerEvent) => {
      const at = e.target as Node;
      if (!root.current?.contains(at) && !list.current?.contains(at)) setOpen(false);
    };
    document.addEventListener("pointerdown", away);
    return () => document.removeEventListener("pointerdown", away);
  }, [open]);

  useEffect(() => {
    if (open) document.getElementById(`${id}-opt-${active}`)?.scrollIntoView?.({ block: "nearest" });
  }, [open, active, id]);

  useEscFromNothing(list, () => setOpen(false), open);

  const show = (at = selected) => {
    // On a Mac a press gives a button no focus: without this Esc and the arrows would not reach the open list.
    control.current?.focus();
    setActive(at);
    setOpen(true);
  };
  const pick = (index: number) => {
    const option = options[index];
    if (option?.disabled) return;
    if (option && option.value !== value) onChange(option.value);
    setOpen(false);
    control.current?.focus();
  };

  const keyDown = (e: KeyboardEvent<HTMLButtonElement>) => {
    const last = options.length - 1;
    if (e.key.length === 1 && e.key !== " " && !e.ctrlKey && !e.metaKey && !e.altKey) {
      e.preventDefault();
      e.stopPropagation();
      const from = (i: number) => ((open ? active : selected) + 1 + i) % options.length;
      const hit = options.findIndex((_, i) => options[from(i)].label.toLocaleLowerCase().startsWith(e.key.toLocaleLowerCase()));
      if (hit >= 0) show(from(hit));
      return;
    }
    if (!open) {
      if (["ArrowDown", "ArrowUp", "Enter", " "].includes(e.key)) {
        e.preventDefault();
        show(e.key === "ArrowUp" ? Math.max(0, selected - 1) : selected);
      }
      return;
    }
    switch (e.key) {
      case "ArrowDown": e.preventDefault(); setActive((a) => Math.min(last, a + 1)); break;
      case "ArrowUp": e.preventDefault(); setActive((a) => Math.max(0, a - 1)); break;
      case "Home": e.preventDefault(); setActive(0); break;
      case "End": e.preventDefault(); setActive(last); break;
      case "Enter":
      case " ": e.preventDefault(); pick(active); break;
      case "Escape": e.preventDefault(); e.stopPropagation(); setOpen(false); break;
      case "Tab": if (options[active]?.disabled) setOpen(false); else pick(active); break;
    }
  };

  return (
    <div className={["el-field", "el-select", className].filter(Boolean).join(" ")} ref={root}>
      {/* Like a native label: a press on it focuses the control, and here opens it too. */}
      <span id={`${id}-label`} className={hideLabel ? "el-visually-hidden" : "el-field__label el-select__label"}
        onClick={() => { if (disabled) return; if (open) control.current?.focus(); else show(); }}>{label}</span>
      <button ref={control} type="button" className="el-select__control" role="combobox" disabled={disabled}
        aria-haspopup="listbox" aria-expanded={open} aria-controls={`${id}-list`} aria-labelledby={`${id}-label ${id}-value`}
        aria-activedescendant={open ? `${id}-opt-${active}` : undefined}
        onClick={() => (open ? setOpen(false) : show())} onKeyDown={keyDown}>
        <span className="el-select__value" id={`${id}-value`} dir={shown === undefined ? options[selected]?.dir ?? "auto" : "auto"}>{shown ?? options[selected]?.label}</span>
        <Icon icon={ChevronDownIcon} />
      </button>
      {open && (
        <Layer from={control.current}>
        <ul ref={list} className="el-menu el-menu--floating el-select__list" role="listbox" id={`${id}-list`} aria-labelledby={`${id}-label`} tabIndex={-1}
          data-up={place?.up || undefined} style={placed(place)}>
          {options.map((o, i) => (
            <li key={o.value} id={`${id}-opt-${i}`} role="option" className="el-menu__option" aria-selected={i === selected}
              aria-disabled={o.disabled || undefined} aria-label={o.name} data-active={i === active || undefined} dir={o.dir ?? "auto"}
              onMouseDown={(e) => e.preventDefault()} onMouseEnter={() => setActive(i)} onClick={() => pick(i)}>
              <span className="el-menu__check">{i === selected && <Icon icon={CheckIcon} />}</span>
              {o.end === undefined ? o.label : <><span className="el-menu__label">{o.label}</span>{o.end}</>}
            </li>
          ))}
        </ul>
        </Layer>
      )}
    </div>
  );
}

/** The list's place in the window: where placeMenu put it, at least as wide as the control, scrolling when taller. */
function placed(place: (MenuPlace & { width: number }) | null): CSSProperties {
  if (!place) return { left: 0, top: 0, visibility: "hidden" };
  return {
    left: place.left,
    top: place.top,
    minInlineSize: `${place.width}px`,
    ...(place.room ? { maxBlockSize: `${place.room}px`, overflowY: "auto" } : {}),
  };
}
