// The pages before and after a call, and the choice of the person or project.
import "../styles";
import "./pages.css";

export { After, AfterGone, type AfterProps } from "./After";
export { Before, type BeforeProps } from "./Before";
export { FilePicker, type FilePickerProps } from "./FilePicker";
export { AfterOf, type AfterNow } from "./afterLive";
export { LiveBefore } from "./live";
export { calledName } from "./entries";
export { factsFrom, type Fact, type FileFacts } from "./fileFacts";
export { FileOf, type FileNow } from "./pickLive";
export { AfterStrip, AfterStripHead, BeforeStrip } from "./strips";
export type { LearnedAnswer } from "./LearnedCards";
export { beforeFrom, findPlaces, whereAnswer, type BeforeAnswer, type Choices } from "./beforeAnswer";
export { afterFrom, type AfterAnswer } from "./afterAnswer";
export { useAfter, useAnswers, type AfterCore } from "./useAfter";
export { useGoal, type GoalCore } from "./useGoal";
export type * from "./data";
