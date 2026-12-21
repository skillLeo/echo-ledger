// Settings › Call Assistant (V23-18, with ca_screen_help): screen help's switch (off by default, on this computer only,
// never the account's), what it looks at, and the apps it never captures (screen moments' own list, password managers
// by default). The first time the switch is turned on, the sheet's three lines; Not now leaves it off.
import { useState } from "react";
import { api, type Settings } from "../../../lib/ipc";
import { t, tc } from "../../../i18n";
import { ScreenHelpSheet, introSeen, rememberIntro } from "../../assist/screenHelp/ScreenHelpSheet";
import { Group, LinkSetting, SelectSetting, SwitchSetting, type Patch, type Run } from "./rows";

export function AssistantPageV2({ settings, patch, run, onExcluded }: { settings: Settings; patch: Patch; run: Run; onExcluded: () => void }) {
  const [on, setOn] = useState(settings.assistScreenHelp);
  const [sheet, setSheet] = useState(false);
  const save = (next: boolean) => {
    void run(() => api.screenHelpDefaultSet(next)).then((saved) => {
      if (typeof saved === "boolean") setOn(saved);
    });
  };
  const change = (next: boolean) => {
    if (next && !introSeen()) setSheet(true);
    else save(next);
  };
  const apps = settings.screenExcludedApps;
  return (
    <div className="el-settings-v2" data-testid="assistant-settings">
      <Group title={t("Screen help")} footer={<p>{t("Only on this computer. Another computer starts with screen help off.")}</p>}>
        <SwitchSetting id="assistant.screen_help" on={on} onChange={change} />
        {on && (
          <>
            <SelectSetting<Settings["screenHelpTarget"]> id="assistant.screen_target" value={settings.screenHelpTarget} onChange={(v) => void patch({ screenHelpTarget: v })} />
            <LinkSetting id="assistant.excluded" value={tc(":count app|:count apps", apps.length)} onOpen={onExcluded} />
          </>
        )}
      </Group>
      <ScreenHelpSheet dialog open={sheet} onDone={(turnOn) => {
        setSheet(false);
        if (!turnOn) return;
        rememberIntro();
        save(true);
      }} />
    </div>
  );
}
