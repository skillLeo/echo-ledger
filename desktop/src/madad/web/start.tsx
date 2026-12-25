// Puts the page into a place of a website. React writes what went wrong to the console by itself, and that text can hold
// words of the call: here it says only that something did.
import { createRoot } from "react-dom/client";
import { CallPage, type CallPageProps } from "./CallPage";

const brokenSays = () => console.error("The page of a call stopped.");

/** Gives back how to take the page away. The call goes on either way. */
export function startCallPage(place: HTMLElement, props: CallPageProps): () => void {
  const root = createRoot(place, { onCaughtError: brokenSays, onUncaughtError: brokenSays, onRecoverableError: brokenSays });
  root.render(<CallPage {...props} />);
  return () => root.unmount();
}
