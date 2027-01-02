// What comes into a project by itself (docs/API.md "What comes into a project by itself", contract 2.0.0-dt): recordings that
// nobody put there by hand, such as all of this computer's when the project is chosen under Custom words. The project's share
// links show them only after its maker said yes. The server keeps that yes and counts what waits for it; here is the question.
import { useEffect, useRef, useState } from "react";
import { wordsIn, type Lang } from "../i18n";
import { confirmAction } from "./confirm";
import { api, errorMessage } from "./ipc";

export interface LinkYes {
  /** The yes is said. */
  yes: boolean;
  /** How many recordings wait for it, in the project and its folders: what its own link would open. */
  waits: number;
  /** One waits, or a caller, a rule or a request link may bring one. */
  asks: boolean;
  /** A share link of this very project is open now. One of a project above goes by that project's yes, not by this one. */
  isOpen: boolean;
}

/** What the server says of it now; null when nothing is to be asked: no connection, or a server from before the question. */
export async function readLinkYes(projectId: string): Promise<LinkYes | null> {
  const now = await api.projectMembers(projectId).catch(() => null);
  if (!now || typeof now.link_yes !== "boolean") return null;
  return { yes: now.link_yes, waits: now.link_waits ?? 0, asks: now.link_asks === true, isOpen: now.links.some((l) => !l.project) };
}

/** The one question, with how many are there already; true for a yes. `lang`: the classic design's pages are English. */
export function askLinkYes(waits: number, lang?: Lang): Promise<boolean> {
  const { t, tc } = wordsIn(lang);
  return confirmAction({
    title: t("Show recordings that come in by themselves?"),
    body: waits === 0 ? t("The project's share links then show every new one.")
      : tc("The project's share links then show every new one, and also the one that is there now.|The project's share links then show every new one, and also the :count that are there now.", waits),
    confirm: t("Show them"),
    cancel: t("Cancel"),
  });
}

/**
 * Custom words: `ask` once a project is chosen there. The choice is saved already and nothing waits for this: without a yes the
 * recordings go into the project all the same, and its links don't show them. `problem`: a yes that didn't get through.
 */
export function useLinkQuestion(lang?: Lang): { ask: (projectId: string | null) => Promise<void>; problem: string | null } {
  const [problem, setProblem] = useState<string | null>(null);
  const chosen = useRef<string | null>(null);
  useEffect(() => () => { chosen.current = null; }, []);
  const ask = async (projectId: string | null) => {
    chosen.current = projectId;
    setProblem(null);
    if (!projectId) return;
    const now = await readLinkYes(projectId);
    // Another one was chosen meanwhile, or the page is left.
    if (!now || now.yes || !now.isOpen || chosen.current !== projectId) return;
    if (!(await askLinkYes(now.waits, lang))) return;
    await api.updateClient(projectId, { link_yes: true }).catch((e) => setProblem(errorMessage(e)));
  };
  return { ask, problem };
}

/** Where new recordings go and who sees them there; a server from before the question shows them all. `projects` as listed. */
export function newRecordingsLine(projects: readonly { link_yes?: boolean }[]): string {
  return projects.some((p) => p.link_yes === undefined)
    ? "New recordings made on this computer go into the project you choose here, and whoever can open its share link can open them too."
    : "New recordings made on this computer go into the project you choose here. Its share links show them only if you say so.";
}
