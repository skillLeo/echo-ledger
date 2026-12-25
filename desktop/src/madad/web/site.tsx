// Where the website starts the page of a running call (MC-13). scripts/callPage.mjs builds this file and all it loads into the
// folder that a deploy copies into the website; the website's page (FollowCallController) names the call and nothing else.
import { liveCall } from "./liveCall";
import { startCallPage } from "./start";
import { word, type WindowLang } from "../words";

/** What the website writes into its page. No word of the call is in it, and no ticket. */
interface SitePage {
  ticket: string;
  lang: WindowLang;
  file: { name: string } | null;
  links: { home: string; recording: string };
}

const place = document.getElementById("madad-call");
if (place?.dataset.page) {
  const { ticket, lang, file, links } = JSON.parse(place.dataset.page) as SitePage;
  const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? "";
  startCallPage(place, { source: liveCall({ ticket, csrf }), lang, assistant: word("brand.assistant", lang), file, links: { home: links.home, recording: () => links.recording } });
}
