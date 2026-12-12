// The avatar's menu (DES-08 + UX-18, PLAN_V2_1_POLISH): under its header (the 40 px avatar, the name, the email and the
// plan with the month's minutes, NavShell's), Add photo while there is no photo (else Edit profile) · Theme (Light,
// Dark, System) · the Zoom row (v21_zoom) | Plan & usage · Settings ⌘, · Keyboard shortcuts ⌘/ · Help | the admin
// panel and the workspace, where the account has them | Sign out, last and apart. Each item is actions.json's command
// (its words, icon and keys, UX-21), in the window's language; Settings and Help say the plan's short words, as the web's
// account menu does.
import { t, tc } from "../../i18n";
import { Icons } from "../components";
import type { MenuItem } from "../components/Menu";
import { menuItems, type Platform } from "../actions/registry";
import type { ThemeChoice } from "../../lib/theme";

/** What the menu does: each of its items' own, the window's. */
export type AccountActions = {
  /** Settings › Profile with its picture row (Add photo). */
  addPhoto: () => void;
  /** Settings › Profile. */
  editProfile: () => void;
  theme: (choice: ThemeChoice) => void;
  /** Settings › Plan & usage (the PlanV2 page): the item says the page's own name. */
  plan: () => void;
  settings: () => void;
  shortcuts: () => void;
  help: () => void;
  signOut: () => void;
};

export type AccountMenu = {
  platform: Platform;
  /** The account has a photo (Edit profile then, never Add photo). */
  photo: boolean;
  theme: ThemeChoice;
  /** The Zoom row's stepper (UX-07, v21_zoom); none without it. */
  zoom?: MenuItem["stepper"] | null;
  /** The account's own items before Sign out: the admin panel, the workspace. */
  more?: readonly MenuItem[];
  on: AccountActions;
};

const THEMES: readonly (readonly [string, ThemeChoice])[] = [["view.themeLight", "light"], ["view.themeDark", "dark"], ["view.themeSystem", "system"]];

/** One command of actions.json as the menu's item, doing `onPick` here. */
function item(id: string, platform: Platform, onPick: () => void, state?: Record<string, boolean>): MenuItem & { action: string } {
  const [made] = menuItems([id], { platform, state });
  return { ...made, onPick };
}

/** The avatar's menu, in the plan's order. */
export function accountMenuItems({ platform, photo, theme, zoom, more = [], on }: AccountMenu): MenuItem[] {
  const ticks = { themeLight: theme === "light", themeDark: theme === "dark", themeSystem: theme === "system" };
  const themes = THEMES.map(([id, choice]) => ({ ...item(id, platform, () => on.theme(choice), ticks), radio: true }));
  return [
    photo ? item("account.editProfile", platform, on.editProfile) : item("account.photo", platform, on.addPhoto),
    { ...item("account.theme", platform, () => undefined), items: themes },
    ...(zoom ? [{ ...item("account.zoom", platform, () => undefined), icon: Icons.ZoomIcon, stepper: zoom, onPick: undefined }] : []),
    { ...item("account.plan", platform, on.plan), separator: true },
    // The plan's words: "Settings" and "Help" (the menu bar's are "Settings…" and "EchoLedger help"), with their keys.
    { ...item("app.settings", platform, on.settings), label: t("Settings") },
    item("help.shortcuts", platform, on.shortcuts),
    { ...item("help.help", platform, on.help), label: t("Help") },
    ...more.map((m, i) => (i === 0 ? { ...m, separator: true } : m)),
    { ...item("account.signOut", platform, on.signOut), separator: true },
  ];
}

/**
 * The menu header's minutes, after the plan's name ("Free · 12 of 30 min used this month", as the web's account menu
 * says it); without a limit the month's minutes alone; none when the server did not say.
 */
export function planMinutes(used: number | null | undefined, limit: number | null | undefined): string | null {
  if (used == null) return null;
  const u = Math.round(used);
  return limit != null && limit > 0 ? t(":used of :limit min used this month", { used: u, limit: Math.round(limit) }) : tc(":used minutes used this month", u, { used: u });
}
