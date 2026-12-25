// The neutral tag of a paid feature the plan leaves out ("Pro"), the locked chip that carries it, and the words for a
// recording the Free plan's missing key left untranscribed. Apart from Upgrade.tsx (which gives them on), so a page that
// shows a tag reaches neither the upgrade flow nor Settings › Transcription key: a recording's own window
// (views/recording) may call only its page's commands (tests/window_commands.rs).
import { featureWords, isLocked, lowestPlan, openUpgradeSheet, planName, useEntitlements } from "../../lib/entitlements";
import type { OfferedPlan } from "../../lib/ipc";
import { useLanguage, wordsIn, type Lang } from "../../i18n";

/** The tag's word: the plan's name as it is ("Pro", Latin in every language), or "Paid" in `lang` when the answer names none. */
export const tagWord = (plan: OfferedPlan | null, lang?: Lang): string => (plan ? planName(plan) : wordsIn(lang).t("plan_context.paid"));

/**
 * The neutral tag for a paid feature the plan leaves out ("Pro"); a click opens the upgrade flow (or the open request).
 * Its words (the feature's name, "Live Translate, in Pro", "Paid") are in `lang`, the window's by default (the new
 * design: Live, a project's page, Settings); classic's screens pass "en". The plan's name stays as it is.
 */
export function PlanBadge({ feature, onOpen, lang }: { feature: string; onOpen?: (feature: string) => void; lang?: Lang }) {
  useLanguage();
  const e = useEntitlements();
  if (!isLocked(e, feature)) return null;
  const { t } = wordsIn(lang);
  const plan = lowestPlan(e, feature);
  const { name } = featureWords(e, feature, lang);
  const open = (ev: React.MouseEvent) => {
    ev.preventDefault();
    ev.stopPropagation();
    (onOpen ?? openForFeature)(feature);
  };
  const label = plan ? t(":title, in :plan", { title: name, plan: planName(plan) }) : t(":title, in a paid plan", { title: name });
  const title = plan ? t(":feature is in :plan", { feature: name, plan: planName(plan) }) : t(":feature is in a paid plan", { feature: name });
  return (
    <button type="button" className="plan-badge" onClick={open} aria-label={label} title={title}>
      {tagWord(plan, lang)}
    </button>
  );
}

/** The flow for a locked feature: its plan preselected, or the open request when there is one. */
export function openForFeature(feature: string): void {
  openUpgradeSheet(feature);
}

/**
 * A locked feature's name with its tag, where the feature would be (the transcript's Show as views, say). The caller
 * gives the name in its words; the tag is in `lang` as PlanBadge (classic's pass "en").
 */
export function LockedChip({ feature, label, lang }: { feature: string; label: string; lang?: Lang }) {
  const e = useEntitlements();
  if (!isLocked(e, feature)) return null;
  return <span className="locked-chip small muted" data-testid={`locked-${feature}`}><span>{label}</span><PlanBadge feature={feature} lang={lang} /></span>;
}

/** A recording whose transcript failed because there is no key yet (`needs_transcription_key`), in the window's language
 * (or English with `lang` "en"). */
export function needsKeyText(lang?: Lang): string {
  return wordsIn(lang).t("This recording wasn't transcribed. Add your Groq key in Settings › Transcription key.");
}
/** The same in English, for classic's recording view. */
export const NEEDS_KEY_TEXT = needsKeyText("en");
