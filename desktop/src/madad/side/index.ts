// The side panel of the call window: an opened proof, what is known about the person or project, and the user's own questions.
import "../styles";
import "../cards/cards.css";
import "./side.css";

export { AskPanel, type AskPanelProps } from "./AskPanel";
export { SideOf, useSidePanel, type SidePanelOf } from "./live";
export { FilePanel, type FileCounts, type FilePanelProps, type OpenPoint } from "./FilePanel";
export { hear, proofOfLine, stopHearing, useAhead, useSound, useStopWith } from "./hear";
export { ProofPanel, type Cannot, type ProofPanelProps, type ProofSound } from "./ProofPanel";
export { proofId, proofTitle, useAround, useOpenProof, type Around, type SpokenLine } from "./proofs";
export { useQuestions, type Question } from "./questions";
