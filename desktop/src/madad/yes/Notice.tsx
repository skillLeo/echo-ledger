// The sentence for the others: in their language, what it means under it, and one press to copy it. The person sends it;
// nothing is sent from here.
import { useEffect, useState } from "react";
import { NOTICE_LANGUAGE_NAMES, NOTICE_LANGUAGES, noticeLanguage, type NoticeLanguage } from "../../v2/madad/noticeText";
import { langProps } from "../bidi";
import { menuProps } from "../frame/menuText";
import { Act } from "../pages/Act";
import { word, type WindowLang } from "../words";
import { noticeFor, type YesKind } from "./said";

export interface NoticeProps {
  lang: WindowLang;
  kind: YesKind;
  /** The language the other side speaks, when it is known. */
  theirLanguage?: string | null;
}

export function Notice({ lang, kind, theirLanguage }: NoticeProps) {
  const [their, setTheir] = useState<NoticeLanguage>(() => noticeLanguage(theirLanguage));
  const [copied, setCopied] = useState<"ok" | "failed" | null>(null);
  const choose = (next: NoticeLanguage) => { setTheir(next); setCopied(null); };
  // Their language became known: the sentence follows it.
  useEffect(() => choose(noticeLanguage(theirLanguage)), [theirLanguage]);
  const text = noticeFor(kind, their);
  const copy = async () => {
    try {
      await navigator.clipboard.writeText(text);
      setCopied("ok");
    } catch {
      setCopied("failed");
    }
  };
  return (
    <div className="mdy-notice" role="group" aria-label={word("yes.send", lang)}>
      {/* The answer to Copy takes the place of these words, so nothing under them moves. */}
      <p className="mdy-quiet" role="status">{word(copied === null ? "yes.send" : copied === "ok" ? "yes.copied" : "yes.copyFailed", lang)}</p>
      <p className="mdy-say" {...langProps(their)}>{text}</p>
      {their !== lang && <p className="mdy-meaning" {...langProps(lang)}>{noticeFor(kind, lang)}</p>}
      <div className="mdy-acts">
        <div className="mdy-languages" role="group" aria-label={word("yes.language", lang)}>
          {NOTICE_LANGUAGES.map((l) => <button key={l} type="button" {...menuProps(l)} aria-pressed={l === their} onClick={() => choose(l)}>{NOTICE_LANGUAGE_NAMES[l]}</button>)}
        </div>
        <Act look="tint" onPress={() => void copy()}>{word("yes.copy", lang)}</Act>
      </div>
    </div>
  );
}
