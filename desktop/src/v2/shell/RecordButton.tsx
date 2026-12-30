// REC-01 (PLAN_BUGS_PILL 3, the owner's decision): Record at the top of the rail is one button. A press anywhere on it
// opens its menu with the first item highlighted (Enter starts it); a right-click opens the same menu. A small ⌄ badge
// at its corner shows it has a menu, as the web's Record does (recordButton.css); it is part of the button.
// The button says what is happening: a red dot; while recording a red square with the time under it ("1:40"); paused, two
// amber bars and the word "Paused". Its tooltip says what can be done now: "Record (⌘N)", while recording "Stop (⌘.) or
// pause…", paused "Paused. Resume or stop…". The keys act at once, without the menu (NavShell); the button opens the
// menu, so it names no keys of its own to a screen reader (each item names its own). The menu is made from
// actions.json (UX-21); on a Mac the system draws it (native_menu.rs), elsewhere it is the page's own. Every word is the
// window's language (D-253).
import { useRef, useState } from "react";
import { Icon } from "../components/Button";
import { ChevronDownIcon, LockIcon } from "../components/icons";
import { ContextMenu, menuPointBeside, rtl, type MenuItem } from "../components/Menu";
import { useTip } from "../components/Tip";
import { api } from "../../lib/ipc";
import { nativeItems, shortcutOf, type ActionContext } from "../actions/registry";
import { t } from "../../i18n";
import { levelOf, unlimited, useKnownStorage } from "../../lib/storage";
import { useRecordedTime } from "../../lib/recordedClock";
import "./recordButton.css";

/** Whether menus are the system's own here: the Mac app (the core marks <html data-platform="macos"> before the page). */
const nativeMenus = () => typeof document !== "undefined" && document.documentElement.dataset.platform === "macos";

/** Beside the button and past its ⌄ badge, which stands out of the button's end corner, so no menu ever covers it. */
const besideRecord = (button: HTMLElement) => {
  const point = menuPointBeside(button);
  const badge = button.querySelector(".el-record__more")?.getBoundingClientRect();
  if (!badge?.width) return point;
  return { ...point, x: rtl(button) ? Math.min(point.x, badge.left) : Math.max(point.x, badge.right) };
};

/** What the button shows: nothing recording, a recording running, or one paused. */
export type RecordState = "idle" | "recording" | "paused";

export function RecordButton({ state, time: given, menu, ctx, onEmpty, locked }: {
  state: RecordState;
  /** The recording's time ("1:40"), under the button while one runs. */
  time?: string;
  /** The menu's items (registry menuItems: each sends its action id). */
  menu: (MenuItem & { action: string })[];
  ctx: ActionContext;
  /** With nothing in the menu (a viewer's computer records nothing), a press does this instead (opens Home). */
  onEmpty?: () => void;
  /** The sidebar's Customize mode (2.0.0-cg): Record can't be moved or hidden, said in these words, a lock drawn. */
  locked?: string;
}) {
  // The window's one recording clock (lib/recordedClock): the same second as the status line and Home.
  const time = useRecordedTime(given);
  const button = useRef<HTMLButtonElement>(null);
  const [at, setAt] = useState<{ x: number; y: number } | null>(null);
  // A press on the button while its menu is open closes it (the menu has gone by the click, on the press).
  const wasOpen = useRef(false);
  const open = (point: { x: number; y: number }) => {
    if (!menu.length) return onEmpty?.();
    if (nativeMenus()) {
      // Right to left the system's menu ends at the point (its right edge), as the page's own menu does.
      void api.nativeMenuPopup(nativeItems(menu), point.x, point.y, undefined, true, rtl(button.current)).catch(() => setAt(point));
      return;
    }
    setAt(point);
  };
  const keys = shortcutOf("file.newRecording", ctx.platform);
  const stopKeys = shortcutOf("live.stopRecording", ctx.platform);
  // Its keys read left to right in every language (⌘N, never N⌘ after Urdu): t() keeps a given value whole.
  const [tip, tipShown] = useTip(state === "paused" ? t("Paused. Resume or stop…")
    : state === "recording" ? (stopKeys ? t("Stop (:keys) or pause…", { keys: stopKeys }) : t("Recording"))
      : keys ? t("Record (:keys)", { keys }) : t("Record"));
  // The account's storage (STO-C, plan §3): almost full or full, said under the button in two short words (the rail is
  // narrow) and whole in its name.
  const space = useKnownStorage();
  const level = space && !unlimited(space) ? levelOf(space) : "ok";
  const storage = level === "urgent" ? t("storage_context.rail_urgent") : level === "full" ? t("storage_context.rail_full") : null;
  const name = state === "idle" ? (level === "urgent" ? t("Record · storage almost full") : level === "full" ? t("Record · storage full") : t("Record"))
    : state === "paused" ? (time ? t("Recording paused, :time", { time }) : t("Recording paused"))
      : time ? t("Recording, :time", { time }) : t("Recording");
  const context = (e: React.MouseEvent) => {
    e.preventDefault();
    open({ x: e.clientX, y: e.clientY });
  };
  return (
    <div className={`el-rail__record el-rail__record--${state}${state === "idle" ? "" : " el-rail__record--on"}`}>
      <button type="button" ref={button} className="el-record__button" aria-label={locked ? `${name}${t("shell_context.separator")}${locked}` : name} aria-haspopup="menu" aria-expanded={!!at}
        {...tip}
        onPointerDown={() => {
          wasOpen.current = !!at;
          tip.onPointerDown();
        }}
        onClick={(e) => {
          // A click from the keyboard (Enter, Space) always opens it.
          const closes = wasOpen.current && e.detail > 0;
          wasOpen.current = false;
          if (closes) setAt(null);
          // Beside the button (and its badge), so the time under it stays in sight.
          else if (button.current) open(besideRecord(button.current));
        }}
        onContextMenu={context}>
        <span className={state === "idle" ? "el-record__dot" : "el-record__stop"} aria-hidden="true" />
        <span className="el-record__more" data-testid="record-more" aria-hidden="true"><Icon icon={ChevronDownIcon} /></span>
        {locked && <span className="el-rail__lock" aria-hidden="true"><Icon icon={LockIcon} /></span>}
      </button>
      <span className="el-rail__label" aria-hidden="true">{state === "paused" ? t("Paused") : state !== "idle" && time ? time : t("Record")}</span>
      {storage && (
        <span className={`el-rail__storage el-rail__storage--${level}`} data-testid="record-storage" aria-hidden="true">{storage}</span>
      )}
      {tipShown}
      {at && <ContextMenu label={t("Record")} items={menu} at={at} onClose={() => setAt(null)} wide />}
    </div>
  );
}
