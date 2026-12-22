// Show on my phone (V23-33, API_ASSIST 1.10.4, behind `ca_phone_view`): the card's ⋯ offers the running session to the
// person's phone, where it follows the card in larger text. The relay's `companion` says whether it is offered and
// whether the phone follows it now; the card says so in one quiet line at the top of its answer area, so the chips and
// Help me now never move. The phone's presses come back as the card's own events.
import { t } from "../../i18n";
import { Icons } from "../components";
import type { CardState } from "./card";

/** ⋯'s item: on or off for this call, and what a press does. Kept while the phone shows the call, whatever the flag,
 * so it can always be stopped. */
export type PhoneMenu = { on: boolean; onToggle: () => void };

/** ⋯'s item: "Show on my phone", checked while on (its tick at the end, as a submenu's › is). */
export function PhoneMenuItem({ menu, onPick, className }: { menu: PhoneMenu; onPick: () => void; className?: string }) {
  return (
    <button type="button" role="menuitemcheckbox" aria-checked={menu.on} className={className} data-testid="assist-phone-menu" onClick={onPick}>
      {t("Show on my phone")}
      <span className="el-assist__more el-assist__tick" aria-hidden="true">{menu.on ? <Icons.CheckIcon /> : null}</span>
    </button>
  );
}

/** The card's line about the phone (pure): following now, or offered and waiting for the phone; none when not offered. */
export function phoneLineWords(phone: CardState["phone"]): string | null {
  if (!phone?.offered) return null;
  return phone.connected ? t("Showing on your phone") : t("Open EchoLedger on your phone");
}

/** The line itself, a phone before its words; nothing when the session isn't offered to the phone. */
export function PhoneLine({ phone }: { phone: CardState["phone"] }) {
  const words = phoneLineWords(phone);
  if (!words) return null;
  return (
    <p className={`el-assist__phone el-caption${phone?.connected ? " el-assist__phone--on" : ""}`} role="status" data-testid="assist-phone">
      <Icons.DeviceIcon aria-hidden="true" />
      <span>{words}</span>
    </p>
  );
}
