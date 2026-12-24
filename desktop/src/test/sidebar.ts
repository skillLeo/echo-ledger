// The server's sidebar answer for tests (contract 2.0.0-cg, `GET /api/settings/sidebar`): the default layout, changed by `over`.
import type { SidebarLayout } from "../lib/sidebar";

export const SIDEBAR_DEFAULT_ORDER = ["record", "library", "projects", "live", "coach", "ask", "activity", "help", "settings", "account"];

export function sidebarAnswer(over: Partial<SidebarLayout> = {}): SidebarLayout {
  return {
    order: SIDEBAR_DEFAULT_ORDER, hidden: [], names: true, seen: SIDEBAR_DEFAULT_ORDER, new: [], phone_tabs: ["library", "projects", "live", "ask"], is_default: true,
    version: 0, updated_at: null, default: { order: SIDEBAR_DEFAULT_ORDER, hidden: [], names: true, phone_tabs: ["library", "projects", "live", "ask"] }, ...over,
  };
}
