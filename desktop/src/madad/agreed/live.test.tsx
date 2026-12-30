import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { SavedCard } from "../../lib/ipc";
import { callsOf, fail, flushAsync, resetTauriMock, respond, respondAll, respondWith } from "../../test/tauri";
import { SideOf, stopHearing, type SidePanelOf } from "../side";
import type { Agreed, AgreedItem, CallEvent, CallState, CardValue, Proof } from "../store/events";
import { LineStoreProvider, useCall } from "../store/hooks";
import { createLineStore } from "../store/lineStore";
import { callState } from "../store/testCall";
import { word, type WindowLang } from "../words";
import { drawCard } from "./drawCard";
import { LOOK_EVERY_MS, pageAnswer, SAVE_EVERY_MS, WENT_MS } from "./sendCard";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);
// jsdom draws nothing. What stands on the picture has its own tests (agreed.test.tsx).
vi.mock("./drawCard", () => ({ drawCard: vi.fn() }));

const PICTURE = new Blob(["a picture"], { type: "image/png" });
beforeEach(() => {
  resetTauriMock();
  respondAll({ madad_hear_ready: { cannot: "off", levels: [] }, madad_hear_stop: undefined, madad_card: null });
  vi.mocked(drawCard).mockReset().mockResolvedValue(PICTURE);
  Object.assign(URL, { createObjectURL: () => "blob:card", revokeObjectURL: () => {} });
});
afterEach(async () => { vi.useRealTimers(); cleanup(); await stopHearing(); });

const plain = (text: string | null | undefined) => text?.replace(/[\u2066-\u2069]/g, "").replace(/\s+/g, " ").trim();
const FILE = "p_james";
const names = (text: string) => ({ en: text, ar: text, ur: text });
const sar = (value: number): CardValue => ({ kind: "amount", value, unit: "SAR" });
const said = (by: "me" | "them", quote = "Four thousand."): Proof => ({ kind: "this_call", line_id: `${by}-1`, start_ms: 1000, end_ms: 2000, said_by: by, quote, quote_lang: "en" });
type OfferState = NonNullable<AgreedItem["offer"]>["state"];
const item = (value: number, state: OfferState | "deal", by: "me" | "them" = "me"): AgreedItem => ({
  id: "ag-1", version: state === "deal" ? 1 : 0, topic: { id: "t", names: names("Website") },
  ...(state === "deal" ? { deal: { value: sar(value), proof: [said("them")] } } : { offer: { value: sar(value), by, state, proof: [said(by)] } }),
});
const AT = "2026-12-25T11:11:43+03:00";
const deals = {
  draft: { state: "draft", items: [item(4000, "proposed")], file_id: FILE },
  reading: { state: "reading_back", items: [item(4000, "read_back")], file_id: FILE },
  waiting: { state: "waiting_them", items: [item(4000, "yes_me")], file_id: FILE },
  agreed: { state: "agreed", agreed_at: AT, items: [item(4000, "deal")], file_id: FILE },
} satisfies Record<string, Agreed>;
const line = (id: string, start_ms: number, facts: object[] = [], more = {}) => ({ line: { id, side: id.split("-")[0], n: 1, rev: 1, state: "settled", start_ms, end_ms: start_ms + 900, lang: "en", ears: 2, heard: { text: "Words" }, shown: { text: "Words", from: "ear1" }, facts, ...more } });
const yesno = (value: "yes" | "no") => ({ id: "f", kind: "yesno", state: "clear", value, at: [0, 5], sound: [0, 900] });

const saved = (more: Partial<SavedCard> = {}, page: Partial<SavedCard["page"]> = {}): SavedCard => ({
  agreement: "01J00000000000000000000000", version: 1, langs: ["en"], agreed_at: "2026-12-25T08:11:43.000000Z", taken_back: false, ...more,
  page: { state: null, sent: null, first_yes: null, answers: [], ...page },
});
const SENT = { state: "open", sent: { version: 1, at: "2026-12-25T08:20:00+00:00" } } as const;
const URL_OF_CARD = "https://agreed.example/a/7F3K";

