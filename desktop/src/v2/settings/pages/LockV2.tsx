// Settings › App lock in the new look, with today's data and rules (SecuritySettings.tsx): the lock, when it locks,
// the PIN (set or change, typed twice) and Lock now. Recording keeps running while the app is locked. While the lock is on,
// turning it off and a new PIN need the PIN of now, or the computer's own check.
import { useEffect, useState } from "react";
import { api, type AppStatus, type LockAfterMinutes, type LockStatus, type Settings } from "../../../lib/ipc";
import { setting } from "../../../lib/settingsRegistry";
import { lockProblem, SYSTEM_LABEL, SYSTEM_NAME, systemUnlockName } from "../../../views/main/LockScreen";
import { Button, Dialog, ListRow, TextField } from "../../components";
import { Group, ResetDefaults, SelectSetting, SwitchSetting, type Patch, type Run } from "./rows";
import { t } from "../../../i18n";

export function LockPageV2({ settings, patch, run, platform }: { settings: Settings; patch: Patch; run: Run; platform: AppStatus["platform"] }) {
  const [lock, setLock] = useState<LockStatus | null>(null);
  const [pinOpen, setPinOpen] = useState(false);
  const [offOpen, setOffOpen] = useState(false);
  useEffect(() => {
    api.lockStatus().then(setLock).catch(() => undefined);
  }, []);
  const isOn = lock?.enabled ?? settings.appLock;
  const turn = (on: boolean) => patch({ appLock: on }).then(async (ok) => { if (ok) setLock(await api.lockStatus()); });
  const method = lock?.osMethod ? SYSTEM_NAME[lock.osMethod] : null;
  // The PIN's line names this computer's own unlock even while it is off (Windows Hello not set up), never the other's.
  const unlock = systemUnlockName(lock?.osMethod, platform);
  const footer = [
    method ? t(":method or your PIN unlocks it. Recording keeps running while it's locked.", { method }) : t("Your PIN unlocks it. Recording keeps running while it's locked."),
    lock && !lock.hasPin
      ? unlock ? t("Set a PIN first. It unlocks the app whenever :method isn't available.", { method: unlock }) : t("Set a PIN first. It unlocks the app.")
      : null,
  ].filter(Boolean) as string[];
  return (
    <>
      <Group footer={<>{footer.map((l) => <p key={l}>{l}</p>)}</>}>
        <SwitchSetting id="lock.enabled" on={settings.appLock} onChange={(v) => (v || !isOn ? void turn(v) : setOffOpen(true))} />
        <SelectSetting id="lock.after" value={String(settings.lockAfterMinutes)} disabled={!settings.appLock}
          onChange={(v) => void patch({ lockAfterMinutes: Number(v) as LockAfterMinutes })} />
        <ListRow compact anchor="lock.pin" title={setting("lock.pin").title} value={lock?.hasPin ? t("Set") : t("Not set")} chevron onClick={() => setPinOpen(true)} />
        <ListRow compact anchor="lock.now" title={setting("lock.now").title} disabled={!settings.appLock} onClick={() => void run(() => api.lockNow())} />
      </Group>
      <ResetDefaults page={t("App lock")} what={t("“Lock after” goes back to 5 minutes. The lock itself and your PIN stay as they are.")}
        onReset={() => void patch({ lockAfterMinutes: 5 as LockAfterMinutes })} />
      {pinOpen && lock && <PinDialogV2 hasPin={lock.hasPin} asks={isOn && lock.hasPin} method={lock.osMethod} run={run} onSaved={setLock} onClose={() => setPinOpen(false)} />}
      {offOpen && <TurnOffDialog method={lock?.osMethod ?? null} onProven={() => { setOffOpen(false); void turn(false); }} onClose={() => setOffOpen(false)} />}
    </>
  );
}

const digits = (v: string) => v.replace(/\D/g, "").slice(0, 12);

