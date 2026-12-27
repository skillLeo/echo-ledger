// Who brings the messages into the test page. This is the one place to change when the call window gets its own reader: `name`
// stands in the table of results, so nobody takes one reader for the other.
import type { Clock } from "../../src/madad/store/lineStore";
import { follow } from "../../src/madad/web/follow";
import { pretendCall } from "../../src/madad/web/source";

export const reader = { name: "the web page's reader", open: (address: string, clock: Clock) => follow(pretendCall(address), clock) };
