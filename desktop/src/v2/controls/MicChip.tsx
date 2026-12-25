// The "Record?" prompt's second look (CA-A6, wireframe 7.6; interface flag ca_mic_prompt_v2): an app EchoLedger doesn't
// record by itself holds the microphone and plays sound. It shows in its own window (views/micprompt), which the core puts
// at the top right of the main display, 16 px from its edges, hidden from screen shares and never focused.
// It takes the pill's look (role.hud, docs/v2/pill.md): dark in both themes, the small card's radius and type.
// - Its first line is the site's or app's mark (a calling site's or a known app's own, a globe for any other site) and
//   what uses the microphone, named as people know it (lib/micChip.ts): "Google Meet is using your microphone", with
//   "in Google Chrome · Record this call?" under it, or "Your prep “Kestrel Foods call” is ready.".
// - Its buttons: the main one filled (Record; Start with Assistant when a prep is ready; Never for <site> first for an
//   AI chat or voice site), the others quiet; ⌄ opens a menu under it: Always record …, Never for …, Settings….
// - Enter is the main button and Esc is Not now, read from the system once the pointer has moved onto it (the window
//   never takes the keyboard; overlay::PromptKeys). A line along its foot shows its 12 s, standing still while anything
//   holds it (`held`: the pointer, its menu, the Automation dialog; the core's). Its time is the core's alone: it goes on
//   the core's ask:hide, which counts as Not now. The keyboard's focus in it holds it too, while its window has the
//   keyboard (a menu's item focused in a window that never takes it doesn't count).
// - On a test or exam page (the assessment group) it offers recording only. After Never for …, it says
//   "claude.ai won't be asked about again." with Undo for 5 s (the core takes it away; Undo brings the prompt back for
//   that call), or that it couldn't be saved.
// - An answer that records says Starting… and stays until the call records (the core takes the prompt away then). When
//   nothing records, it stays with the reason, its whole time again; the core opens the main window with the same words.
// Nothing moves under the pointer: an error shows under the buttons, the menu under the card. It speaks the main
// window's language (Urdu: Nastaliq, right to left), as the whole after-call window does.
import { useCallback, useEffect, useId, useRef, useState, type FocusEvent, type KeyboardEvent } from "react";
import { listen } from "@tauri-apps/api/event";
import { api, errorMessage, type AskAnswer, type AskPayload } from "../../lib/ipc";
import { useEscape } from "../../lib/callChoice";
import { chipChoices, chipIcon, chipSeconds, chipSecondLine, chipTitle, chipTitleLine, neverLine, neverNotKeptLine } from "../../lib/micChip";
import { SourceLogo } from "../../components/SourceLogos";
import { GlobeIcon, LucideMicIcon } from "../../components/Icons";
import { lineDir, t, withParts } from "../../i18n";
import { Button, Icon, Icons } from "../components";

/** Its menu open or the keyboard's focus in it, told to the core once each time it changes (the pointer over it the core knows itself). */
function useHold(id: string, held: boolean) {
  const told = useRef(false);
  useEffect(() => {
    if (held === told.current) return;
    told.current = held;
    void api.askHold(id, held).catch(() => undefined);
  }, [id, held]);
  useEffect(() => () => {
    if (told.current) void api.askHold(id, false).catch(() => undefined);
  }, [id]);
}

/** The answers that record: the prompt stays until the call does. */
const RECORDS: AskAnswer[] = ["record", "record_assist", "assist", "always_record"];

/** Whether its window has the keyboard: only then does the focus inside it hold its time. */
const hasKeyboard = () => typeof document.hasFocus !== "function" || document.hasFocus();

/** Enter: in the page (a focused window, a test), or read from the system while the pointer is over it (`window:enter`). */
function useEnter(action: () => void) {
  const latest = useRef(action);
  latest.current = action;
  useEffect(() => {
    const onKey = (e: globalThis.KeyboardEvent) => {
      if (e.key === "Enter" && !(e.target instanceof HTMLButtonElement)) latest.current();
    };
    window.addEventListener("keydown", onKey);
    const heard = listen("window:enter", () => latest.current()).catch(() => undefined);
    return () => {
      window.removeEventListener("keydown", onKey);
      void heard.then((unlisten) => unlisten?.());
    };
  }, []);
}

