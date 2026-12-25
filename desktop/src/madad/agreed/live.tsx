// The deal in the real call: the tab "Agreed", and the page that "Read back" opens. A press becomes one command of the contract
// (docs/MADAD_CONTRACT.md, 6.3 and 7) and nothing is painted for it: only the core's message makes a point agreed.
import { useLayoutEffect, useRef, useState, type FocusEvent, type ReactNode } from "react";
import type { CallChoices } from "../adjust/choices";
import type { FrameViewProps } from "../frame/FrameView";
import { IconButton } from "../frame/BarButton";
import { menuProps } from "../frame/menuText";
import type { Agreed, FinishedLine } from "../store/events";
import { useLineStore } from "../store/hooks";
import type { CallView, LineStore } from "../store/lineStore";
import type { Send } from "../strip/live";
import { word, type WindowLang } from "../words";
import { AgreedPanel } from "./AgreedPanel";
import { whyNotAgreed, type NotAgreed } from "./points";
import { SendCard, useSendCard, type CardToSend } from "./sendCard";
import "../styles";
import "../side/side.css";
import "./agreed.css";
import "./live.css";

export interface AgreedOf {
  lang: WindowLang;
  digits: CallChoices["digits"];
  assistant: string;
  call: CallView;
  /** The call's id. */
  of: string | undefined;
  /** The other side's name; empty while nobody has said it. */
  them: string;
  /** The call runs, also while it is paused. */
  live: boolean;
  /** Null: nothing takes a command now. */
  send: Send | null;
}

export interface AgreedPage {
  /** The tab. Null: nothing is agreed or offered, and the panel's own sentence stands there. */
  tab: ReactNode;
  /** The bottom bar's "Read back". Its page opens in any case; it starts only when a point is open. Null: no call runs. */
  readBack: (() => void) | null;
  /** The page of the read back, in the place of an opened proof. It stays with what came of it until it is closed. */
  over: NonNullable<FrameViewProps["proof"]> | null;
  /** It stands before an opened proof, which comes back when it closes. */
  front: boolean;
  /** A proof was opened: it goes before the page, and the page comes back when it closes. */
  behind: () => void;
  /** The card for the client, also for the page after the call. Null while nothing is agreed. */
  card: CardToSend | null;
}

const RUNNING: ReadonlySet<Agreed["state"]> = new Set(["reading_back", "waiting_them", "waiting_me"]);
const NOTHING: Agreed = { state: "none", items: [] };

/** What the last messages of the deal mean together. */
interface Seen {
  of?: string;
  file_id?: string;
  now?: Agreed;
  /** Why it is not agreed, or not any more. */
  why?: NotAgreed;
  /** Their newest line when our user began to wait: only a later one can be the answer. */
  asked?: string;
  /** Our user ended the read back, so nothing has to be explained. */
  stopped?: boolean;
  page?: "front" | "behind";
}

const newest = (ids: readonly string[]): string | undefined => ids[ids.length - 1];

/** Their newest finished line after `asked`. */
function answerAfter({ lists, line }: LineStore, asked: string | undefined): FinishedLine | undefined {
  const ids = lists.them.ids();
  const from = asked === undefined ? -1 : ids.indexOf(asked);
  for (let n = ids.length - 1; n > from; n--) {
    const one = line(ids[n]);
    if (one && !one.gone && one.record.state !== "moving") return one.record;
  }
  return undefined;
}

/** A new offer stands beside a deal and opens the point again; what was agreed is still what it was. */
const standsStill = (before: Agreed, now: Agreed) => before.items.every(({ id, deal }) => !deal || JSON.stringify(now.items.find((item) => item.id === id)?.deal?.value) === JSON.stringify(deal.value));

