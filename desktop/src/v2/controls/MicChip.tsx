// The "Record?" prompt's second look (CA-A6, wireframe 7.6; interface flag ca_mic_prompt_v2): an app EchoLedger doesn't
// record by itself holds the microphone and plays sound. It shows in the after-call window, which the core puts at the
// top right of the main display, 16 px from its edges; that window is hidden from screen shares and never takes focus.
// It takes the pill's look (role.hud, docs/v2/pill.md): dark in both themes, the small card's radius and type.
// - Its first line is the site's or app's mark (a calling site's or a known app's own, a globe for any other site) and
//   what uses the microphone, named as people know it (lib/micChip.ts): "Google Meet is using your microphone", with
//   "in Google Chrome · Record this call?" under it, or "Your prep “Mehran Foods call” is ready.".
// - Its buttons: the main one filled (Record; Start with Assistant when a prep is ready; Never for <site> first for an
//   AI chat or voice site), the others quiet; ⌄ opens a menu under it: Always record …, Never for …, Settings….
// - Enter is the main button and Esc is Not now, read from the system while the pointer is over it (the window never
//   takes the keyboard). A line along its foot runs its 12 s; the pointer over it, or its menu open, holds it. Going by
//   itself counts as Not now (the core's).
// Nothing moves under the pointer: an error shows under the buttons, the menu under the card. It speaks the main
// window's language (Urdu: Nastaliq, right to left), as the whole after-call window does.
import { useCallback, useEffect, useId, useRef, useState, type KeyboardEvent } from "react";
import { listen } from "@tauri-apps/api/event";
import { api, errorMessage, type AskAnswer, type AskPayload } from "../../lib/ipc";
import { useEscape } from "../../lib/callChoice";
import { chipChoices, chipIcon, chipSeconds, chipSecondLine, chipTitle, chipTitleLine } from "../../lib/micChip";
import { SourceLogo } from "../../components/SourceLogos";
import { GlobeIcon, LucideMicIcon } from "../../components/Icons";
import { lineDir, t, withParts } from "../../i18n";
import { Button, Icon, Icons } from "../components";

/** Once the pointer leaves it, the prompt stays at least this long (detect::ASK_RESUME_MS). */
export const RESUME_MS = 2_000;

/**
 * The prompt's own clock, beside the core's (which hides the window and counts it as Not now): it goes after `seconds`;
 * held, it waits; let go, it counts on from what it had left, at least [`RESUME_MS`].
 */
function useChipClock(id: string, seconds: number, held: boolean, onGone: (id: string) => void) {
  const left = useRef(seconds * 1000);
  useEffect(() => {
    if (held) return;
    const from = Date.now();
    const timer = window.setTimeout(() => onGone(id), left.current);
    return () => {
      window.clearTimeout(timer);
      left.current = Math.max(left.current - (Date.now() - from), RESUME_MS);
    };
  }, [id, held, onGone]);
}

/** The pointer over the prompt or its menu open, told to the core once each time it changes. */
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

export function MicChip({ ask, onClose }: { ask: AskPayload; onClose: (id: string) => void }) {
  const [error, setError] = useState<string | null>(null);
  const [menu, setMenu] = useState(false);
  const [over, setOver] = useState(false);
  const busy = useRef(false);
  const menuId = useId();
  const firstItem = useRef<HTMLButtonElement | null>(null);
  const held = over || menu;
  useHold(ask.id, held);
  useChipClock(ask.id, chipSeconds(ask), held, onClose);

  const answer = useCallback(async (value: AskAnswer) => {
    if (busy.current) return;
    busy.current = true;
    setError(null);
    setMenu(false);
    try {
      await api.askAnswer(ask.id, value);
      onClose(ask.id);
    } catch (e) {
      setError(errorMessage(e));
    } finally {
      busy.current = false;
    }
  }, [ask.id, onClose]);

  const { buttons, menu: items } = chipChoices(ask);
  // Esc: the menu first, then Not now. Enter: the main button.
  useEscape(true, () => (menu ? setMenu(false) : void answer("ignore")));
  useEnter(() => {
    if (!menu && buttons[0]) void answer(buttons[0].answer);
  });
  useEffect(() => {
    if (menu) firstItem.current?.focus();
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

  return (
    <div className="el-root el-embedded el-mic-chip-stack" onPointerEnter={() => setOver(true)} onPointerLeave={() => setOver(false)}>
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
            <Button key={b.answer} variant={i === 0 ? "primary" : "quiet"} size="sm" onClick={() => void answer(b.answer)}>{b.label}</Button>
          ))}
          <Button variant="quiet" size="sm" className="el-mic-chip__more" icon={Icons.ChevronDownIcon} aria-label={t("More choices")} title={t("More choices")}
            aria-haspopup="menu" aria-expanded={menu} aria-controls={menu ? menuId : undefined} onClick={() => setMenu((open) => !open)} />
        </div>
        {error && <p className="el-mic-chip__error" role="alert" dir={lineDir(error)}>{error}</p>}
        <span className="el-mic-chip__line" aria-hidden="true"><span style={{ animationDuration: `${seconds}s` }} /></span>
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
