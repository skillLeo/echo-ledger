// What the core answers around a call in the pictures (madadLive.html?around=…): who it can be with, the page before it from that
// person's file and the page after it. The shapes are the server's (docs/MADAD_API.md, MM-04a, MM-05, MM-16b); nobody in it is real.
//   picked: James was picked before · two: his file has two prices for one thing · reading: the server still reads the call · read: it is through · shared: others can see James's
//   file, so the call is not in it yet · nothing: the call was only read · gone: it is not there any more · offline: no list comes
//   unchecked: nobody has looked at what was read (its mark goes with the answer) · nobody: the call is in nobody's file yet · private: it was about something private
type Lang = "en" | "ar" | "ur";
const names = (en: string, ar: string, ur: string) => ({ en, ar, ur });
const topic = (id: string, kind: string, ...[en, ar, ur]: [string, string, string]) => ({ id, kind, names: names(en, ar, ur) });
const LOGO = topic("logo", "price", "Logo", "الشعار", "لوگو");
const HOSTING = topic("hosting", "price", "Hosting for a year", "الاستضافة لسنة", "ایک سال کی ہوسٹنگ");
const SITE = topic("website", "price", "Website", "الموقع", "ویب سائٹ");
const SUPPORT = topic("support", "price", "Support for a month", "الدعم لشهر", "ایک ماہ کی سپورٹ");
const DELIVERY = topic("delivery", "date", "Delivery", "التسليم", "ڈیلیوری");
const CONTRACT = topic("contract", "other", "Contract", "العقد", "معاہدہ");
const SAID: Record<"yes" | "logo" | "send" | "site" | "support" | "days", Record<Lang, string>> = {
  yes: names("Yes, that works for us.", "نعم، هذا يناسبنا.", "جی ہاں، یہ ہمارے لیے ٹھیک ہے۔"),
  logo: names("The logo is done for 900 then.", "إذن الشعار بـ 900.", "تو لوگو 900 میں طے ہے۔"),
  send: names("I will send the contract on Sunday.", "سأرسل العقد يوم الأحد.", "میں اتوار کو معاہدہ بھیج دوں گا۔"),
  site: names("Fine, 5,000 for the website.", "حسنًا، 5,000 للموقع.", "ٹھیک ہے، ویب سائٹ کے 5,000۔"),
  support: names("Fine, 300 a month for the support.", "حسنًا، 300 في الشهر للدعم.", "ٹھیک ہے، سپورٹ کے ماہانہ 300۔"),
  days: names("We can live with the tenth of January.", "يناسبنا العاشر من يناير.", "دس جنوری ہمارے لیے ٹھیک ہے۔"),
};
const KARACHI = { country: "PK", city: "karachi", country_names: names("Pakistan", "باكستان", "پاکستان"), city_names: names("Karachi", "كراتشي", "کراچی") };
const refuse = (code: string, status?: number) => { throw Object.assign(new Error(code), { code, status }); };

