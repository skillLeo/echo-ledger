// Where a person checks whether a screen share shows this window. The check is a page of the app's settings that nothing in this window can
// open, so its place is said: by the names that stand there, in the language they stand there in, which need not be this window's.
import { useT } from "../../i18n";
import type { WindowLang } from "../words";
import type { PrivacyKind } from "./privacy";

/** The name of the button on that page. */
const NOW: Record<WindowLang, string> = { en: "Check now", ar: "تحقق الآن", ur: "ابھی جانچیں" };

/** `sign`: what the window's privacy sign says. Only where nothing was checked is there something to check. */
export function CheckPlace({ lang, sign }: { lang: WindowLang; sign: PrivacyKind }) {
  const { t, rtl } = useT();
  if (sign !== "not_checked") return null;
  const place = ["EchoLedger", t("Settings"), t("Screen-share privacy"), t("Check screen-share privacy")].join(" › ");
  return <p className="mdf-where">{NOW[lang]}: <bdi dir={rtl ? "rtl" : "ltr"}>{place}</bdi></p>;
}