/** The panel as the window has it: the tab, what stands in the place of an opened proof, and the bottom bar's button. */
function start(given: Partial<SidePanelOf> & { lang?: WindowLang } = {}) {
  let paint: (now: number) => void = () => {};
  let shown_ms = 0;
  let [call, seq] = ["c_1", 0];
  const store = createLineStore({ clock: { now: () => 0, later: () => {}, frame: (run) => { paint = run; } } });
  const send = vi.fn((_command: string, _data: object) => "k-1");
  const Side = (props: Partial<SidePanelOf>) => (
    <SideOf lang="en" digits="latin" assistant="Madad" call={useCall()} them="James" live privacy="private" ask={null} send={send as SidePanelOf["send"]} {...given} {...props}>
      {({ panel, proof, open, readBack }) => (
        <>
          <div data-testid="tab">{panel("agreed")}</div>
          <div data-testid="over" data-id={proof?.id === "agreed" ? "deal" : proof ? "proof" : ""}>{proof?.body}</div>
          <button type="button" onClick={() => open({ kind: "document", document_id: "d", name: "Offer.pdf", quote: "5,000", quote_lang: "en" } as unknown as Proof)}>Open the offer</button>
          <button type="button" disabled={!readBack} onClick={() => readBack?.()}>Read back</button>
        </>
      )}
    </SideOf>
  );
  const page = (props: Partial<SidePanelOf>) => <LineStoreProvider value={store}><Side {...props} /></LineStoreProvider>;
  const view = render(page({}));
  const say = (type: CallEvent["type"], data: unknown) => act(() => {
    seq += 1;
    store.push({ v: 1, seq, type, call, at_ms: seq * 1000, data } as CallEvent);
    paint((shown_ms += 1000));
  });
  return { send, say, show: (props: Partial<SidePanelOf>) => view.rerender(page(props)), next: (id: string) => { [call, seq] = [id, 0]; }, unmount: view.unmount };
}
const state = (more: Partial<CallState> = {}): CallState => ({ ...callState, sides: { me: { lang: "ur" }, them: { lang: "en" } }, file_id: FILE, ...more });
const tab = () => within(screen.getByTestId("tab"));
const over = () => within(screen.getByTestId("over"));
/** Numbers stand in a part of their own, so whole sentences are read from the page and not from one element. */
const reads = (id: "tab" | "over") => plain(screen.getByTestId(id).textContent);
/** Why it is not agreed, as one sees it; a screen reader hears it from a line of its own. */
const why = (id: "tab" | "over") => plain(screen.getByTestId(id).querySelector(".mdg-why")?.textContent) ?? "";
const stands = () => screen.getByTestId("over").dataset.id;
const press = (name: string) => fireEvent.click(screen.getByRole("button", { name }));
const button = (lang: "en" | "ar" | "ur" = "en") => tab().getByRole("button", { name: word("L.wa", lang) });
/** What a greyed button says about itself. */
const reason = (of: HTMLElement) => document.getElementById(of.getAttribute("aria-describedby") ?? "")?.textContent ?? null;

