// The call window's two parts: the big window and the small bar that stays after closing it during a call. The pages of
// views/call load them from here; the drawing itself (FrameView, SmallBarView) gets everything from outside.
import "../styles";
import "./frame.css";

export { CallFrame, SmallBar, type CallFrameProps, type SmallBarProps } from "./connected";
export { FrameView, Hold, type FrameAction, type FrameViewProps, type Layout, type Moment, type PanelTab } from "./FrameView";
export { SideHead, languageName, type SideHeadProps } from "./SideHead";
export { SmallBarView, type SmallBarViewProps } from "./SmallBarView";
export type { CallTime } from "./clock";
export { privacyOfCards, type PrivacyKind } from "./privacy";
