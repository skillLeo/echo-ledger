// Settings › Call Assistant (V23-18, with ca_screen_help): screen help's switch (off by default, on this computer only,
// never the account's), what it looks at, and the apps it never captures (screen moments' own list, password managers
// by default). The first time the switch is turned on, the sheet's three lines; Not now leaves it off.
// V23-33 (with ca_phone_view): Show on my phone's Let my phone press Help me now, on by default; a phone that follows the
// call hears a change at once (the core sends the offer again).
import { useState } from "react";
import { api, type Settings } from "../../../lib/ipc";
import { setting, type SettingEntry } from "../../../lib/settingsRegistry";
import { t, tc } from "../../../i18n";
import { ScreenHelpSheet, introSeen, rememberIntro } from "../../assist/screenHelp/ScreenHelpSheet";
import { Group, LinkSetting, SelectSetting, SwitchSetting, type Patch, type Run } from "./rows";

export function AssistantPageV2({ settings, patch, run, onExcluded, available = () => true }: {
  settings: Settings;
  patch: Patch;
  run: Run;
  onExcluded: () => void;
  /** What the flags offer: screen help's group with ca_screen_help, the phone's with ca_phone_view. */
  available?: (entry: SettingEntry) => boolean;
}) {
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
      {available(setting("assistant.screen_help")) && (
        <Group title={t("Screen help")} footer={<p>{t("Only on this computer. Another computer starts with screen help off.")}</p>}>
          <SwitchSetting id="assistant.screen_help" on={on} onChange={change} />
          {on && (
            <>
              <SelectSetting<Settings["screenHelpTarget"]> id="assistant.screen_target" value={settings.screenHelpTarget} onChange={(v) => void patch({ screenHelpTarget: v })} />
              <LinkSetting id="assistant.excluded" value={tc(":count app|:count apps", apps.length)} onOpen={onExcluded} />
            </>
          )}
        </Group>
      )}
      {available(setting("assistant.phone_actions")) && (
        <Group title={t("Show on my phone")} footer={<p>{t("During a call, choose Show on my phone in the card's More menu.")}</p>}>
          <SwitchSetting id="assistant.phone_actions" on={settings.assistPhoneActions} onChange={(v) => void patch({ assistPhoneActions: v })} />
        </Group>
      )}
      <ScreenHelpSheet dialog open={sheet} onDone={(turnOn) => {
        setSheet(false);
        if (!turnOn) return;
        rememberIntro();
        save(true);
      }} />
    </div>
  );
}