describe("the read back in the real call", () => {
  it("starts with a press, opens its page over everything, and sends one command for each step", () => {
    const { send, say } = start();
    expect(screen.getByRole("button", { name: "Read back" }).hasAttribute("disabled")).toBe(true);
    say("call.state", state());
    say("agreed.changed", deals.draft);
    expect(reads("tab")).toContain("4,000 SAR");
    expect(stands()).toBe("");
    press("Read back");
    expect(send.mock.calls).toEqual([["agreed.read_back", {}]]);
    // Nothing is painted for the press: the points are still open.
    expect(over().queryByRole("button", { name: "I said it" })).toBeNull();

    say("agreed.changed", deals.reading);
    fireEvent.click(over().getByRole("button", { name: "I said it" }));
    say("agreed.changed", deals.waiting);
    // Two ears listen, so the yes is not our user's to give.
    expect(over().queryByRole("button", { name: "I heard the yes" })).toBeNull();
    expect(send.mock.calls.slice(1)).toEqual([["agreed.i_said_it", {}]]);
    say("agreed.changed", deals.agreed);
    // What came of it stays until our user closes it.
    expect(reads("over")).toMatch(/Both sides said yes at 11:11 AM\.(?! Saved)/);
    fireEvent.click(over().getByRole("button", { name: "Close this page" }));
    expect(stands()).toBe("");
    expect(tab().getAllByText("Agreed").length).toBeGreaterThan(0);
  });

  it("opens the page and starts nothing when no point is open, or while one runs", () => {
    const { send, say } = start();
    say("call.state", state());
    press("Read back");
    expect(stands()).toBe("deal");
    expect(over().getByText(word("window.emptyAgreed", "en"))).toBeTruthy();
    say("agreed.changed", deals.agreed);
    press("Read back");
    say("agreed.changed", deals.reading);
    fireEvent.click(over().getByRole("button", { name: "Close this page" }));
    expect(stands()).toBe("");
    press("Read back");
    expect(stands()).toBe("deal");
    expect(send).not.toHaveBeenCalled();
  });

  it("lets our user say that the yes came only while nobody else can hear it", () => {
    const { send, say } = start();
    say("call.state", state({ checks: "paused" }));
    say("agreed.changed", deals.waiting);
    fireEvent.click(over().getByRole("button", { name: "I heard the yes" }));
    expect(send.mock.calls).toEqual([["agreed.they_said_yes", {}]]);
    say("call.state", state());
    expect(over().queryByRole("button", { name: "I heard the yes" })).toBeNull();
  });

  it("stops without a reason, and its page goes with it", () => {
    const { send, say } = start();
    say("call.state", state());
    say("line.settled", line("them-1", 1000));
    say("agreed.changed", deals.waiting);
    say("line.settled", line("them-2", 5000));
    fireEvent.click(over().getByRole("button", { name: "Stop reading back" }));
    expect(send.mock.calls).toEqual([["agreed.stop", {}]]);
    expect(stands()).toBe("deal");
    say("agreed.changed", deals.draft);
    expect(stands()).toBe("");
    expect(why("tab")).toBe("");
  });

  it("says why there was no yes, from what they said after our user, and the page stays for it", () => {
    const { say } = start();
    say("call.state", state());
    // An older no is about something else.
    say("line.settled", line("them-1", 1000, [yesno("no")]));
    say("agreed.changed", deals.waiting);
    say("agreed.changed", deals.draft);
    expect(why("tab")).toBe("");

    say("agreed.changed", deals.waiting);
    say("line.settled", line("them-2", 5000, [yesno("no")]));
    say("agreed.changed", deals.draft);
    expect(stands()).toBe("deal");
    expect(why("over")).toMatch(/said no\./);
    // The reason stands until the next one starts.
    say("agreed.changed", { ...deals.draft, items: [item(4000, "proposed"), { ...item(1, "proposed"), id: "ag-2" }] });
    expect(why("over")).toMatch(/said no\./);
    say("agreed.changed", deals.reading);
    say("agreed.changed", deals.draft);
    expect(why("tab")).toBe("");
  });

  it("says that something changed when a deal has gone, and not for a new offer beside it", () => {
    const { say } = start();
    say("call.state", state());
    say("agreed.changed", deals.agreed);
    const offer = item(3000, "proposed", "them").offer;
    say("agreed.changed", { ...deals.draft, items: [{ ...item(4000, "deal"), offer }] });
    expect(why("tab")).toBe("");
    say("agreed.changed", deals.agreed);
    say("agreed.changed", deals.draft);
    expect(why("tab")).toMatch(/What was heard has changed/);
  });

  it("goes before an opened proof, which comes back when it closes; a proof opened later goes before it", () => {
    const { say } = start();
    say("call.state", state());
    say("agreed.changed", deals.draft);
    press("Open the offer");
    expect(stands()).toBe("proof");
    say("agreed.changed", deals.reading);
    expect(stands()).toBe("deal");
    press("Open the offer");
    expect(stands()).toBe("proof");
    fireEvent.click(over().getByRole("button", { name: "Close the proof" }));
    expect(stands()).toBe("deal");

    press("Open the offer");
    press("Read back");
    expect(stands()).toBe("deal");
    fireEvent.click(over().getByRole("button", { name: "Stop reading back" }));
    say("agreed.changed", deals.draft);
    expect(stands()).toBe("proof");
  });

  it("keeps the keyboard on its page when the button that was pressed has gone", () => {
    const { say } = start();
    say("call.state", state());
    say("agreed.changed", deals.reading);
    const own = over().getByRole("button", { name: "I said it" });
    act(() => own.focus());
    say("agreed.changed", deals.waiting);
    expect(screen.getByTestId("over").contains(document.activeElement)).toBe(true);
    // The keyboard somewhere else stays there.
    act(() => screen.getByRole("button", { name: "Read back" }).focus());
    say("agreed.changed", deals.agreed);
    expect(document.activeElement).toBe(screen.getByRole("button", { name: "Read back" }));
  });

  it("takes a point out, and takes no press once the call has ended", () => {
    const { send, say, show } = start();
    say("call.state", state());
    say("agreed.changed", deals.draft);
    fireEvent.click(tab().getByRole("button", { name: /^Take out/ }));
    expect(send.mock.calls).toEqual([["agreed.remove", { item_id: "ag-1" }]]);
    show({ live: false });
    expect(tab().queryByRole("button", { name: /^Take out/ })).toBeNull();
    expect(screen.getByRole("button", { name: "Read back" }).hasAttribute("disabled")).toBe(true);
  });

  it("shows nothing of another person's deal, and nothing of this one in the next call", () => {
    const { say, next } = start();
    say("call.state", state());
    say("agreed.changed", deals.reading);
    expect(stands()).toBe("deal");
    say("call.state", state({ file_id: "p_other" }));
    expect([stands(), screen.getByTestId("tab").textContent]).toEqual(["", ""]);
    say("call.state", state());
    say("agreed.changed", deals.reading);
    next("c_2");
    say("call.state", state());
    expect([stands(), screen.getByTestId("tab").textContent]).toEqual(["", ""]);
  });
});