export function around(has: string[], spoken: Lang, change: (file: string | undefined) => void): Record<string, (args: Record<string, unknown>) => unknown> {
  const proof = (what: keyof typeof SAID, by: "me" | "them", at: string, ms: number) => [{ kind: "call", recording_id: "r_1dec", start_ms: ms, end_ms: ms + 3000, at, said_by: by, quote: SAID[what][spoken], quote_lang: spoken, playable: true }];
  const [DEC1, DEC22] = ["2026-12-01T10:00:00+03:00", "2026-12-22T11:00:00+03:00"];
  const sar = (value: number) => ({ kind: "amount", value, unit: "SAR" });
  const james = { id: "p_james", name: { en: "James · Harbor Foods", ar: "جيمس · هاربر للأغذية", ur: "جیمز · ہاربر فوڈز" }[spoken], kind: "client" };
  const people: { id: string; name: string; kind: string | null }[] = [
    { id: "p_amal", name: "Amal Trading", kind: "client" }, { id: "p_app", name: "Booking app", kind: "project" }, james,
    { id: "p_maryam", name: "مريم الشهري", kind: "client" }, { id: "p_sana", name: "ثناء احمد", kind: null }, { id: "p_team", name: "Website team", kind: "team" },
  ];
  let picked = has.includes("picked") ? james.id : null;
  let shared = has.includes("shared");
  let two = has.includes("two");
  let where: typeof KARACHI | null = null;
  const answered: Record<string, string> = {};
  /** As the server says it: only what nobody has looked at has the word. */
  const seen = <T extends { id: string }>(one: T) => (has.includes("unchecked") && !answered[one.id] ? { ...one, checked: false } : one);
  const asWas = ({ id }: { id: string }) => !answered[id] || (has.includes("unchecked") && answered[id] !== "not_important" && id !== "f_hosting");
  const open = [
    { what: "yes_waits", id: "f_hosting", topic: HOSTING, by: "me", yes_by: "them", value: sar(1200), proof: proof("yes", "them", DEC1, 872_000) },
    { what: "promise", id: "f_contract", topic: CONTRACT, by: "me", due: "2026-12-20", late: true, times: 2, proof: proof("send", "me", DEC1, 1_204_000) },
  ];
  return {
    madad_people: () => (has.includes("offline") ? refuse("offline") : people),
    madad_person_new: ({ name }) => { const made = { id: `p_new${people.length}`, name: name as string, kind: null }; people.push(made); return made; },
    madad_who: () => ({ files: [{ ...james, why: "name" }, { ...people[5], why: "title" }], more: false }),
    madad_picked: () => picked,
    madad_pick: ({ call, file }) => { if (call === null) picked = file as string | null; else change((file as string | null) ?? undefined); },
    madad_before: ({ file }) => ({
      file: people.find(({ id }) => id === file), where: where && { ...where, tz: "Asia/Karachi" }, where_guess: where ? null : KARACHI, where_ask: !where, read: { done: 10, of: 10 },
      last_agreed: { id: "f_logo", topic: LOGO, by: "them", value: sar(900), proof: proof("logo", "them", DEC1, 640_000) }, open: open.filter(asWas).map(seen),
      which: two ? { topic_id: "t_site", topic: SITE, facts: [{ id: "f_site2", topic: SITE, value: sar(4500), proof: proof("site", "them", DEC22, 190_000) }, { id: "f_site1", topic: SITE, value: sar(5000), proof: proof("site", "them", DEC1, 872_000) }].map((one, n) => (n === 0 ? seen(one) : one)) } : null,
    }),
    madad_which: () => void (two = false),
    madad_where: () => ({ choices: { cities: [{ id: "karachi", country: "PK", names: KARACHI.city_names }], countries: [{ id: "PK", names: KARACHI.country_names }] } }),
    madad_where_set: () => void (where = KARACHI),
    madad_answer: ({ fact, answer }) => void (answered[fact as string] = { right: "right", fix: "fixed", not_important: "not_important" }[(answer as { answer: "right" }).answer]),
    madad_after: () => {
      if (has.includes("gone")) return refuse("not_found", 404);
      if (has.includes("nothing")) return { kept: false, state: "ready", file: null, steps: [], open: [], learned: [] };
      if (!has.includes("reading") && !has.includes("read")) return refuse("not_yet");
      const learned = [
        { id: "f_support", topic: SUPPORT, kind: "price", by: "me", yes_by: "them", value: sar(300), status: "accepted", proof: proof("support", "them", DEC22, 302_000) },
        { id: "f_days", topic: DELIVERY, kind: "date", by: "me", yes_by: "them", value: { kind: "date", value: { day: 10, month: 1, year: 2027 } }, status: "accepted", proof: proof("days", "them", DEC22, 411_000) },
      ].map((one) => ({ ...seen(one), answer: answered[one.id] }));
      return {
        kept: true, state: has.includes("reading") ? "reading" : "ready", file: shared || has.includes("nobody") ? null : james, private: has.includes("private"),
        steps: [{ what: "promise", id: "s_contract", topic: CONTRACT, by: "me", due: "2026-12-27", late: false, times: 1, proof: proof("send", "me", DEC22, 540_000) }].filter(asWas).map(seen),
        open: [{ what: "offer", id: "o_hosting", topic: HOSTING, by: "me", value: sar(1200), proof: proof("logo", "me", DEC22, 498_000) }].filter(asWas).map(seen),
        learned: has.includes("reading") ? learned.slice(0, 1) : learned,
      };
    },
    madad_filing: () => (shared ? { id: 1, file: james.id, was: null, people: 3, link: false } : null),
    madad_open_recording: () => undefined,
    madad_file_now: () => { shared = false; return true; },
  };
}
