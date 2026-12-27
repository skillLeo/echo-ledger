// Whether a call's live captions knew who the call was with: every stream was asked for with the person who was picked.

/** Whether the app itself looked that person up, which it does only for somebody who was really picked (madad/after.rs). `requests`:
 *  the lines of the stand-in server's log. */
export const lookedUp = (requests, id) => requests.some((one) => one.method === "GET" && one.path === `/api/madad/projects/${id}/before` && one.status === 200);

/** What a call says in the results: the recording, and apart from it what its captions knew of the person (`heard`), so that neither
 *  hides the other. */
export const rowsOf = (name, { heard, ...result }) => [{ name, ...result }, ...(heard ? [{ name: `${name}, live captions`, ...heard }] : [])];

/**
 * `asks`: what the stand-in server noted for each request (../madad-window/captions.mjs); `id`: the person who was to be picked;
 * `picked`: what the script that picks said (pick-mac.js); `requests`: see {@link lookedUp}.
 */
export function heardForPerson({ asks, id, picked, requests }, words) {
  if (picked !== "picked") return { result: "not measured", words: `nobody was picked: ${picked ?? "the call window never asked"}` };
  // Without this a script that pressed something else would call the app wrong.
  if (!lookedUp(requests, id)) return { result: "not measured", words: "the app never looked that person up, so nobody was picked" };
  if (!asks.length) return { result: "not measured", words: "the app asked for no captions" };
  const kinds = [...new Set(asks.map((one) => one.asks))].join(" and ");
  const others = asks.filter((one) => one.person !== id);
  if (others.length) return { result: "FAILED", words: `${others.length} of ${asks.length} requests for ${kinds} came ${others.some((one) => one.person) ? "with somebody else" : "without the person who was picked"}` };
  return { result: "passed", words: `${words}: all ${asks.length} requests for ${kinds} came with that person` };
}
