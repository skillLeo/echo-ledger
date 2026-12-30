// The tab File: what is read for this call and in which order, and what is known about the person or project, each value with where it
// is from.
import { Said, type Digits } from "../cards/Said";
import { FrameIcon } from "../frame/icons";
import { menuProps } from "../frame/menuText";
import type { PrivacyKind } from "../frame/privacy";
import { Act } from "../pages/Act";
import type { Fact } from "../pages/fileFacts";
import { NotChecked } from "../pages/NotChecked";
import type { AgreedItem, CallState, Names } from "../store/events";
import { tileOf, type Tile } from "../strip";
import { word, type WindowLang, type WordKey } from "../words";

/** How many of each there are. Left out: nobody said it. */
export interface FileCounts {
  calls?: number;
  documents?: number;
  rules?: number;
}
/** Something that is still to be done or said: "Logo payment", "Promised 2 times". */
export interface OpenPoint {
  id: string;
  about: Names;
  value: Names;
}

export interface FilePanelProps {
  lang: WindowLang;
  digits?: Digits;
  assistant: string;
  name: string;
  /** The call runs: its own words are read as they come. */
  live: boolean;
  /** Nothing is heard right now: "live" would not be true. */
  paused?: boolean;
  /** Nobody has started a call yet. */
  waits?: boolean;
  /** False: a call that is read only. The assistant reads nothing in it, so nothing says that it does. */
  isRead?: boolean;
  pack?: CallState["pack"];
  counts?: FileCounts;
  /** The deal, as the call has it. */
  items?: readonly AgreedItem[];
  /** What the file knew before this call. The call's own value of the same topic goes first. */
  facts?: readonly Fact[];
  open?: readonly OpenPoint[];
  privacy: PrivacyKind;
  /** Null: the call is with nobody yet. */
  onOpenFile: (() => void) | null;
}

const READS: readonly { key: WordKey; count?: keyof FileCounts }[] = [{ key: "reads.0" }, { key: "reads.1", count: "calls" }, { key: "reads.2", count: "documents" }, { key: "reads.3", count: "rules" }];

export function FilePanel({ lang, digits = "latin", assistant, name, live, paused = false, waits = false, isRead = true, pack, counts = {}, items = [], facts = [], open = [], privacy, onOpenFile }: FilePanelProps) {
  const say = (text: string, className?: string) => <Said own className={className} text={text} lang={lang} digits={digits} />;
  // What both said yes to stands here also while one side wants something else: that is in the strip and in Agreed.
  const known: (Tile & Pick<Fact, "id" | "about" | "unchecked">)[] = items.filter(({ deal, offer }) => deal ?? offer).map((item) => ({ id: item.id, about: item.topic.names[lang], ...tileOf(item.deal ? { deal: item.deal } : item, lang, name) }));
  const said = new Set(items.filter(({ deal, offer }) => deal ?? offer).map(({ topic }) => topic.id));
  const all = [...known, ...facts.filter(({ topic }) => topic === undefined || !said.has(topic)), ...open.map(({ id, about, value }): (typeof known)[number] => ({ id, about: about[lang], value: value[lang], state: word("W.open", lang), icon: "clock", tone: "care" }))];
  return (
    <div className="mdx" {...menuProps(lang)}>
      {isRead && <section>
        <h2>{say(word("L.reads", lang, { assistant }))}</h2>
        <ol className="mdx-reads">
          {READS.map(({ key, count }, n) => {
            // The number of the rules tells already that there are some.
            const many = count && (count !== "rules" || privacy === "private") ? counts[count] : undefined;
            return (
              <li key={key} data-now={(n === 0 && live) || undefined}>
                <span className="mdx-number" aria-hidden="true">{say(String(n + 1))}</span>
                {say(word(key, lang), "mdx-read")}
                {n === 0 && live && say(word(paused ? "L.paused" : "reads.4", lang), paused ? "mdx-paused" : "mdx-live")}
                {n === 0 && waits && say(word("reads.waiting", lang), "mdx-quiet")}
                {many !== undefined && say(String(many), "mdx-quiet")}
              </li>
            );
          })}
        </ol>
        {pack?.state === "reading" && <p className="mdx-quiet" role="status">{say(pack.read !== undefined && pack.of ? word("before.reading", lang, { assistant, read: pack.read, of: pack.of }) : word("before.notReadYet", lang))}</p>}
      </section>}
      <section>
        <h2>{say(word("L.knows", lang, { assistant, name }))}</h2>
        {all.length === 0 && <p className="mdx-quiet">{say(word("window.emptyFile", lang, { assistant }))}</p>}
        <ul className="mdx-facts">
          {all.map(({ id, about, value, state, icon, tone, unchecked }) => (
            <li key={id} data-tone={tone} data-unchecked={unchecked}>
              <span className="mdx-fact-head"><Said own className="mdx-quiet" text={about} lang={lang} /><span className="mdx-state"><FrameIcon name={icon} />{say(state)}</span></span>
              {say(value ?? "…", "mdx-value")}
              {/* The file itself has the answers, the minute and the page. */}
              {unchecked && <NotChecked lang={lang} about={about} onPress={onOpenFile ?? undefined} />}
            </li>
          ))}
        </ul>
      </section>
      <div className="mdx-foot mdx-wide"><Act look="outlined" reason={onOpenFile ? null : word("before.pick", lang)} onPress={() => onOpenFile?.()}>{word("L.openFile", lang)}</Act></div>
    </div>
  );
}
