// The recording notice, ready to copy into the chat before a call (Madad, MM-17): the sentence in the other person's
// language (English while it is not known), a choice of Arabic, Urdu or English, and one tap to copy it. The person
// sends it; nothing is sent from here.
import { useEffect, useState } from "react";
import { useT } from "../../i18n";
import { Button, Icons, Segmented } from "../components";
import { NOTICE_LANGUAGES, NOTICE_LANGUAGE_NAMES, RECORDING_NOTICE, noticeLanguage, noticeWord, type NoticeLanguage } from "./noticeText";

/** A line of the notice in its own language and direction, whatever the app's language. */
function own(lang: NoticeLanguage) {
  return { lang, dir: lang === "en" ? ("ltr" as const) : ("rtl" as const) };
}

export function RecordingNotice({ theirLanguage }: { theirLanguage?: string | null }) {
  const { t, lang: app } = useT();
  const [lang, setLang] = useState<NoticeLanguage>(() => noticeLanguage(theirLanguage));
  const [copied, setCopied] = useState<"ok" | "failed" | null>(null);
  // Their language became known (or changed): the notice follows it.
  useEffect(() => setLang(noticeLanguage(theirLanguage)), [theirLanguage]);

  const choose = (next: NoticeLanguage) => {
    setLang(next);
    setCopied(null);
  };
  const copy = async () => {
    try {
      if (!navigator.clipboard) throw new Error("no clipboard");
      await navigator.clipboard.writeText(RECORDING_NOTICE[lang]);
      setCopied("ok");
    } catch {
      setCopied("failed");
    }
  };

  return (
    <div className="el-consent el-notice" role="group" aria-label={noticeWord("Send this before the call", app)}>
      <span className="el-caption el-body-strong">{noticeWord("Send this before the call", app)}</span>
      <p {...own(lang)}>{RECORDING_NOTICE[lang]}</p>
      {/* What it says, for a person who does not read their language. */}
      {lang !== "en" && <p className="el-caption" {...own("en")}>{RECORDING_NOTICE.en}</p>}
      <div className="el-notice__actions">
        <Segmented label={noticeWord("Their language", app)} value={lang} onChange={choose}
          options={NOTICE_LANGUAGES.map((value) => ({ value, label: NOTICE_LANGUAGE_NAMES[value], lang: value }))} />
        <Button size="sm" variant="quiet" icon={Icons.CopyIcon} onClick={() => void copy()}>{t("Copy")}</Button>
      </div>
      <span className="el-caption" role="status" aria-live="polite">
        {copied === "ok" ? noticeWord("Copied. Paste it into your chat with them.", app) : copied === "failed" ? noticeWord("Couldn't copy. Select the text and copy it.", app) : ""}
      </span>
    </div>
  );
}