describe("the card for the client", () => {
  /** Both said yes, and the server has it. */
  async function agreed(given: Parameters<typeof start>[0] = {}) {
    const page = start(given);
    page.say("call.state", state());
    page.say("agreed.changed", deals.agreed);
    await act(flushAsync);
    return page;
  }

  it("waits until the server has it, says so, and calls it saved only then", async () => {
    vi.useFakeTimers();
    await agreed();
    expect(callsOf("madad_card")).toEqual([{ call: "c_1" }]);
    expect(reason(button())).toBe("You can send it as soon as it is saved.");
    // It stands under the button for everybody, not only for a mouse on it.
    expect(tab().getByText("You can send it as soon as it is saved.").closest("[role=tooltip]")).toBeNull();
    fireEvent.click(button());
    expect(callsOf("madad_card_link")).toEqual([]);
    expect(reads("tab")).not.toContain("Saved in the file");
    respond("madad_card", saved());
    await act(async () => { await vi.advanceTimersByTimeAsync(SAVE_EVERY_MS); });
    expect(reason(button())).toBeNull();
    expect(reads("tab")).toContain("Both sides said yes at 11:11 AM. Saved in the file of James.");
    // Now it is only looked at for the client's answer.
    const looks = callsOf("madad_card").length;
    await act(async () => { await vi.advanceTimersByTimeAsync(LOOK_EVERY_MS - 1); });
    expect(callsOf("madad_card")).toHaveLength(looks);
    await act(async () => { await vi.advanceTimersByTimeAsync(1); });
    expect(callsOf("madad_card")).toHaveLength(looks + 1);
  });

  it("never sends a version before the one that our user sees", async () => {
    respond("madad_card", saved());
    const { say } = await agreed();
    expect(reason(button())).toBeNull();
    say("agreed.changed", { ...deals.agreed, agreed_at: "2026-12-25T11:14:00+03:00", items: [item(4500, "deal")] });
    await act(flushAsync);
    expect(reason(button())).not.toBeNull();
    respond("madad_card", saved({ version: 2, agreed_at: "2026-12-25T08:14:00.000000Z" }));
    await act(async () => { window.dispatchEvent(new Event("focus")); await flushAsync(); });
    expect(reason(button())).toBeNull();
    // A yes to the same words again makes no new version, so the older moment is this one's.
    say("agreed.changed", { ...deals.agreed, agreed_at: "2026-12-25T11:16:00+03:00", items: [item(4500, "deal")] });
    await act(flushAsync);
    expect(reason(button())).toBeNull();
    // Taken back at the server: what stands here is not saved.
    respond("madad_card", saved({ version: 2, agreed_at: "2026-12-25T08:16:00.000000Z", taken_back: true }));
    await act(async () => { window.dispatchEvent(new Event("focus")); await flushAsync(); });
    expect(reason(button())).not.toBeNull();
  });

  it("waits for the next version when a point was taken out after the yes, and then sends that one", async () => {
    const both = [item(4000, "deal"), { ...item(300, "deal"), id: "hosting", topic: { id: "hosting", names: names("Hosting") } }];
    respond("madad_card", null);
    const { say } = await agreed();
    say("agreed.changed", { ...deals.agreed, items: both });
    respond("madad_card", saved());
    await act(async () => { window.dispatchEvent(new Event("focus")); await flushAsync(); });
    expect(reason(button())).toBeNull();
    // The time of the yes stays. What is saved still has the point that is out.
    say("agreed.changed", { ...deals.agreed, items: both.slice(0, 1) });
    await act(flushAsync);
    expect(reason(button())).toBe("You can send it as soon as it is saved.");
    fireEvent.click(button());
    expect(callsOf("madad_card_link")).toEqual([]);
    respond("madad_card", saved({ agreement: "01J00000000000000000000001", version: 2 }));
    await act(async () => { window.dispatchEvent(new Event("focus")); await flushAsync(); });
    expect(reason(button())).toBeNull();
  });

  it("stays saved while a point that nobody said a value for comes or goes", async () => {
    respond("madad_card", saved());
    const { say } = await agreed();
    const open = { id: "ag-2", version: 0, topic: { id: "hosting", names: names("Hosting") } };
    for (const items of [[item(4000, "deal")], [item(4000, "deal"), open], [open, item(4000, "deal")], [item(4000, "deal")]]) {
      say("agreed.changed", { ...deals.agreed, items });
      await act(async () => { window.dispatchEvent(new Event("focus")); await flushAsync(); });
      expect(reason(button())).toBeNull();
      expect(reads("tab")).toContain("Saved in the file of James.");
    }
  });

  it("opens WhatsApp with the picture and the text, the link at its end, and says what is left to do", async () => {
    respond("madad_card", saved());
    respond("madad_card_link", URL_OF_CARD);
    respond("madad_card_share", { kind: "paste", keys: "⌘V" });
    await agreed();
    fireEvent.click(button());
    respond("madad_card", saved({}, SENT));
    await waitFor(() => expect(callsOf("madad_card_share")).toHaveLength(1));
    await act(flushAsync);
    const [{ agreement, press: id }] = callsOf("madad_card_link") as { agreement: string; press: string }[];
    expect(agreement).toBe(saved().agreement);
    expect(id).toMatch(/^[\w-]{1,64}$/);
    const [{ picture, day, text }] = callsOf("madad_card_share") as { picture: string; day: string; text: string }[];
    expect(atob(picture)).toBe("a picture");
    expect([day, text]).toEqual(["2026-12-25", `Hi James. This is what we agreed on Friday 25 December. Please open it and tap “Yes, this is right”.\n${URL_OF_CARD}`]);
    await waitFor(() => expect(reads("tab")).toContain("WhatsApp is open with the text. Press ⌘V there to add the picture, then send it."));
    // Our user still has to press send there, and nobody ever knows whether they did.
    expect(tab().getByText("The link is ready. No answer yet.")).toBeTruthy();
    expect(tab().queryByText(/The card is sent/)).toBeNull();
  });

  it("brings what came of the press into sight: it grows under the button, where the page may end", async () => {
    const before = Element.prototype.scrollIntoView;
    const shown: string[] = [];
    Element.prototype.scrollIntoView = function (this: Element) { shown.push(this.textContent ?? ""); };
    try {
      respond("madad_card", saved());
      respond("madad_card_link", URL_OF_CARD);
      respond("madad_card_share", { kind: "text" });
      await agreed();
      expect(shown).toEqual([]);
      respondWith("madad_card_share", () => { respond("madad_card", saved({}, SENT)); return { kind: "text" }; });
      await act(async () => { fireEvent.click(button()); await flushAsync(); });
      await waitFor(() => expect(shown.at(-1)).toMatch(/Pick the chat and press send there\..*The link is ready\. No answer yet\./));
    } finally { Element.prototype.scrollIntoView = before; }
  });

  it("says that it was sent only when the system says so, and never because time went by", async () => {
    respond("madad_card", saved());
    respond("madad_card_link", URL_OF_CARD);
    respond("madad_card_share", { kind: "text" });
    vi.mocked(drawCard).mockResolvedValue(null);
    await agreed();
    expect(tab().getByText(word("agreed.noPicture", "en"))).toBeTruthy();
    vi.useFakeTimers();
    respondWith("madad_card_share", () => { respond("madad_card", saved({}, SENT)); return { kind: "text" }; });
    await act(async () => { fireEvent.click(button()); await flushAsync(); });
    expect(callsOf("madad_card_share")[0].picture).toBeNull();
    expect(tab().getByText(/Pick the chat and press send there/)).toBeTruthy();
    await act(async () => { await vi.advanceTimersByTimeAsync(WENT_MS); });
    expect(tab().queryByText(/Pick the chat/)).toBeNull();
    expect(tab().queryByText(/The card is sent/)).toBeNull();
    expect(tab().getByText("The link is ready. No answer yet.")).toBeTruthy();
    respond("madad_card_share", { kind: "shared" });
    await act(async () => { fireEvent.click(button()); await flushAsync(); });
    expect(tab().getByText("The card is sent. No answer yet.")).toBeTruthy();
  });

  it("calls nothing sent when our user closed the share, and uses the same link for the next press", async () => {
    respond("madad_card", saved());
    respondWith("madad_card_link", () => { respond("madad_card", saved({}, SENT)); return URL_OF_CARD; });
    respond("madad_card_share", { kind: "cancelled" });
    vi.mocked(drawCard).mockResolvedValue(null);
    await agreed();
    await act(async () => { fireEvent.click(button()); await flushAsync(); });
    expect(tab().queryByText(/The card is sent/)).toBeNull();
    expect(button().className).toMatch(/--main\b/);
    // The link is open all the same, so it can be taken back.
    expect(tab().getByRole("button", { name: "Take the link back" })).toBeTruthy();
    respond("madad_card_share", { kind: "shared" });
    await act(async () => { fireEvent.click(button()); await flushAsync(); });
    expect(callsOf("madad_card_link")).toHaveLength(1);
    expect(callsOf("madad_card_share").map(({ text }) => String(text).endsWith(URL_OF_CARD))).toEqual([true, true]);
    expect(tab().getByText("The card is sent. No answer yet.")).toBeTruthy();
    expect(button().className).toMatch(/--outlined\b/);
    // That one is out: the next press makes its own.
    await act(async () => { fireEvent.click(button()); await flushAsync(); });
    expect(callsOf("madad_card_link")).toHaveLength(2);
  });

  const SENT_WORDS = { en: "The card is sent", ar: "أُرسلت البطاقة", ur: "کارڈ بھیج دیا گیا" } as const;
  it.each(["en", "ar", "ur"] as const)("never says that a card was sent when nobody knows it: %s", async (lang) => {
    vi.mocked(drawCard).mockResolvedValue(null);
    const now = () => reads("tab") ?? "";
    const ready = word("agreed.pageReady", lang);
    expect(word("agreed.pageSent", lang)).toContain(SENT_WORDS[lang]);
    // After a new start of the app: a link was made for this version, and the share was closed before.
    respond("madad_card", saved({}, SENT));
    respond("madad_card_link", URL_OF_CARD);
    const { say, unmount } = await agreed({ lang });
    expect([now().includes(ready), now().includes(SENT_WORDS[lang])]).toEqual([true, false]);
    // The first version is out for sure, and the share of the next card is closed: the second version, and then a new agreement after
    // that one was taken back, which is version 1 again.
    respond("madad_card_share", { kind: "shared" });
    await act(async () => { fireEvent.click(button(lang)); await flushAsync(); });
    expect(now()).toContain(SENT_WORDS[lang]);
    respond("madad_card_share", { kind: "cancelled" });
    for (const [minute, value, card, version] of [["14", 4500, {}, 2], ["16", 4700, { agreement: "01JGAGREEMENTTWO0000000000" }, 1]] as const) {
      respond("madad_card", saved({ ...card, version, agreed_at: `2026-12-25T08:${minute}:00.000000Z` }, { ...SENT, sent: { ...SENT.sent, version } }));
      say("agreed.changed", { ...deals.agreed, agreed_at: `2026-12-25T11:${minute}:00+03:00`, items: [item(value, "deal")] });
      await act(flushAsync);
      await act(async () => { fireEvent.click(button(lang)); await flushAsync(); });
      expect([minute, now().includes(ready), now().includes(SENT_WORDS[lang])]).toEqual([minute, true, false]);
    }
    expect(callsOf("madad_card_share")).toHaveLength(3);
    unmount();
  });

  const YES_TO_1 = { ...SENT, first_yes: { version: 1, at: "2026-12-25T08:30:00+00:00" }, answers: [{ version: 1, answer: "yes" as const, words: null, at: "2026-12-25T08:30:00+00:00" }] };
  const SECOND = { ...deals.agreed, agreed_at: "2026-12-25T11:14:00+03:00", items: [item(4500, "deal")] };
  const ofPage = () => plain(screen.getByTestId("tab").querySelector(".mdg-answer")?.textContent) ?? "";
  const again = () => act(async () => { window.dispatchEvent(new Event("focus")); await flushAsync(); });

  it.each(["in the same call", "in a later call"])("takes a yes for the version that got it: the next one, made %s, is still to be sent", async (where) => {
    respond("madad_card", saved({}, YES_TO_1));
    const { say, next } = await agreed();
    expect(button().className).toMatch(/--outlined\b/);
    if (where === "in a later call") { next("c_2"); say("call.state", state()); }
    say("agreed.changed", SECOND);
    await act(flushAsync);
    // Not saved yet: it cannot be sent, and nothing says that it was.
    expect([reason(button()), button().className]).toEqual(["You can send it as soon as it is saved.", expect.stringMatching(/--outlined\b/)]);
    respond("madad_card", saved({ version: 2, agreed_at: "2026-12-25T08:14:00.000000Z" }, YES_TO_1));
    await again();
    expect([reason(button()), button().className]).toEqual([null, expect.stringMatching(/--main\b/)]);
    // What came back stands there with the number of its version.
    expect(ofPage()).toMatch(/Confirmed on the page.*Version 1 /);
    // Its own yes counts.
    respond("madad_card", saved({ version: 2, agreed_at: "2026-12-25T08:14:00.000000Z" }, { ...YES_TO_1, sent: { version: 2, at: SENT.sent.at }, answers: [{ ...YES_TO_1.answers[0], version: 2 }, ...YES_TO_1.answers] }));
    await again();
    expect(ofPage()).toMatch(/Confirmed on the page.*Version 2 /);
    expect(button().className).toMatch(/--outlined\b/);
  });

  it("says what to do in WhatsApp for the version that was opened there, and only until an answer comes to it", async () => {
    respond("madad_card", saved());
    respondWith("madad_card_link", () => { respond("madad_card", saved({}, SENT)); return URL_OF_CARD; });
    respond("madad_card_share", { kind: "text" });
    vi.mocked(drawCard).mockResolvedValue(null);
    const { say } = await agreed();
    const told = () => tab().queryByText(/Pick the chat and press send there/) !== null;
    const send = () => act(async () => { fireEvent.click(button()); await flushAsync(); });
    await send();
    expect([told(), button().className]).toEqual([true, expect.stringMatching(/--outlined\b/)]);
    // Another version is on the screen: not yet saved, and then saved.
    say("agreed.changed", SECOND);
    await act(flushAsync);
    expect(told()).toBe(false);
    const second = (page: Partial<SavedCard["page"]>) => respond("madad_card", saved({ version: 2, agreed_at: "2026-12-25T08:14:00.000000Z" }, page));
    second(SENT);
    await again();
    expect([told(), button().className]).toEqual([false, expect.stringMatching(/--main\b/)]);
    const sent = { ...SENT, sent: { version: 2, at: SENT.sent.at } };
    respondWith("madad_card_link", () => { second(sent); return URL_OF_CARD; });
    await send();
    expect(told()).toBe(true);
    respond("madad_card_link", URL_OF_CARD);
    // Somebody pressed there, so nobody has to pick the chat any more.
    const no = { version: 2, answer: "different" as const, words: "We said 40%.", at: "2026-12-25T13:20:00+00:00" };
    second({ ...sent, answers: [no] });
    await again();
    expect([told(), reads("tab")!.includes("We said 40%.")]).toEqual([false, true]);
    // The same card once more: the words are of this press.
    await send();
    expect(told()).toBe(true);
    second({ ...sent, answers: [{ ...no, answer: "yes", words: null, at: "2026-12-25T13:25:00+00:00" }, no] });
    await again();
    expect(told()).toBe(false);
  });

  it("says that it did not work, and the button can be pressed again", async () => {
    respond("madad_card", saved());
    fail("madad_card_link", "no connection to 10.0.0.1");
    await agreed();
    await act(async () => { fireEvent.click(button()); await flushAsync(); });
    expect(tab().getByRole("region", { name: "Send on WhatsApp" }).textContent).toContain("That did not work. Please try again.");
    expect(screen.getByTestId("tab").textContent).not.toContain("10.0.0.1");
    expect(button().getAttribute("aria-disabled")).toBeNull();
  });

  it("shows what came back from the page and takes the link back", async () => {
    respond("madad_card", saved({}, { ...SENT, answers: [{ version: 1, answer: "different", words: "We said 40%.", at: "2026-12-25T13:20:00+00:00" }] }));
    respondWith("madad_card_take_back", () => { respond("madad_card", saved({}, { ...SENT, state: "taken_back" })); return undefined; });
    await agreed();
    expect(reads("tab")).toContain("We said 40%.");
    // Whoever has the link wrote it: nobody's name stands there.
    expect(tab().getByText("Written on the page by someone with the link")).toBeTruthy();
    await act(async () => { fireEvent.click(tab().getByRole("button", { name: "Take the link back" })); await flushAsync(); });
    expect(callsOf("madad_card_take_back")).toEqual([{ agreement: saved().agreement }]);
    expect(tab().getByText(/You took the link back/)).toBeTruthy();
    expect(reads("tab")).not.toContain("We said 40%.");
  });

  it.each(["en", "ar", "ur"] as const)("names nobody as the one who confirmed, for anybody with the link could have pressed: %s", async (lang) => {
    const at = "2026-12-25T08:30:00+00:00";
    for (const [answer, words, says] of [["yes", null, "agreed.pageYes"], ["different", "We said 40%.", "agreed.pageWrote"]] as const) {
      respond("madad_card", saved({}, { ...SENT, first_yes: answer === "yes" ? { version: 1, at } : null, answers: [{ version: 1, answer, words, at }] }));
      const { unmount } = await agreed({ lang });
      const text = plain(screen.getByTestId("tab").querySelector(".mdg-answer")?.textContent);
      expect(text).toContain(word(says, lang));
      expect(text).toContain(word("agreed.pageVersion", lang, { n: 1 }));
      expect(text).not.toContain("James");
      unmount();
    }
  });

  it("keeps an answer that comes late away from the next call", async () => {
    respond("madad_card", saved());
    respond("madad_card_link", URL_OF_CARD);
    let end = (_: unknown) => {};
    respondWith("madad_card_share", () => new Promise((done) => { end = done; }));
    vi.mocked(drawCard).mockResolvedValue(null);
    const { say, next } = await agreed();
    await act(async () => { fireEvent.click(button()); await flushAsync(); });
    expect(button().getAttribute("aria-busy")).toBe("true");
    fireEvent.click(button());
    expect(callsOf("madad_card_link")).toHaveLength(1);
    respond("madad_card", null);
    next("c_2");
    say("call.state", state());
    say("agreed.changed", deals.agreed);
    await act(async () => { end({ kind: "text" }); await flushAsync(); });
    expect(tab().queryByText(/Pick the chat/)).toBeNull();
    expect(reason(button())).toBe("You can send it as soon as it is saved.");
    expect(callsOf("madad_card").slice(-1)[0]).toEqual({ call: "c_2" });
  });

  it.each(["another deal", "another call"])("sends nothing when %s is on the screen before the link is there", async (what) => {
    respond("madad_card", saved());
    let end = (_: unknown) => {};
    respondWith("madad_card_link", () => new Promise((done) => { end = done; }));
    respond("madad_card_share", { kind: "shared" });
    const { say, next } = await agreed();
    await act(async () => { fireEvent.click(button()); await flushAsync(); });
    if (what === "another call") { next("c_2"); say("call.state", state()); }
    say("agreed.changed", { ...deals.agreed, agreed_at: "2026-12-25T11:14:00+03:00", items: [item(9900, "deal")] });
    await act(async () => { end(URL_OF_CARD); await flushAsync(); });
    // The picture is read in between.
    await act(() => new Promise((done) => setTimeout(done, 50)));
    expect(callsOf("madad_card_share")).toEqual([]);
    expect(Boolean(tab().queryByText("That did not work. Please try again."))).toBe(what === "another deal");
  });

  it("makes a new link for a new version, also when the last one reached nobody", async () => {
    respond("madad_card", saved());
    respondWith("madad_card_link", () => { respond("madad_card", saved({}, SENT)); return URL_OF_CARD; });
    respond("madad_card_share", { kind: "cancelled" });
    vi.mocked(drawCard).mockResolvedValue(null);
    const { say } = await agreed();
    await act(async () => { fireEvent.click(button()); await flushAsync(); });
    respond("madad_card", saved({ version: 2, agreed_at: "2026-12-25T08:14:00.000000Z" }, SENT));
    say("agreed.changed", { ...deals.agreed, agreed_at: "2026-12-25T11:14:00+03:00", items: [item(4500, "deal")] });
    await act(flushAsync);
    await act(async () => { fireEvent.click(button()); await flushAsync(); });
    expect(callsOf("madad_card_link")).toHaveLength(2);
  });

  it("asks nothing while nothing is agreed", async () => {
    const { say } = start();
    say("call.state", state());
    say("agreed.changed", deals.waiting);
    await act(flushAsync);
    expect(tab().queryByRole("button", { name: "Send on WhatsApp" })).toBeNull();
    expect([callsOf("madad_card"), vi.mocked(drawCard).mock.calls]).toEqual([[], []]);
  });
});

