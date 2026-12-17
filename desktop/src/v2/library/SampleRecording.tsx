// The sample recording (PR-H06): a short made-up call, to see what EchoLedger gives after each call (its summary, what
// each person said they would do, and the transcript) before recording one. It lives only here: never in the library,
// search or the server. In the window's language.
import { Dialog, Icon, Icons } from "../components";
import { t } from "../../i18n";

const SUMMARY = "Ayesha and Bilal agreed that the shop's new website goes live on 15 January. Bilal sends the product photos by Friday; Ayesha shares the price list on Monday.";
const ACTIONS = [
  "Bilal: send the product photos by Friday",
  "Ayesha: share the price list on Monday",
  "Both: check the website together on 14 January",
];
const LINES: readonly { who: "me" | "bilal"; at: string; text: string }[] = [
  { who: "me", at: "0:00", text: "Bilal, thanks for calling. Shall we fix the date for the website?" },
  { who: "bilal", at: "0:06", text: "Yes. Can it go live on 15 January?" },
  { who: "me", at: "0:11", text: "That works if I have the product photos by Friday." },
  { who: "bilal", at: "0:17", text: "I'll send them by Friday, no problem." },
  { who: "me", at: "0:22", text: "Great. I'll share the price list on Monday, and we check it together on the 14th." },
];

export function SampleRecording({ open, onClose }: { open: boolean; onClose: () => void }) {
  return (
    <Dialog open={open} onClose={onClose} title={t("Sample recording")}
      description={t("A made-up call, to show what you get after each call. It isn't in your library.")}>
      <div className="el-sample" data-testid="sample-recording">
        <p className="el-sample__meta el-caption el-secondary">
          <Icon icon={Icons.PhoneIcon} size="sm" />
          <span dir="auto">{t("WhatsApp call with Bilal · 4 min")}</span>
        </p>
        <section className="el-sample__part" aria-labelledby="el-sample-summary">
          <h3 className="el-body-strong" id="el-sample-summary">{t("Summary")}</h3>
          <p className="el-body" dir="auto">{t(SUMMARY)}</p>
        </section>
        <section className="el-sample__part" aria-labelledby="el-sample-actions">
          <h3 className="el-body-strong" id="el-sample-actions">{t("Action items")}</h3>
          <ul className="el-sample__actions">
            {ACTIONS.map((a) => (
              <li key={a}><Icon icon={Icons.CheckIcon} size="sm" /><span dir="auto">{t(a)}</span></li>
            ))}
          </ul>
        </section>
        <section className="el-sample__part" aria-labelledby="el-sample-transcript">
          <h3 className="el-body-strong" id="el-sample-transcript">{t("Transcript")}</h3>
          <ol className="el-sample__lines">
            {LINES.map((line) => (
              <li key={line.at} className={`el-sample__line el-sample__line--${line.who}`}>
                <span className="el-sample__who el-caption el-body-strong">{line.who === "me" ? t("Me") : t("Bilal")}</span>
                <span className="el-sample__at el-caption el-secondary el-ltr">{line.at}</span>
                <span className="el-sample__text el-body" dir="auto">{t(line.text)}</span>
              </li>
            ))}
          </ol>
        </section>
      </div>
    </Dialog>
  );
}