function next(seen: Seen, now: Agreed | undefined, store: LineStore): Seen {
  const [before, was, is] = [seen.now, seen.now?.state ?? "none", now?.state ?? "none"];
  if (was === is) return { ...seen, now };
  const rest: Seen = { of: seen.of, file_id: seen.file_id, now, page: seen.page };
  if (RUNNING.has(is)) {
    const begins = RUNNING.has(was) ? rest : { ...rest, page: "front" as const };
    return is === "waiting_them" ? { ...begins, asked: newest(store.lists.them.ids()) } : begins;
  }
  if (is !== "draft" || !before || !now) return is === "none" ? { ...rest, page: undefined } : rest;
  const why = seen.stopped || (was === "agreed" && standsStill(before, now)) ? undefined : whyNotAgreed(before, now, answerAfter(store, seen.asked));
  // A read back that ended with nothing to say about it takes its page along.
  return { ...rest, why, page: why || !RUNNING.has(was) ? rest.page : undefined };
}

export function useAgreed({ lang, digits, assistant, call, of, them, live, send }: AgreedOf): AgreedPage {
  const store = useLineStore();
  const { state } = call;
  const file_id = state?.file_id;
  // The deal of one person never stands on the page of another.
  const agreed = call.agreed && (call.agreed.file_id === undefined || call.agreed.file_id === file_id) ? call.agreed : undefined;
  const [kept, setSeen] = useState<Seen>({});
  let seen = kept;
  if (seen.of !== of || seen.file_id !== file_id) seen = { of, file_id };
  if (seen.now !== agreed) seen = next(seen, agreed, store);
  if (seen !== kept) setSeen(seen);

  const name = them || undefined;
  const card = useSendCard({ of, agreed, mine: state?.sides.me.lang ?? "", theirs: state?.sides.them.lang ?? "", name });
  const command = live && send;
  const runs = agreed !== undefined && RUNNING.has(agreed.state);
  const close = () => setSeen((old) => ({ ...old, page: undefined }));

  const page = (now: Agreed, onClose?: () => void) => (
    <Page lang={lang} of={now.state} onClose={onClose}>
      <AgreedPanel agreed={now} say={call.say} lang={lang} digits={digits} name={name} assistant={assistant} file={card?.saved && file_id ? name : undefined} notAgreed={seen.why}
        readBack={Boolean(command)} cannotHear={state?.checks !== "on"}
        onRemove={command ? (item_id) => void command("agreed.remove", { item_id }) : undefined}
        onSaidIt={command ? () => void command("agreed.i_said_it", {}) : undefined}
        onHeardYes={command ? () => void command("agreed.they_said_yes", {}) : undefined}
        onStop={command ? () => { setSeen((old) => ({ ...old, stopped: true })); command("agreed.stop", {}); } : undefined} />
      {card && <SendCard card={card} lang={lang} digits={digits} />}
    </Page>
  );

  return {
    tab: agreed?.items.length ? page(agreed) : null,
    readBack: command && state ? () => {
      setSeen((old) => ({ ...old, page: "front" }));
      if (!runs && agreed?.items.some(({ offer }) => offer)) command("agreed.read_back", {});
    } : null,
    over: seen.page && state ? { id: "agreed", label: word(runs ? "card.readBack" : "L.agTitle", lang), body: page(agreed ?? NOTHING, close), onClose: close } : null,
    front: seen.page === "front",
    behind: () => setSeen((old) => (old.page ? { ...old, page: "behind" } : old)),
    card,
  };
}

/** The buttons change with every step. The keyboard stays on the page when the one that was pressed has gone. */
function Page({ lang, of, onClose, children }: { lang: WindowLang; of: Agreed["state"]; onClose?: () => void; children: ReactNode }) {
  const box = useRef<HTMLDivElement>(null);
  const inside = useRef(false);
  useLayoutEffect(() => {
    if (inside.current && document.activeElement === document.body) box.current?.focus({ preventScroll: true });
  }, [of]);
  const left = ({ relatedTarget }: FocusEvent) => { if (relatedTarget) inside.current = box.current?.contains(relatedTarget) ?? false; };
  return (
    <div ref={box} className="mdg-page" data-over={onClose ? "" : undefined} tabIndex={-1} onFocus={() => { inside.current = true; }} onBlur={left} {...menuProps(lang)}>
      {onClose && <div className="mdg-shut"><IconButton icon="close" label={word("agreed.close", lang)} onPress={onClose} /></div>}
      {children}
    </div>
  );
}
