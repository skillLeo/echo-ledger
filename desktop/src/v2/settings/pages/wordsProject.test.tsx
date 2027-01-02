// Settings > Custom words, "Use terms from project": the chosen project gives its words, and it also gets every new
// recording from this computer (src-tauri/src/actions.rs, recording_project). Nobody meant those for the people with the
// project's share link, so the links show them only after a yes, which is asked for here while a link is open. The page says
// so under the field, in both languages and in both designs.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, fireEvent, render, screen } from "@testing-library/react";
import { resetLanguageForTests, setLanguage } from "../../../i18n";
import { makeSettings, makeStatus } from "../../../test/fixtures";
import { answerConfirm } from "../../../test/confirm";
import { callsOf, flushAsync, resetTauriMock, respond, respondWith } from "../../../test/tauri";
import { WordsPage } from "../../../views/main/AppSettings";
import { SettingsPagesV2 } from "./SettingsPagesV2";

vi.mock("@tauri-apps/api/core", async () => (await import("../../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../../test/tauri")).eventModule);

const SAYS = "New recordings made on this computer go into the project you choose here. Its share links show them only if you say so.";
/** A server from before the question: its links show everything that is in the project. */
const SAYS_OLDER = "New recordings made on this computer go into the project you choose here, and whoever can open its share link can open them too.";
const newDesign = async () => {
  render(<SettingsPagesV2 section={{ id: "words", seq: 1 }} onHome={vi.fn()} run={(fn) => fn().catch(() => undefined)} status={makeStatus({ platform: "windows" })} onUnpaired={vi.fn()} available={() => true} />);
  await act(flushAsync);
};

beforeEach(() => {
  resetTauriMock();
  respond("get_settings", makeSettings());
  respond("list_clients", { data: [] });
});
afterEach(() => resetLanguageForTests());

describe("Custom words says where new recordings go and who can open them", () => {
  it("in English", async () => {
    await newDesign();
    expect(screen.getByText(SAYS)).toBeVisible();
  });

  it("in Urdu, on a line of its own from the right", async () => {
    await act(() => setLanguage("ur", { root: false }));
    await newDesign();
    expect(screen.getByText("اس کمپیوٹر پر بننے والی نئی ریکارڈنگز یہاں چنے ہوئے پروجیکٹ میں جاتی ہیں۔ اس کے شیئر لنکس انہیں صرف تب دکھاتے ہیں جب آپ اجازت دیں۔")).toHaveAttribute("dir", "rtl");
  });

  it("in the classic design too, with the same words", async () => {
    render(<WordsPage settings={makeSettings()} patch={vi.fn().mockResolvedValue(true)} />);
    await act(flushAsync);
    expect(screen.getByText(SAYS)).toBeVisible();
  });

  it("as before with a server whose links show everything", async () => {
    respond("list_clients", { data: [{ id: "c1", name: "Acme" }] });
    await newDesign();
    expect(screen.getByText(SAYS_OLDER)).toBeVisible();
    expect(screen.queryByText(SAYS)).toBeNull();
  });
});

