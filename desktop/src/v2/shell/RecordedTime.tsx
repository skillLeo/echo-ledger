// A recording's time on a line ("1:40"), kept on the main window's one clock (lib/recordedClock): only this text draws
// again as the second turns, never the line's page.
import { useRecordedTime } from "../../lib/recordedClock";

export function RecordedTime({ given }: { given: string }) {
  return <>{useRecordedTime(given)}</>;
}
