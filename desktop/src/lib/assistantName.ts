// The assistant's name as the `ca_names` flag says (CA-A1): "Call Assistant" with it, "Live Assist" as before without it.
// Pure, with no other import, so the pill can use it without the menus' catalogue (the core's assist::stop::named, the same).

/** Words with the assistant's name as the flag says, before they are translated. */
export function assistantName(words: string, names: boolean): string {
  if (names) return words;
  return words.replace("Assistant card", "Live Assist card").replace("assistant card", "Live Assist card").replace("Call Assistant", "Live Assist");
}
