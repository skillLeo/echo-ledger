// A request link's message page (contract 2.0.0-cc, flag request_messages): Message limit, Voice-note limit, Name
// required and Email required. The Request files sheet shows them for a new link; Message settings (Shared › Request
// links, a row's ⋮) changes them on a link already made, sending only what changed.
import { useId, useState } from "react";
import { api, errorMessage, type RequestLink } from "../../lib/ipc";
import { changedSettings, messageDraft, messageDraftErrors, messageSettings, type MessageSettingsDraft } from "../../lib/sharing";
import { NO_TARGET, type Notify } from "../../lib/notice";
import { FSI, PDI, isRtl, useT } from "../../i18n";
import { Banner, Button, Checkbox, Dialog, Icons, TextField } from "../components";

export function RequestMessageFields({ draft, onChange, disabled, titled = true }: {
  draft: MessageSettingsDraft;
  onChange: (next: MessageSettingsDraft) => void;
  disabled?: boolean;
  /** The group's own heading; left out where the dialog's title already says it (Message settings). */
  titled?: boolean;
}) {
  const { t } = useT();
  const heading = useId();
  const errors = messageDraftErrors(draft);
  const set = (patch: Partial<MessageSettingsDraft>) => onChange({ ...draft, ...patch });
  return (
    <section className="el-group" aria-labelledby={titled ? heading : undefined} aria-label={titled ? undefined : t("Message page")}>
      {titled && <h3 id={heading} className="el-caption el-body-strong el-group__title">{t("Message page")}</h3>}
      <div className="el-form__row">
        <TextField label={t("Message limit")} hint={t("characters, 1,000 to 50,000")} type="number" inputMode="numeric" min={1000} max={50000} step={1000}
          value={draft.chars} disabled={disabled} onChange={(e) => set({ chars: e.target.value })}
          error={errors.chars ? t("Choose from 1,000 to 50,000 characters.") : undefined} />
        <TextField label={t("Voice-note limit")} hint={t("minutes, 1 to 60")} type="number" inputMode="numeric" min={1} max={60}
          value={draft.minutes} disabled={disabled} onChange={(e) => set({ minutes: e.target.value })}
          error={errors.minutes ? t("Choose from 1 to 60 minutes.") : undefined} />
      </div>
      <Checkbox label={t("Name required")} hint={t("People give their name before they send.")} checked={draft.nameRequired} disabled={disabled}
        onChange={(e) => set({ nameRequired: e.target.checked })} />
      <Checkbox label={t("Email required")} hint={t("People give an email address before they send.")} checked={draft.emailRequired} disabled={disabled}
        onChange={(e) => set({ emailRequired: e.target.checked })} />
    </section>
  );
}

/** Message settings for a link already made: the same fields, Save sends only what changed. */
export function RequestMessageSettings({ link, notify, onSaved, onClose }: {
  link: RequestLink;
  notify: Notify;
  /** The link as the server now has it. */
  onSaved: (link: RequestLink) => void;
  onClose: () => void;
}) {
  const { t } = useT();
  const [draft, setDraft] = useState(() => messageDraft(link));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  // The link's title keeps its own direction (an isolate), and in Urdu the line still starts at the dialog's start edge
  // under its title: the RLM says so to lineDir, which reads an all-English line left to right otherwise.
  const title = link.title || t("Request link");
  const named = isRtl() ? `\u200F${FSI}${title}${PDI}` : title;
  const next = messageSettings(draft);
  const changes = next ? changedSettings(link, next) : {};
  const save = async () => {
    if (Object.keys(changes).length === 0) return onClose();
    setBusy(true);
    setError(null);
    try {
      const { data } = await api.updateRequestLink(link.id, changes);
      notify(t("Message settings saved"), false, NO_TARGET);
      onSaved(data);
      onClose();
    } catch (e) {
      setError(errorMessage(e));
      setBusy(false);
    }
  };
  return (
    <Dialog open title={t("Message settings")} description={named} onClose={() => { if (!busy) onClose(); }}
      actions={<>
        <Button disabled={busy} onClick={onClose}>{t("Cancel")}</Button>
        <Button variant="primary" disabled={!next || Object.keys(changes).length === 0} loading={busy} loadingLabel={t("Saving…")} onClick={() => void save()}>{t("Save")}</Button>
      </>}>
      <div className="el-form el-form--flush">
        <RequestMessageFields draft={draft} onChange={setDraft} disabled={busy} titled={false} />
        {error && <Banner tone="danger" icon={Icons.ErrorIcon}>{error}</Banner>}
      </div>
    </Dialog>
  );
}
