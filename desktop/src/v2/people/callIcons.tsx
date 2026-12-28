// The call window's own signs, where the approved pictures show them on these pages too: the outlined "Hear it", the bubble of "Say this"
// and the assistant's mark. Filled and line-less ones of the app's set stood beside the same words in the call window.
import type { IconType } from "../components";
import { AssistantMark, FrameIcon } from "../../madad/frame/icons";

export const HearIcon: IconType = () => <FrameIcon name="play" />;
export const SendIcon: IconType = () => <FrameIcon name="readBack" />;
export const SayIcon: IconType = () => <FrameIcon name="say" />;
export const MarkSquare = () => <span className="el-people-square el-people-square--madad" aria-hidden="true"><AssistantMark /></span>;
