// "Who is this call with?": the person or project whose file is read during the call. It can be changed at any time. The search keeps the
// focus; the arrow keys move along the people found and Enter picks, as in every list with a search.
import { useId, useRef, useState, type KeyboardEvent } from "react";
import { FrameIcon } from "../frame/icons";
import { word, type WindowLang, type WordKey } from "../words";
import { Act } from "./Act";
import type { Person } from "./data";
import { Words } from "./Words";

export interface FilePickerProps {
  lang: WindowLang;
  assistant: string;
  /** Null: the list is on its way. */
  people: Person[] | null;
  /** The one of this call; null for none. */
  picked: string | null;
  onPick: (id: string | null) => void;
  /** With what was typed. It fails with the code `validation_failed` when there is one with this name already. Null while nobody can be added
   *  from here. */
  onAdd: ((name: string) => unknown) | null;
  /** The list did not come, or the choice did not arrive. */
  failed?: "list" | "pick" | null;
  /** Asks for the list again. */
  onAgain?: () => void;
}

/** The longest name the server takes. */
const LONGEST = 120;

/** Small letters, without the marks and letter forms people leave out when they type. */
export const plain = (text: string) => text.normalize("NFKD").replace(/[\u0300-\u036f\u064b-\u0655\u0670\u0640]/g, "").replace(/ٱ/g, "ا").replace(/ى|ی/g, "ي").replace(/ک/g, "ك").replace(/[ةہھ]/g, "ه").toLowerCase();

export function FilePicker({ lang, assistant, people, picked, onPick, onAdd, failed = null, onAgain }: FilePickerProps) {
  const id = useId();
  const [typed, setTyped] = useState("");
  const [at, setAt] = useState<number | null>(null);
  const [adds, setAdds] = useState<"no" | "name" | "going" | "taken" | "failed">("no");
  const search = useRef<HTMLInputElement>(null);
  const w = (key: WordKey, fill?: Record<string, string>) => word(key, lang, fill);
  const words = plain(typed).split(/\s+/).filter(Boolean);
  const found = (people ?? []).filter((p) => words.every((part) => plain(`${p.name} ${p.about ?? ""}`).includes(part)));
  const now = at !== null && at < found.length ? at : null;
  const key = (e: KeyboardEvent) => {
    if (e.key === "Enter" && now !== null) onPick(found[now].id);
    else if (e.key === "ArrowDown") setAt(found.length ? ((now ?? -1) + 1) % found.length : null);
    else if (e.key === "ArrowUp") setAt(found.length ? ((now ?? 0) - 1 + found.length) % found.length : null);
    else return;
    e.preventDefault();
  };
  const name = typed.trim();
  const isThere = (people ?? []).some((p) => plain(p.name) === plain(name));
  const add = async () => {
    // Whoever has to type again is where that is done.
    const back = (to: "name" | "taken") => { setAdds(to); search.current?.focus(); };
    if (!name) return back("name");
    if (isThere) return back("taken");
    setAdds("going");
    try {
      await onAdd?.(name);
      setAdds("no");
    } catch (error) {
      if ((error as { code?: unknown } | null)?.code === "validation_failed") back("taken"); else setAdds("failed");
    }
  };
  const says = adds === "name" ? w("pick.typeName") : adds === "taken" ? w("pick.taken", { name }) : adds === "failed" && failed !== "pick" ? w("after.notSaved") : null;
  return (
    <div className="mdp-pick">
      <h2 className="mdp-big-title">{w("L.pickT")}</h2>
      <p className="mdp-quiet">{w("L.pickS", { assistant })}</p>
      <input ref={search} type="search" maxLength={LONGEST} className="mdp-search" role="combobox" dir={typed ? "auto" : undefined} autoFocus autoComplete="off" aria-label={w("L.search")} placeholder={w("L.search")} aria-expanded={found.length > 0} aria-controls={`${id}-list`} aria-autocomplete="list"
        aria-activedescendant={now === null ? undefined : `${id}-${now}`} value={typed} onChange={(e) => { setTyped(e.target.value); setAdds("no"); setAt(e.target.value.trim() ? 0 : null); }} onKeyDown={key} />
      <div id={`${id}-list`} className="mdp-people" role="listbox" aria-label={w("L.pickT")}>
        {found.map((p, n) => (
          <div key={p.id} id={`${id}-${n}`} role="option" className="mdp-person" aria-selected={p.id === picked} data-at={n === now || undefined} ref={n === now ? (el) => el?.scrollIntoView?.({ block: "nearest" }) : undefined} onClick={() => onPick(p.id)}>
            <span className="mdp-person-icon" aria-hidden="true"><FrameIcon name={p.kind === "team" ? "team" : "folder"} /></span>
            <span className="mdp-words"><strong><bdi>{p.name}</bdi></strong>{p.about && <span className="mdp-quiet"><Words lang={lang}>{p.about}</Words></span>}</span>
            {p.id === picked && <FrameIcon name="check" />}
          </div>
        ))}
      </div>
      {failed === "pick" && <p className="mdp-help" role="alert">{w("after.notSaved")}</p>}
      {says && <p className="mdp-help" role="alert">{says}</p>}
      {!people && (failed === "list" ? <div className="mdp-pick-failed"><p className="mdp-help" role="alert">{w("pick.failed")}</p><Act look="outlined" onPress={() => onAgain?.()}>{w("pick.again")}</Act></div>
        : <p className="mdp-quiet" role="status">{w("pick.loading")}</p>)}
      {people && found.length === 0 && <p className="mdp-quiet" role="status">{name ? w("pick.nobody", { name }) : w("pick.empty", { assistant })}</p>}
      <div className="mdp-pick-acts">
        <Act look="tint" busy={adds === "going"} reason={onAdd ? null : w("after.notYet")} onPress={() => { if (adds !== "going") void add(); }}>{name && !isThere ? w("pick.add", { name }) : w("L.newFile")}</Act>
        <Act look="outlined" pressed={picked === null} onPress={() => onPick(null)}>{w("L.noFile")}</Act>
      </div>
    </div>
  );
}