describe.each(["the new design", "the classic design"])("choosing a project whose share link is open, in %s", (design) => {
  const TITLE = "Show recordings that come in by themselves?";
  let open: { links: unknown[]; link_yes?: boolean; link_waits?: number; link_asks?: boolean } | null;
  let asked: ReturnType<typeof answerConfirm>;
  const patch = vi.fn().mockResolvedValue(true);
  const NAMES: Record<string, string> = { "": "None", c1: "Acme", c2: "Beta" };
  /** The new design's field is a button that opens a list, the classic one a native select. */
  const pick = (id: string) => {
    const field = screen.getByRole("combobox", { name: /^Use terms from project/ });
    if (design === "the classic design") return void fireEvent.change(field, { target: { value: id } });
    fireEvent.click(field);
    fireEvent.click(screen.getByRole("option", { name: NAMES[id] }));
  };
  const choose = async (...ids: string[]) => {
    if (design === "the new design") await newDesign();
    else render(<WordsPage settings={makeSettings()} patch={patch} />);
    await act(flushAsync);
    for (const id of ids) pick(id);
    await act(flushAsync);
    await act(flushAsync);
  };
  const saved = () => (design === "the new design" ? callsOf("update_settings").map((c) => c.patch) : patch.mock.calls.map(([p]) => p));

  beforeEach(() => {
    patch.mockClear();
    asked = answerConfirm();
    open = { links: [{ id: "l1" }], link_yes: false, link_waits: 0, link_asks: false };
    respond("list_clients", { data: [{ id: "c1", name: "Acme", link_yes: false }, { id: "c2", name: "Beta", link_yes: false }] });
    respondWith("update_settings", (a) => ({ ...makeSettings(), ...(a as { patch: object }).patch }));
    respondWith("project_members", () => (open ? { people: [], ...open } : Promise.reject({ code: "network", message: "No connection." })));
    respond("client_update", { data: { id: "c1", name: "Acme", link_yes: true } });
  });

  it.each([
    [0, `${TITLE} The project's share links then show every new one.`],
    [1, `${TITLE} The project's share links then show every new one, and also the one that is there now.`],
    [12, `${TITLE} The project's share links then show every new one, and also the 12 that are there now.`],
  ])("asks once with the number %i, and a yes is kept at the server", async (waits, question) => {
    open!.link_waits = waits;
    asked.mockReturnValue(true);
    await choose("c1");
    expect(saved()).toEqual([{ clientId: "c1" }]);
    expect(asked.mock.calls).toEqual([[question]]);
    expect(callsOf("client_update")).toEqual([{ id: "c1", patch: { link_yes: true } }]);
  });

  it("without a yes the project is chosen all the same, and nothing is said to the server", async () => {
    asked.mockReturnValue(false);
    await choose("c1");
    expect(saved()).toEqual([{ clientId: "c1" }]);
    expect(asked).toHaveBeenCalledTimes(1);
    expect(callsOf("client_update")).toEqual([]);
  });

  it.each<[string, () => void]>([
    ["no link is open", () => { open!.links = []; }],
    // The yes counts for the links of the project it was said for, and for no other's.
    ["only a link of the project above is open", () => { open!.links = [{ id: "l1", project: { id: "c9", name: "Above" } }]; }],
    ["the yes was said before", () => { open!.link_yes = true; }],
    ["the server is older", () => { open = { links: [{ id: "l1" }] }; }],
    ["there is no connection", () => { open = null; }],
  ])("asks nothing when %s, and says nothing of it", async (_why, so) => {
    so();
    await choose("c1");
    expect(saved()).toEqual([{ clientId: "c1" }]);
    expect(asked).not.toHaveBeenCalled();
    expect(callsOf("client_update")).toEqual([]);
    expect(screen.queryByRole("alert")).toBeNull();
  });

  it("asks while a link of its own is open, whatever else opens it", async () => {
    open!.links = [{ id: "l1", project: { id: "c9", name: "Above" } }, { id: "l2", project: null }];
    await choose("c1");
    expect(asked).toHaveBeenCalledTimes(1);
  });

  it("asks nothing for None", async () => {
    await choose("c1");
    asked.mockClear();
    pick("");
    await act(flushAsync);
    expect(saved()).toEqual([{ clientId: "c1" }, { clientId: null }]);
    expect(asked).not.toHaveBeenCalled();
    expect(callsOf("project_members")).toHaveLength(1);
  });

  it("asks only about the one that is chosen when the answers come", async () => {
    asked.mockReturnValue(true);
    await choose("c1", "c2");
    expect(saved()).toEqual([{ clientId: "c1" }, { clientId: "c2" }]);
    expect(asked).toHaveBeenCalledTimes(1);
    expect(callsOf("client_update")).toEqual([{ id: "c2", patch: { link_yes: true } }]);
  });

  it("says when a yes didn't get through: nothing is shown then", async () => {
    asked.mockReturnValue(true);
    respondWith("client_update", () => Promise.reject({ code: "network", message: "No connection." }));
    await choose("c1");
    expect(screen.getByRole("alert")).toHaveTextContent("No connection.");
  });
});