describe("what the client's page says", () => {
  const answer = (version: number, of: "yes" | "different", at: string) => ({ version, answer: of, words: of === "yes" ? null : "No", at });
  it("is of the version that was sent, the newest answer first, and a yes keeps its first time", () => {
    expect(pageAnswer(saved())).toBeNull();
    expect(pageAnswer(saved({}, { ...SENT, state: "ended" }))).toEqual({ state: "ended" });
    expect(pageAnswer(saved({}, { ...SENT, answers: [answer(9, "yes", "x")] }))).toEqual({ state: "ready", version: 1, at: SENT.sent.at });
    const both = [answer(1, "yes", "c"), answer(1, "different", "b"), answer(1, "yes", "a")];
    expect(pageAnswer(saved({}, { ...SENT, first_yes: { version: 1, at: "a" }, answers: both }))).toEqual({ state: "yes", version: 1, at: "a" });
    expect(pageAnswer(saved({}, { ...SENT, first_yes: { version: 1, at: "a" }, answers: both.slice(1) }))).toEqual({ state: "different", version: 1, at: "b", words: "No" });
    // An answer of a newer server is none that this app can show.
    expect(pageAnswer(saved({}, { ...SENT, answers: [{ version: 1, answer: "maybe", words: null, at: "d" }] }))).toMatchObject({ state: "ready" });
  });
});
