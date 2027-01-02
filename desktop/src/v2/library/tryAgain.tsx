// Try again on the row of a recording whose transcription failed, as its own page has it: in the same language as before,
// and only where a second try can help. One press is one try; the row says the rest, as the core reads the list again once
// the server has taken it.
import { useRef, useState, type ReactNode } from "react";
import { api, errorMessage, type LibraryItem, type TranscriptionLanguage } from "../../lib/ipc";
import { canTryAgain } from "../../lib/languages";
import { rowState } from "./model";
import { sayProblem, type Say } from "./organise";
import { TryAgain } from "./WayRow";

/** What a list's row has for a recording that failed: its Try again, or nothing where that can't help. */
export function useTranscribeAgain(say: Say): (item: LibraryItem) => ReactNode {
  const asked = useRef(new Set<string>());
  const [, draw] = useState(0);
  const again = async (item: LibraryItem) => {
    asked.current.add(item.id);
    draw((n) => n + 1);
    try {
      await api.retranscribe(item.id, (item.language ?? null) as TranscriptionLanguage | null);
    } catch (e) {
      sayProblem(say, errorMessage(e));
    } finally {
      asked.current.delete(item.id);
      draw((n) => n + 1);
    }
  };
  return (item) => rowState(item)?.tone === "danger" && canTryAgain(item.transcript?.final_error_code)
    && <TryAgain busy={asked.current.has(item.id)} onClick={() => void again(item)} />;
}
