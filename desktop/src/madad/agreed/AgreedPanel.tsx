// The whole tab "Agreed" of the side panel: the points, or the read back while one runs. What it shows follows from the newest message
// alone, so a window that opens late shows the same.
import { Deal, type DealProps } from "./Deal";
import { ReadBack, type ReadBackProps } from "./ReadBack";

export type AgreedPanelProps = DealProps & ReadBackProps;

export const AgreedPanel = (props: AgreedPanelProps) =>
  props.agreed.state === "reading_back" || props.agreed.state === "waiting_them" || props.agreed.state === "waiting_me" ? <ReadBack {...props} /> : <Deal {...props} />;
