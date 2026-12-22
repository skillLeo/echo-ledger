// Show on my phone (V23-33, API_ASSIST 1.10.4, behind `ca_phone_view`): the card's ⋯ offers the running session to the
// person's phone, where it follows the card in larger text. The relay's `companion` says whether it is offered and
// whether the phone follows it now; the card says so in one quiet line at the top of its answer area, so the chips and
// Help me now never move. The phone's presses come back as the card's own events.
import { t } from "../../i18n";
import { Icons } from "../components";
import type { CardState } from "./card";

/** ⋯'s item: on or off for this call, and what a press does. */
export type PhoneMenu = { on: boolean; onToggle: () => void };

/** ⋯'s words for the item (pure): what pressing it does. */
export function phoneMenuWords(on: boolean): string {
  return on ? t("Stop showing on my phone") : t("Show on my phone");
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
