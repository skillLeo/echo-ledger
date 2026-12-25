// The whole tab "Agreed" of the side panel: the points, or the read back while one runs. What it shows follows from the newest message
// alone, so a window that opens late shows the same.
import { menuProps } from "../frame/menuText";
import { word } from "../words";
import { Deal, savedText, type DealProps } from "./Deal";
import { clockOf, nameOf, notAgreedText } from "./points";
import { ReadBack, type ReadBackProps } from "./ReadBack";

export type AgreedPanelProps = DealProps & ReadBackProps;

/** What just happened to the deal, in one sentence. */
function newsOf({ agreed, lang, name, file, notAgreed }: AgreedPanelProps): string {
  const time = clockOf(agreed.agreed_at, lang);
  switch (agreed.state) {
    case "reading_back": return word("card.readBack", lang);
    case "waiting_them": return word("agreed.waiting", lang, { name: nameOf(name, lang) });
    case "waiting_me": return word("agreed.yoursMissing", lang);
    case "agreed": return time ? savedText(time, lang, file) : "";
    default: return notAgreed && agreed.state === "draft" ? notAgreedText(notAgreed, lang, name) : "";
  }
}

export const AgreedPanel = (props: AgreedPanelProps) => (
  <>
    {/* A screen reader says what changes in a place that was there before. The pages below come and go, so this one stays and tells it. */}
    <p className="mdg-told" role="status" {...menuProps(props.lang)}>{newsOf(props)}</p>
    {props.agreed.state === "reading_back" || props.agreed.state === "waiting_them" || props.agreed.state === "waiting_me" ? <ReadBack {...props} /> : <Deal {...props} />}
  </>
);