/** The prompt's mark: the site's or app's own logo, else a globe for a site or a microphone for an app. */
function ChipMark({ ask }: { ask: AskPayload }) {
  const icon = chipIcon(ask);
  if (icon.kind === "mark") {
    return <span className="el-mic-chip__mark el-mic-chip__mark--logo" data-icon="mark" aria-hidden="true"><SourceLogo app={icon.mark} size={32} /></span>;
  }
  return (
    <span className="el-mic-chip__mark" data-icon={icon.kind} aria-hidden="true">
      <Icon icon={icon.kind === "site" ? GlobeIcon : LucideMicIcon} />
    </span>
  );
}

export function MicChip({ ask, held: coreHeld, onClose }: { ask: AskPayload; held: boolean; onClose: (id: string) => void }) {
  const [error, setError] = useState<string | null>(null);
  const [menu, setMenu] = useState(false);
  const [focused, setFocused] = useState(false);
  // Never for …: "claude.ai won't be asked about again." with Undo, or that it couldn't be saved, until the core takes
  // it away (5 s).
  const [never, setNever] = useState<"kept" | "not_kept" | null>(null);
  const busy = useRef(false);
  const menuId = useId();
  const firstItem = useRef<HTMLButtonElement | null>(null);
  // The answer that records, while its start is tried.
  const [starting, setStarting] = useState<AskAnswer | null>(null);
  const held = coreHeld || menu || focused || starting !== null;
  useHold(ask.id, menu || focused);

  const answer = useCallback(async (value: AskAnswer) => {
    if (busy.current) return;
    busy.current = true;
    setError(null);
    setMenu(false);
    if (RECORDS.includes(value)) setStarting(value);
    try {
      await api.askAnswer(ask.id, value);
      if (value === "never") setNever("kept");
      else onClose(ask.id);
    } catch (e) {
      // Never for … not saved: the line says so, and the prompt goes with the core's 5 s as after one saved.
      if (value === "never") setNever("not_kept");
      else setError(errorMessage(e));
    } finally {
      busy.current = false;
      setStarting(null);
      // The menu's item that was chosen went with its menu, without a word (no blur): is the focus still in the prompt?
      setFocused(hasKeyboard() && !!stack.current?.contains(document.activeElement));
    }
  }, [ask.id, onClose]);

  // Undo: the core puts the rules back and shows the prompt again for that call (ask:show), or takes it away (ask:hide).
  const undo = async () => {
    try {
      await api.askUndo(ask.id);
    } catch (e) {
      setError(errorMessage(e));
    }
  };
  const { buttons, menu: items } = chipChoices(ask);
  // One chosen in the menu shows on Record.
  const startingOn = starting && (buttons.find((b) => b.answer === starting) ?? buttons.find((b) => b.answer === "record"))?.answer;
  // The core's sentences come in the window's language or are in its catalogue.
  const said = error && t(error);
  // Esc: the menu first, then Not now. Enter: the main button.
  useEscape(!never, () => (menu ? setMenu(false) : void answer("ignore")));
  useEnter(() => {
    if (!menu && !never && buttons[0]) void answer(buttons[0].answer);
  });
  const stack = useRef<HTMLDivElement | null>(null);
  useEffect(() => {
    if (menu) firstItem.current?.focus();
    // A menu item that held the focus is gone with the menu (no blur comes): the focus is read again.
    else setFocused(hasKeyboard() && !!stack.current && stack.current.contains(document.activeElement));
  }, [menu]);

  const { line, subject } = chipTitleLine(ask);
  const title = chipTitle(ask);
  const second = chipSecondLine(ask);
  const seconds = chipSeconds(ask);
  const label = second ? `${title} ${second}` : title;
  // Up and Down move between the menu's items; Tab leaves it closed.
  const onMenuKey = (e: KeyboardEvent<HTMLDivElement>) => {
    const list = Array.from(e.currentTarget.querySelectorAll<HTMLButtonElement>("[role=menuitem]"));
    const at = list.indexOf(document.activeElement as HTMLButtonElement);
    if (e.key === "ArrowDown" || e.key === "ArrowUp") {
      e.preventDefault();
      const next = e.key === "ArrowDown" ? (at + 1) % list.length : (at - 1 + list.length) % list.length;
      list[next]?.focus();
    } else if (e.key === "Tab") {
      setMenu(false);
    }
  };

  // Focus inside it (a keyboard, a screen reader) holds its time as the pointer does; leaving it lets go.
  const focusHandlers = {
    onFocus: () => setFocused(hasKeyboard()),
    onBlur: (e: FocusEvent<HTMLDivElement>) => {
      if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setFocused(false);
    },
  };
  if (never) {
    const line = never === "kept" ? neverLine(ask) : neverNotKeptLine(ask);
    return (
      <div className="el-root el-embedded el-mic-chip-stack" {...focusHandlers}>
        <section className="el-mic-chip el-mic-chip--done" data-hit data-testid="mic-chip-never" data-kept={never === "kept"} role="status" aria-label={line}>
          <div className="el-mic-chip__done">
            <p className="el-mic-chip__title" dir={lineDir(line)}>{line}</p>
            {never === "kept" && <Button variant="quiet" size="sm" onClick={() => void undo()}>{t("Undo")}</Button>}
          </div>
          {said && <p className="el-mic-chip__error" role="alert" dir={lineDir(said)}>{said}</p>}
        </section>
      </div>
    );
  }
  return (
    <div className="el-root el-embedded el-mic-chip-stack" ref={stack} {...focusHandlers}>
      <section className={`el-mic-chip${held ? " el-mic-chip--held" : ""}`} data-hit data-testid="mic-chip" aria-label={label}>
        <div className="el-mic-chip__head">
          <ChipMark ask={ask} />
          <div className="el-mic-chip__words">
            <p className="el-mic-chip__title" data-testid="mic-chip-title" dir={lineDir(title)}>
              {subject ? withParts(line, { site: <strong className="el-mic-chip__subject" dir="auto">{subject}</strong> }) : line}
            </p>
            {second && <p className="el-mic-chip__second" data-testid="mic-chip-second" dir={lineDir(second)}>{second}</p>}
          </div>
        </div>
        <div className="el-mic-chip__actions">
          {buttons.map((b, i) => (
            <Button key={b.answer} variant={i === 0 ? "primary" : "quiet"} size="sm" loading={startingOn === b.answer} loadingLabel={t("Starting…")} onClick={() => void answer(b.answer)}>{b.label}</Button>
          ))}
          <Button variant="quiet" size="sm" className="el-mic-chip__more" icon={Icons.ChevronDownIcon} aria-label={t("More choices")} title={t("More choices")}
            aria-haspopup="menu" aria-expanded={menu} aria-controls={menu ? menuId : undefined} onClick={() => setMenu((open) => !open)} />
        </div>
        {said && <p className="el-mic-chip__error" role="alert" dir={lineDir(said)}>{said}</p>}
        {/* A refused start gives it its whole time again: the line starts over. */}
        <span className="el-mic-chip__line" aria-hidden="true"><span key={said ? "again" : "first"} style={{ animationDuration: `${seconds}s` }} /></span>
      </section>
      {menu && (
        <div className="el-pill-menu el-mic-chip__menu" id={menuId} role="menu" aria-label={t("More choices")} data-hit onKeyDown={onMenuKey}>
          {items.map((item, i) => (
            <button key={item.answer} type="button" role="menuitem" className="el-pill-menu__item" ref={i === 0 ? firstItem : undefined} onClick={() => void answer(item.answer)}>
              <span className="el-mic-chip__item-text" dir={lineDir(item.label)}>{item.label}</span>
            </button>
          ))}
        </div>
      )}
    </div>
  );
}
