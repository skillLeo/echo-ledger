// "Read only, keep nothing" in the call window: the choice before a call and what stands there during it (flag gt_read_only).
import "../styles";
import "../adjust/adjust.css";
import "../pages/pages.css";
import "./readonly.css";

export { KeepChoice, type KeepChoiceProps } from "./KeepChoice";
export { hasChoice, LiveKeep, LiveReadOnlyStrip, LiveReadOnlyYes, readWaits, readYesAt } from "./live";
export { ReadOnlyStrip, ReadOnlyWaits, type ReadOnlyStripProps } from "./ReadOnlyStrip";
export { sayIt, type Keep, type ReadOnlySays, type ReadOnlyWhy } from "./said";
export { useReadOnly, type ReadOnlyCore, type ReadsNow } from "./useReadOnly";
