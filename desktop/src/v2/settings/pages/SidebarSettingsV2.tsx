// Settings › Appearance › Sidebar (contract 2.0.0-cg; the owner's spec 3): the sidebar's items in their order, each with
// a handle, Move up and Move down and a switch (shown or hidden); Record, Settings and the account locked; Show names
// under icons (off: icons only, a name on hover); Customize on the sidebar… for the rail's own Customize mode; Reset to
// default, asked first. Each change is one PUT and shows at once in the real rail (they share sidebarStore). Only while
// the person's own sidebar is on and the window has the rail.
import { useLayoutEffect, useRef, useState } from "react";
import { Button, Icon, Icons, ListRow, Toggle } from "../../components";
import { setting } from "../../../lib/settingsRegistry";
import { isLocked, middleItems, movedBy, movedTo, sameOrder, toggledHidden, withDrawnOrder } from "../../../lib/sidebar";
import { t } from "../../../i18n";
import { customizeSidebar, saveSidebar, useSidebar } from "../../shell/sidebarStore";
import { askResetSidebar, editName, movedWords, useListDrag } from "../../shell/SidebarCustomize";
import { entryName, type RailEntry } from "../../shell/NavRail";
import { Group, SwitchSetting } from "./rows";

/** The locked items' names and where they stay. */
const LOCKED_ROWS: readonly { id: string; name: () => string; where: () => string }[] = [
  { id: "record", name: () => t("Record"), where: () => t("Always first") },
];
const FOOT_ROWS: readonly { id: string; name: () => string; where: () => string }[] = [
  { id: "settings", name: () => t("Settings"), where: () => t("Always at the bottom") },
  { id: "account", name: () => t("Account"), where: () => t("Always at the bottom") },
];

export function SidebarSettingsV2() {
  const sidebar = useSidebar();
  const layout = sidebar.on ? sidebar.layout : null;
  const box = useRef<HTMLDivElement>(null);
  const [said, setSaid] = useState("");
  const focusAfter = useRef<string | null>(null);
  useLayoutEffect(() => {
    const at = focusAfter.current;
    focusAfter.current = null;
    if (at) box.current?.querySelector<HTMLElement>(`[data-entry="${at.split(":")[0]}"] [data-move="${at.split(":")[1]}"]`)?.focus();
  });
  const drawn = layout ? middleItems(layout, sidebar.items) : [];
  const order = (next: string[], id: string) => {
    if (!layout || sameOrder(next, drawn)) return;
    void saveSidebar({ order: withDrawnOrder(layout.order, next) });
    setSaid(movedWords(entryName(id as RailEntry), next.indexOf(id), next.length));
  };
  const { drag, bind, styleOf, lineTop } = useListDrag(box, drawn, (id, to) => order(movedTo(drawn, id, to), id), ".el-sidebar-list__grip");
  if (!layout) return null;
  const move = (id: string, by: number) => {
    const next = movedBy(drawn, id, by);
    // Focus stays on the same button of the row that moved; at an end it goes to the other one.
    const at = next.indexOf(id);
    focusAfter.current = `${id}:${(by < 0 && at === 0) || (by > 0 && at === next.length - 1) ? (by < 0 ? "down" : "up") : by < 0 ? "up" : "down"}`;
    order(next, id);
  };
  const toggle = (id: string, on: boolean) => {
    const hidden = toggledHidden(layout.hidden, id);
    if (on === !layout.hidden.includes(id)) return;
    void saveSidebar({ hidden });
    setSaid(on ? t(":name shown", { name: entryName(id as RailEntry) }) : t(":name hidden. It stays in More.", { name: entryName(id as RailEntry) }));
  };
  const reset = async () => {
    if (!(await askResetSidebar())) return;
    void saveSidebar({ reset: true });
    setSaid(t("The sidebar is back to the original order, with every item shown."));
  };
  const lockedRow = (row: { id: string; name: () => string; where: () => string }) => (
    <ListRow key={row.id} compact title={row.name()} meta={row.where()} leading={<span className="el-sidebar-list__lock" aria-hidden="true"><Icon icon={Icons.LockIcon} /></span>} />
  );
  return (
    <>
      <Group title={t("Sidebar")} part="sidebar"
        footer={<>
          {sidebar.error && <p className="el-field__error" role="alert">{sidebar.error}</p>}
          <p>{t("The same on this computer, your other computers and the web. Hidden items stay in More at the bottom of the sidebar, and their shortcuts still work.")}</p>
        </>}>
        {lockedRow(LOCKED_ROWS[0])}
        {/* The group's rows are a list (ul): the items that move are a list of their own inside one of its rows. */}
        <li className="el-sidebar-list__wrap">
        <div ref={box} className={`el-sidebar-list${drag ? " el-sidebar-list--dragging" : ""}`} role="list" aria-label={setting("appearance.sidebar_items").title}>
          {drawn.map((id, i) => {
            const off = layout.hidden.includes(id);
            const name = entryName(id as RailEntry);
            return (
              <div key={id} role="listitem" data-entry={id} aria-label={editName(name, off, i, drawn.length)}
                className={`el-sidebar-list__row${off ? " el-sidebar-list__row--off" : ""}${drag?.id === id ? " el-sidebar-list__row--lifted" : ""}`} style={styleOf(id, i)} {...bind(id)}>
                <span className="el-sidebar-list__grip" data-ptr="grab" aria-hidden="true" title={t("Drag to move")}><Icon icon={Icons.GripIcon} /></span>
                <span className="el-sidebar-list__name">{name}</span>
                <Button size="sm" variant="quiet" icon={Icons.ArrowUpIcon} data-move="up" aria-label={t("Move :name up", { name })} title={t("Move up")} disabled={i === 0} onClick={() => move(id, -1)} />
                <Button size="sm" variant="quiet" icon={Icons.ArrowDownIcon} data-move="down" aria-label={t("Move :name down", { name })} title={t("Move down")} disabled={i === drawn.length - 1}
                  onClick={() => move(id, 1)} />
                <Toggle label={t("Show :name", { name })} hideLabel checked={!off} disabled={isLocked(id)} onChange={(on) => toggle(id, on)} />
              </div>
            );
          })}
          {lineTop !== null && <span className="el-sidebar-list__drop" aria-hidden="true" style={{ insetBlockStart: `${lineTop}px` }} />}
        </div>
        </li>
        {FOOT_ROWS.map(lockedRow)}
      </Group>
      <Group>
        <SwitchSetting id="appearance.sidebar_names" on={layout.names} onChange={(on) => void saveSidebar({ names: on })} />
        <ListRow compact anchor="appearance.sidebar_customize" title={setting("appearance.sidebar_customize").title} meta={setting("appearance.sidebar_customize").description}
          control={<Button size="sm" onClick={() => customizeSidebar()}>{t("Customize")}</Button>} />
        <ListRow compact anchor="appearance.sidebar_reset" title={setting("appearance.sidebar_reset").title}
          meta={layout.is_default ? t("The sidebar is as it comes.") : setting("appearance.sidebar_reset").description}
          control={<Button size="sm" disabled={layout.is_default} onClick={() => void reset()}>{t("Reset sidebar to default")}</Button>} />
      </Group>
      <span className="el-visually-hidden" role="status" aria-live="polite">{said}</span>
    </>
  );
}
