// Settings › Transcription & language in the new look, with today's data and rules (AppSettings.tsx, Upgrade.tsx):
// the language recordings are transcribed in, the project whose names and terms help the transcript, and the person's
// own Groq key for a plan without included transcription (add, replace, remove after asking).
import { useEffect, useState, type FormEvent } from "react";
import { api, errorMessage, type Entitlements, type Settings, type TranscriptionLanguage } from "../../../lib/ipc";
import { isLocked, keyAfterMinutes, refreshEntitlements } from "../../../lib/entitlements";
import { confirmAction } from "../../../lib/confirm";
import { newRecordingsLine, useLinkQuestion } from "../../../lib/linkYes";
import { LANGUAGE_OPTIONS, languageLabel, menuLabel } from "../../../lib/languages";
import { GROQ_KEYS } from "../../../views/main/Upgrade";
import { Button, Card, Icons, ListRow, TextField } from "../../components";
import { Group, ResetDefaults, SectionTitle, SelectSetting, type Patch } from "./rows";
import { t, withParts } from "../../../i18n";

export function LanguagePageV2({ settings, patch }: { settings: Settings; patch: Patch }) {
  return (
    <>
      <Group footer={<p>{t("The language your recordings are transcribed in. Roman Urdu and English views are chosen on each recording.")}</p>}>
        <SelectSetting<"" | TranscriptionLanguage> id="transcription.language" value={(settings.transcriptionLanguage ?? "") as "" | TranscriptionLanguage}
          // In the window's language (FIX-09: classic's list is English, "Auto (English / Urdu / Arabic)" on an Urdu page).
          options={LANGUAGE_OPTIONS.map((o) => ({ value: (o.value ?? "") as "" | TranscriptionLanguage, label: o.more ? languageLabel(o.value) : menuLabel(o) }))} onChange={(v) => void patch({ transcriptionLanguage: v === "" ? null : v })} />
      </Group>
      <ResetDefaults page={t("Language")} what={t("New recordings go back to Auto. Transcripts you already have stay as they are.")} onReset={() => void patch({ transcriptionLanguage: null })} />
    </>
  );
}

export function WordsPageV2({ settings, patch }: { settings: Settings; patch: Patch }) {
  const [clients, setClients] = useState<{ id: string; name: string; link_yes?: boolean }[]>([]);
  const { ask, problem } = useLinkQuestion();
  useEffect(() => {
    api.clients().then((r) => setClients(r.data)).catch(() => undefined);
  }, []);
  return (
    <>
      {/* The second line: src-tauri/src/actions.rs, recording_project (calls, voice notes and Record now; an import asks for its
          own project). A project's share link opens them only after the yes (lib/linkYes.ts); a teammate gets what it held when it was
          sent. */}
      <Group footer={<>
        <p>{t("A project's names and terms help the transcript of recordings in that project.")}</p>
        <p>{t(newRecordingsLine(clients))}</p>
        {problem && <p className="el-row__error" role="alert">{problem}</p>}
      </>}>
        {/* "None" sends clientId: null (clears it); a missing key would keep the stored project. */}
        <SelectSetting id="words.project" value={settings.clientId ?? ""} options={[{ value: "", label: t("None") }, ...clients.map((c) => ({ value: c.id, label: c.name }))]}
          onChange={(v) => { void patch({ clientId: v || null }); void ask(v || null); }} />
      </Group>
      <ResetDefaults page={t("Custom words")} what={t("No project is chosen any more. The project and its words stay. New recordings no longer go into it just because it was chosen.")} onReset={() => void patch({ clientId: null })} />
    </>
  );
}

/** The person's own Groq key: Free transcribes with it once the month's minutes are used up (always on a plan without
 *  included transcription); a paid plan uses it only when chosen on a recording. */
