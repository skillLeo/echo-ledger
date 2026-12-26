// The side panel in the real window: its three tabs, the proof that a card opens, and the read back, all from what the core has said of the
// call. What nobody has said yet keeps the panel's own quiet sentence.
import { useState, type ReactNode } from "react";
import { api } from "../../lib/ipc";
import type { CallChoices } from "../adjust/choices";
import { useAgreed, type AgreedPage } from "../agreed";
import type { FrameViewProps } from "../frame/FrameView";
import type { PrivacyKind } from "../frame/privacy";
import type { FileFacts } from "../pages/fileFacts";
import type { Proof, Why } from "../store/events";
import { useLineStore } from "../store/hooks";
import type { CallView } from "../store/lineStore";
import { noneCome, noneComeWords, resting, usedUp, whyNoAsk } from "../strip";
import type { Send } from "../strip/live";
import { word, type WindowLang } from "../words";
import { AskPanel } from "./AskPanel";
import { FilePanel } from "./FilePanel";
import { hear, proofOfLine, useAhead, useSound, useStopWith } from "./hear";
import { ProofPanel, type ProofPanelProps } from "./ProofPanel";
import { proofId, proofTitle, useAround, useOpenProof } from "./proofs";
import { useQuestions } from "./questions";
import "../styles";
import "../cards/cards.css";
import "./side.css";

export interface SidePanelOf {
  lang: WindowLang;
  digits: CallChoices["digits"];
  assistant: string;
  call: CallView;
  /** The other side's name; empty while nobody has said it. */
  them: string;
  /** What the server knows about the picked file, before the call and during it. */
  facts?: FileFacts | null;
  /** The call runs, also while it is paused. */
  live: boolean;
  /** The call is read only: nothing of it is saved or read by the assistant. */
  keepsNothing?: boolean;
  /** What only our user may see goes by this one (privacyOfCards), not by the sign. */
  privacy: PrivacyKind;
  /** The number of the last snapshot (contract, section 8). */
  whole?: number;
  /** Sends a question and gives the `command_id` it went off with. Null: nothing can be asked now. */
  ask: ((text: string) => string) | null;
  /** The user's commands about the deal. Null: there is no call. */
  send: Send | null;
}

interface SidePanel extends Required<Pick<FrameViewProps, "panel" | "proof">> {
  /** "Open" on a card. */
  open: (proof: Proof) => void;
  /** "Hear it": it opens too, so its words can be read while it plays, or in place of it. */
  hear: (proof: Proof) => void;
  /** "Hear it again": the words that are asked about. They open only when they cannot be heard. */
  again: (why: Why) => void;
  /** A question from the strip. It stands in the tab Ask too, with its answer; one without words only wants a sentence for the strip. */
  ask: ((text: string) => void) | null;
  /** The bottom bar's "Read back". Null: no call runs. */
  readBack: AgreedPage["readBack"];
  /** "Send on WhatsApp", also for the page after the call. Null while nothing is agreed. */
  card: AgreedPage["card"];
}

export function useSidePanel({ lang, digits, assistant, call, them, facts, live, keepsNothing, privacy, whole, ask: onAsk, send }: SidePanelOf): SidePanel {
  // The next call comes into the same store, maybe with the same person: the questions, what is being written and the open proof of this
  // one go by its id.
  const store = useLineStore();
  const of = store.callId();
  const file_id = call.state?.file_id;
  const opened = useOpenProof(privacy, file_id, { of });
  const deal = useAgreed({ lang, digits, assistant, call, of, them, live, send });
  const open = (proof: Proof) => { deal.behind(); opened.open(proof); };
  const play = (proof: Proof) => { open(proof); void hear(proof, of); };
  useStopWith(opened.proof, of);
  useAhead(call.card?.proof);
  useAhead(call.say?.sources);
  const { questions, ask, add } = useQuestions({ of, whole, say: call.say, gone: call.sayGone, file_id, onAsk: live ? onAsk : null, used: usedUp(call.state), rests: resting(call.state) });
  const [draft, setDraft] = useState({ of, text: "" });
  const panel = (tab: Parameters<FrameViewProps["panel"]>[0]): ReactNode => {
    if (tab === "file" && (call.state || facts)) {
      const opens = file_id ?? facts?.id;
      return <FilePanel lang={lang} digits={digits} assistant={assistant} name={them || facts?.name || word("before.they", lang)} live={live} waits={!call.state} isRead={!keepsNothing} pack={call.state?.pack ?? facts?.pack} counts={facts?.counts} items={call.agreed?.items} facts={facts?.facts} privacy={privacy} onOpenFile={opens ? () => void api.madadOpenFile(opens).catch(() => undefined) : null} />;
    }
    if (!call.state) return null;
    if (tab === "ask") return <AskPanel lang={lang} digits={digits} assistant={assistant} questions={questions} privacy={privacy} text={draft.of === of ? draft.text : ""} onText={(text) => setDraft({ of, text })} onAsk={ask} why={noneCome(call.state) ? noneComeWords(call.state, lang) : word(whyNoAsk(call.state), lang)} onHear={play} onOpen={open} />;
    if (tab === "agreed") return deal.tab;
    return null;
  };
  const { proof } = opened;
  return {
    open,
    hear: play,
    again: (why) => { const proof = proofOfLine(store.line(why.line_id), why.fact_id); if (proof) void hear(proof, of, open); },
    ask: add && ((text) => void (text ? add(text) : onAsk?.(text))),
    readBack: deal.readBack,
    card: deal.card,
    panel,
    proof: deal.over && (deal.front || !proof) ? deal.over : proof && {
      id: proofId(proof), label: proofTitle(proof, lang, them || undefined), onClose: opened.close,
      body: <OpenedProof proof={proof} lang={lang} digits={digits} name={them || undefined} privacy={privacy} onClose={opened.close} call={of} />,
    },
  };
}

/** For the window, which draws everything of the call inside of it. */
export const SideOf = ({ children, ...of }: SidePanelOf & { children: (side: SidePanel) => ReactNode }) => children(useSidePanel(of));

/** The lines beside the quote are read where it stands, so only the open proof is drawn again with them. */
const OpenedProof = ({ call, ...props }: Omit<ProofPanelProps, "around" | "sound"> & { call: string | undefined }) =>
  <ProofPanel {...props} around={useAround(props.proof)} sound={useSound(props.proof, call)} />;
