// The "Record?" prompt's words and choices (pure; micChip.test.ts, CA-A6): an app using the microphone that EchoLedger
// doesn't record by itself, named as people know it. A browser names the site of its tab: a calling site by its product
// ("Google Meet is using your microphone"), any other by its host ("claude.ai"), with the browser under it ("in Google
// Chrome · Record this call?"); when the site can't be told, "A website in Google Chrome is using your microphone".
// Never a bundle id, a file name, a page's title or more of its address than the host. Its rules name what they keep:
// "Always record meet.google.com", "Never for WhatsApp".
import { t } from "../i18n";
import { appName } from "./appNames";
import { hasSourceLogo } from "../components/SourceLogos";
import type { AskAnswer, AskPayload } from "./ipc";

/** What the prompt draws at its start: the site's or app's own mark, a globe for a site, else a microphone. */
export type ChipIcon = { kind: "mark"; mark: string } | { kind: "site" } | { kind: "app" };

/** One of the prompt's buttons or menu items: its words and the answer it sends. */
export type ChipChoice = { label: string; answer: AskAnswer };

/** What the prompt offers: its buttons in order (the first is the main one: filled, and Enter), and its menu (⌄). */
export type ChipChoices = { buttons: ChipChoice[]; menu: ChipChoice[] };

/** Looks like a bundle id or a file name: never shown. */
const IDENTITY = /^[a-z][\w-]*(\.[\w-]+){2,}$|\.exe$/i;

/** The app as people know it: the core's name for it, else one from its identity (an older core), else none. */
export function chipApp(ask: Pick<AskPayload, "app" | "name">): string | null {
  const named = ask.app?.trim();
  if (named && !IDENTITY.test(named)) return named;
  const fromId = appName(ask.name ?? "");
  return fromId && fromId.toLowerCase() !== "a protected process" && !IDENTITY.test(fromId) ? fromId : null;
}

/** The site a browser's tab shows, as the prompt names it: a calling site's product, else its host; none when unknown. */
export function chipSite(ask: Pick<AskPayload, "browser" | "site" | "product">): string | null {
  if (!ask.browser) return null;
  return ask.product?.trim() || ask.site?.trim() || null;
}

/** What uses the microphone, as the title's subject: the site, else the app (none for a tab or an app nobody names). */
export function chipSubject(ask: AskPayload): string | null {
  return ask.browser ? chipSite(ask) : chipApp(ask);
}

/** What a rule keeps it by, in the menu: a site by its host ("meet.google.com"), an app by its name. */
function ruleSubject(ask: AskPayload): string | null {
  return ask.browser ? ask.site?.trim() || null : chipApp(ask);
}

/**
 * The title's line with its subject left as `:site` (the prompt draws it strong): "Google Meet is using your
 * microphone"; "A website in Google Chrome is using your microphone" when the tab's site can't be told; "An app is
 * using your microphone" when nothing names it.
 */
export function chipTitleLine(ask: AskPayload): { line: string; subject: string | null } {
  const subject = chipSubject(ask);
  if (subject) return { line: t(":site is using your microphone"), subject };
  if (ask.browser) {
    const browser = chipApp(ask);
    return { line: browser ? t("A website in :app is using your microphone", { app: browser }) : t("A website is using your microphone"), subject: null };
  }
  return { line: t("An app is using your microphone"), subject: null };
}

/** The title in words (a screen reader's, a tooltip's). */
export function chipTitle(ask: AskPayload): string {
  const { line, subject } = chipTitleLine(ask);
  return subject ? t(":site is using your microphone", { site: subject }) : line;
}

/** The prep armed for now, when the Assistant can start with it. */
function prepDue(ask: AskPayload): { id: string; title: string } | null {
  return ask.v2 && ask.assist && !ask.assessment && ask.prep?.title?.trim() ? ask.prep : null;
}

/**
 * The quieter line under the title: the prep that is ready ("Your prep “Kestrel Foods call” is ready."), else the
 * question, with the browser a named site is in ("in Google Chrome · Record this call?").
 */
export function chipSecondLine(ask: AskPayload): string | null {
  const prep = prepDue(ask);
  if (prep) return t("Your prep “:name” is ready.", { name: prep.title.trim() });
  const browser = ask.browser && chipSite(ask) ? chipApp(ask) : null;
  return browser ? t("in :app · Record this call?", { app: browser }) : t("Record this call?");
}

/**
 * What the prompt offers (CA-A6):
 * - a prep ready: [Start with Assistant] [Record] [Not now];
 * - an AI chat or voice site: [Never for claude.ai] first, then [Record] [Not now];
 * - otherwise [Record] [Record + Assistant] [Not now]; on a test or exam page never the Assistant;
 * and in ⌄ what isn't a button: Always record …, Never for …, Record + Assistant, Settings…. The Assistant only when it
 * can start; a rule only for a site that can be told or an app of its own.
 */
export function chipChoices(ask: AskPayload): ChipChoices {
  const subject = ruleSubject(ask);
  const record: ChipChoice = { label: t("chip_context.record"), answer: "record" };
  const notNow: ChipChoice = { label: t("Not now"), answer: "ignore" };
  const settings: ChipChoice = { label: t("Settings…"), answer: "settings" };
  // A test or exam page: recording only, never the Assistant (V23-13).
  const withAssistant: ChipChoice[] = ask.assist && !ask.assessment ? [{ label: t("Record + Assistant"), answer: "record_assist" }] : [];
  const always: ChipChoice[] = ask.canRule && subject ? [{ label: t("Always record :name", { name: subject }), answer: "always_record" }] : [];
  const never: ChipChoice[] = ask.canRule && subject ? [{ label: t("Never for :name", { name: subject }), answer: "never" }] : [];
  if (prepDue(ask)) {
    return { buttons: [{ label: t("Start with Assistant"), answer: "assist" }, record, notNow], menu: [...withAssistant, ...always, ...never, settings] };
  }
  if (ask.ai && !ask.assessment && never.length) {
    return { buttons: [never[0], record, notNow], menu: [...withAssistant, ...always, settings] };
  }
  return { buttons: [record, ...withAssistant, notNow], menu: [...always, ...never, settings] };
}

/** The prompt's mark: a site's or a known app's own logo, a globe for any other website, a microphone for an app. */
export function chipIcon(ask: AskPayload): ChipIcon {
  if (ask.mark && hasSourceLogo(ask.mark)) return { kind: "mark", mark: ask.mark };
  return ask.browser ? { kind: "site" } : { kind: "app" };
}

/** How long the prompt stays: the payload's `seconds`, else 12 in its second look and 8 in its first. */
export function chipSeconds(ask: Pick<AskPayload, "seconds" | "v2">): number {
  return Number.isFinite(ask.seconds) && ask.seconds > 0 ? ask.seconds : ask.v2 ? 12 : 8;
}

/** What Never for … is for: a browser's site, else the app. */
function neverName(ask: AskPayload): string {
  return (ask.browser ? ask.site?.trim() : null) || chipApp(ask) || chipSubject(ask) || "";
}

/** The line after Never for … (5 s, with Undo): "claude.ai won't be asked about again." */
export function neverLine(ask: AskPayload): string {
  return t(":name won't be asked about again.", { name: neverName(ask) });
}

/** Never for … couldn't be saved: the prompt says so before it goes. */
export function neverNotKeptLine(ask: AskPayload): string {
  return t("Couldn't save that. :name may be asked about again.", { name: neverName(ask) });
}
