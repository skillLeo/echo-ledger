// The side panel in the real window: the tabs File and Ask, and the proof that a card opens, all from what the core has said of the
// call. What nobody has said yet keeps the panel's own quiet sentence.
import { useState, type ReactNode } from "react";
import type { CallChoices } from "../adjust/choices";
import type { FrameViewProps } from "../frame/FrameView";
import type { PrivacyKind } from "../frame/privacy";
import type { Proof } from "../store/events";
import { useLineStore } from "../store/hooks";
import type { CallView } from "../store/lineStore";
import { word, type WindowLang } from "../words";
import { AskPanel } from "./AskPanel";
import { FilePanel } from "./FilePanel";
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
  /** The call runs, also while it is paused. */
  live: boolean;
  /** What only our user may see goes by this one (privacyOfCards), not by the sign. */
  privacy: PrivacyKind;
  /** The number of the last snapshot (contract, section 8). */
  whole?: number;
  /** Sends a question and gives the `command_id` it went off with. Null: nothing can be asked now. */
  ask: ((text: string) => string) | null;
  /** Plays a proof, which opens for it. Null while nothing can play one: then it only opens, and says so. */
  hear?: ((proof: Proof) => void) | null;
  sound?: ProofPanelProps["sound"];
}

interface SidePanel extends Required<Pick<FrameViewProps, "panel" | "proof">> {
  /** "Open" on a card. */
  open: (proof: Proof) => void;
  /** "Hear it" on a card. */
  hear: (proof: Proof) => void;
  /** A question from the strip. It stands in the tab Ask too, with its answer; one without words only wants a sentence for the strip. */
  ask: ((text: string) => void) | null;
}

export function useSidePanel({ lang, digits, assistant, call, them, live, privacy, whole, ask: send, hear: play = null, sound = null }: SidePanelOf): SidePanel {
  // The next call comes into the same store, maybe with the same person: the questions, what is being written and the open proof of this
  // one go by its id.
  const of = useLineStore().callId();
  const file_id = call.state?.file_id;
  const opened = useOpenProof(privacy, file_id, { of });
  const { questions, ask, add } = useQuestions({ of, whole, say: call.say, gone: call.sayGone, file_id, onAsk: live ? send : null });
  const [draft, setDraft] = useState({ of, text: "" });
  const name = them || word("before.they", lang);
  const hear = (proof: Proof) => { opened.open(proof); play?.(proof); };
  const panel = (tab: Parameters<FrameViewProps["panel"]>[0]): ReactNode => {
    if (!call.state) return null;
    if (tab === "file") return <FilePanel lang={lang} digits={digits} assistant={assistant} name={name} live={live} pack={call.state.pack} items={call.agreed?.items} privacy={privacy} onOpenFile={null} />;
    if (tab === "ask") return <AskPanel lang={lang} digits={digits} assistant={assistant} questions={questions} privacy={privacy} text={draft.of === of ? draft.text : ""} onText={(text) => setDraft({ of, text })} onAsk={ask} onHear={hear} onOpen={opened.open} />;
    return null;
  };
  const { proof } = opened;
  return {
    open: opened.open,
    hear,
    ask: add && ((text) => void (text ? add(text) : send?.(text))),
    panel,
    proof: proof && {
      id: proofId(proof), label: proofTitle(proof, lang, them || undefined), onClose: opened.close,
      body: <OpenedProof proof={proof} lang={lang} digits={digits} name={them || undefined} privacy={privacy} onClose={opened.close} sound={sound} />,
    },
  };
}

/** For the window, which draws everything of the call inside of it. */
export const SideOf = ({ children, ...of }: SidePanelOf & { children: (side: SidePanel) => ReactNode }) => children(useSidePanel(of));

/** The lines beside the quote are read where it stands, so only the open proof is drawn again with them. */
const OpenedProof = (props: Omit<ProofPanelProps, "around">) => <ProofPanel {...props} around={useAround(props.proof)} />;