/** Before the lock goes off: the PIN, or the computer's own check. */
function TurnOffDialog({ method, onProven, onClose }: { method: LockStatus["osMethod"]; onProven: () => void; onClose: () => void }) {
  const [pin, setPin] = useState("");
  const [why, setWhy] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const prove = async (given: string | null) => {
    setBusy(true);
    const problem = await lockProblem(given);
    setBusy(false);
    if (!problem) return onProven();
    setWhy(problem);
    setPin("");
  };
  return (
    <Dialog open title={t("Turn off App lock")} onClose={onClose}>
      <form className="el-form el-form--flush" onSubmit={(e) => { e.preventDefault(); if (pin.length >= 4) void prove(pin); }}>
        <TextField label={t("PIN")} type="password" inputMode="numeric" autoComplete="off" value={pin} onChange={(e) => setPin(digits(e.target.value))} error={why ?? undefined} />
        <div className="el-dialog__actions el-dialog__actions--inline">
          <Button onClick={onClose}>{t("Cancel")}</Button>
          {method && <Button disabled={busy} onClick={() => void prove(null)}>{t(SYSTEM_LABEL[method])}</Button>}
          <Button type="submit" variant="primary" disabled={busy || pin.length < 4}>{t("Turn off")}</Button>
        </div>
      </form>
    </Dialog>
  );
}

/** Set or change the PIN: 4 to 12 digits, typed twice. `asks`: the PIN of now comes first, or the computer's own check. */
function PinDialogV2({ hasPin, asks, method, run, onSaved, onClose }: { hasPin: boolean; asks: boolean; method: LockStatus["osMethod"]; run: Run; onSaved: (s: LockStatus) => void; onClose: () => void }) {
  const [now, setNow] = useState("");
  const [proven, setProven] = useState(!asks);
  const [why, setWhy] = useState<string | null>(null);
  const [pin, setPin] = useState("");
  const [again, setAgain] = useState("");
  const mismatch = again.length > 0 && pin !== again;
  const ready = pin.length >= 4 && pin === again && (proven || now.length >= 4);
  const prove = async (given: string | null) => {
    const problem = await lockProblem(given);
    setWhy(problem);
    setProven(!problem);
    return !problem;
  };
  const save = async () => {
    if (!proven && !(await prove(now))) return;
    const next = await run(() => api.setLockPin(pin), hasPin ? t("PIN changed") : t("PIN set"));
    if (next) {
      onSaved(next);
      onClose();
    } else {
      // One proof is one try, and it counts for two minutes.
      setProven(!asks);
    }
  };
  const title = hasPin ? t("Change PIN") : t("Set PIN");
  return (
    <Dialog open title={title} onClose={onClose}>
      <form className="el-form el-form--flush" onSubmit={(e) => { e.preventDefault(); if (ready) void save(); }}>
        {!proven && (
          <>
            <TextField label={t("Current PIN")} type="password" inputMode="numeric" autoComplete="off" value={now} onChange={(e) => setNow(digits(e.target.value))} error={why ?? undefined} />
            {method && <Button size="sm" onClick={() => void prove(null)}>{t(SYSTEM_LABEL[method])}</Button>}
          </>
        )}
        <TextField label={t("PIN (4–12 digits)")} type="password" inputMode="numeric" autoComplete="new-password" value={pin} onChange={(e) => setPin(digits(e.target.value))} />
        <TextField label={t("Repeat the PIN")} type="password" inputMode="numeric" autoComplete="new-password" value={again} onChange={(e) => setAgain(digits(e.target.value))}
          error={mismatch ? t("The PINs differ.") : undefined} />
        <div className="el-dialog__actions el-dialog__actions--inline">
          <Button onClick={onClose}>{t("Cancel")}</Button>
          <Button type="submit" variant="primary" disabled={!ready}>{title}</Button>
        </div>
      </form>
    </Dialog>
  );
}