export function KeyPageV2({ e }: { e: Entitlements }) {
  const key = e.transcription_key;
  const after = keyAfterMinutes(e);
  const [value, setValue] = useState("");
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  useEffect(() => {
    if (!saved) return;
    const timer = window.setTimeout(() => setSaved(false), 4000);
    return () => window.clearTimeout(timer);
  }, [saved]);
  const save = async (ev: FormEvent) => {
    ev.preventDefault();
    setBusy(true);
    setProblem(null);
    try {
      await api.setTranscriptionKey(value);
      setValue("");
      setSaved(true);
      await refreshEntitlements();
    } catch (err) {
      setProblem(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };
  const remove = async () => {
    if (!(await confirmAction({ title: t("Remove your Groq key?"), body: after !== null ? t("Once this month's minutes are used up, new recordings wait for the next month.") : t("New recordings won't be transcribed until you add a key or upgrade."), confirm: t("Remove"), tone: "danger" }))) return;
    setBusy(true);
    setProblem(null);
    try {
      await api.deleteTranscriptionKey();
      await refreshEntitlements();
    } catch (err) {
      setProblem(errorMessage(err));
    } finally {
      setBusy(false);
    }
  };
  const paid = !isLocked(e, "platform_transcription");
  return (
    <div className="el-settings-v2" data-testid="transcription-key">
      {key?.set ? (
        <Group footer={after !== null ? <p>{t("Used once this month's :minutes minutes are used up.", { minutes: after.toLocaleString("en-US") })}</p> : paid ? <p>{t("Your plan transcribes for you. Your own key is used only if you choose it on a recording.")}</p> : undefined}>
          <ListRow compact anchor="key.saved" icon={Icons.LockIcon} iconStyle="plain" title={t("Saved key")} value={t("Ending in :digits", { digits: key.last4 ?? "…" })}
            control={<Button size="sm" variant="danger" disabled={busy} onClick={() => void remove()}>{t("Remove key")}</Button>} />
        </Group>
      ) : after !== null ? (
        <p className="el-secondary">{t("Free includes :minutes transcription minutes a month. After that, your recordings are transcribed with your own free Groq key. It takes about 2 minutes to set up.", { minutes: after.toLocaleString("en-US") })}</p>
      ) : <p className="el-secondary">{t("On a plan without included transcription, transcripts use your own free Groq key. It takes about 2 minutes.")}</p>}
      <Card label={key?.set ? t("Replace the key") : t("Add your key")}>
        <div className="el-form">
          <SectionTitle className="el-body-strong">{key?.set ? t("Replace the key") : t("Add your key")}</SectionTitle>
          <ol className="el-steps-list" aria-label={t("Steps")}>
            <li className="el-steps-list__item">
              <span>{withParts(t("Open :site and sign in. It's free."), { site: <strong>{GROQ_KEYS}</strong> })}</span>
              <Button size="sm" onClick={() => void api.openGroqConsole().catch((err) => setProblem(errorMessage(err)))}>{t("Open :site", { site: GROQ_KEYS })}</Button>
            </li>
            <li className="el-steps-list__item"><span>{withParts(t("Choose :keys, then :create, and copy it."), { keys: <strong>{t("API Keys")}</strong>, create: <strong>{t("Create API key")}</strong> })}</span></li>
            <li className="el-steps-list__item"><span>{withParts(t("Paste it here and choose :save."), { save: <strong>{t("Save")}</strong> })}</span></li>
          </ol>
          <form className="el-key-paste" onSubmit={(ev) => void save(ev)}>
            <TextField label={t("Groq key")} type="password" autoComplete="off" spellCheck={false} placeholder={t("gsk_…")} dir="ltr" value={value} onChange={(ev) => setValue(ev.target.value)} />
            <Button type="submit" variant="primary" disabled={value.trim().length < 20} loading={busy} loadingLabel={t("Checking…")}>{t("Save")}</Button>
          </form>
          {problem && <p className="el-field__error" role="alert">{problem}</p>}
          {saved && <p className="el-secondary" role="status">{after !== null ? t("Key saved. It is used once this month's minutes are used up.") : t("Key saved. New recordings are transcribed with it.")}</p>}
        </div>
      </Card>
    </div>
  );
}
