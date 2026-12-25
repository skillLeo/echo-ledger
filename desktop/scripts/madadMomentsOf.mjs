// The moments of every doubt in a saved call, from its messages alone: just before it, each message about it, two seconds after its end.
const ENDS = { "fact.clear": "clear", "fact.ask": "ask", "fact.unsure": "unsure" };

/** In the order of time, for two doubts can run at once. `is`: a message about the doubt, or a time around it. `name`: the fact, as
 *  "them-6/f3" without its stroke. */
export function momentsOf(messages) {
  const seen = new Set();
  const moments = [];
  for (const { type, at_ms, data } of messages) {
    if (type !== "fact.checking" && !ENDS[type]) continue;
    const doubt = { name: data.fact_id.replace("/", ""), side: data.line.side === "me" ? "me" : "them" };
    if (!seen.has(doubt.name)) moments.push({ ...doubt, ms: Math.max(0, at_ms - 1000), what: "just before", is: "time" });
    seen.add(doubt.name);
    moments.push({ ...doubt, ms: at_ms, what: ENDS[type] ?? "listening", is: "message" });
    if (ENDS[type]) moments.push({ ...doubt, ms: at_ms + 2000, what: `2 s after ${ENDS[type]}`, is: "time" });
  }
  return moments.sort((a, b) => a.ms - b.ms);
}
