import { act, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { resetLanguageForTests, setLanguage, t } from "../../i18n";
import type { ShareLineKind } from "../../lib/ipc";
import { setting } from "../../lib/settingsRegistry";
import { word } from "../words";
import { FrameView, type FrameViewProps, type Moment } from "./FrameView";
import { PRIVACY, type PrivacyKind } from "./privacy";
import { SmallBarView } from "./SmallBarView";
import { timeText } from "./clock";

const sizeTo = (width: number, height: number) => {
  Object.defineProperty(window, "innerWidth", { value: width, configurable: true });
  Object.defineProperty(window, "innerHeight", { value: height, configurable: true });
};
const base: FrameViewProps = {
  lang: "en", moment: "live", time: { ms: 256_000, running: false }, assistant: "Madad", file: { name: "James · Harbor Foods", about: "Client" }, them: "James", app: "Google Meet",
  privacy: "private", layout: "split", onLayout: () => {}, onAction: () => {}, captionsOn: true, ownButtons: true, children: <p>lines</p>, panel: (tab) => <p>panel {tab}</p>,
};
const draw = (props: Partial<FrameViewProps> = {}) => render(<FrameView {...base} {...props} />);
const button = (name: string | RegExp) => screen.getByRole("button", { name });

beforeEach(() => sizeTo(1440, 900));
afterEach(() => { vi.useRealTimers(); act(() => resetLanguageForTests()); });

describe("the call window's frame", () => {
  it("shows the state of the call in each moment", () => {
    const says: Record<Moment, string> = { before: "No call yet", live: "Recording", paused: "Paused", after: "Call ended" };
    for (const [moment, text] of Object.entries(says)) {
      const { unmount } = draw({ moment: moment as Moment });
      expect(screen.getByRole("banner").textContent).toContain(text);
      unmount();
    }
  });

  it("gives the page before a call the strip's room beside a call and in a low window, and takes it back with the call", () => {
    const strip = () => document.querySelector(".mdf-strip") !== null;
    for (const [width, height, room] of [[1440, 900, true], [1024, 700, true], [860, 620, false], [512, 350, false]] as const) {
      sizeTo(width, height);
      const { rerender, unmount } = draw({ moment: "before" });
      const before = strip();
      rerender(<FrameView {...base} moment="before" strip={() => <p>a card</p>} />);
      const card = strip();
      rerender(<FrameView {...base} />);
      expect([width, before, card, strip()]).toEqual([width, room, true, true]);
      unmount();
    }
    sizeTo(418, 860);
    draw({ moment: "before", sideView: true });
    expect(strip()).toBe(false);
  });

  it("keeps the keyboard when the call begins while somebody writes on the page before it, and takes it from no other place", () => {
    const page = <label>Goal<input /></label>;
    const lines = <><div role="region" aria-label="You" tabIndex={0} /><div role="region" aria-label="James" tabIndex={0} /></>;
    const { rerender } = draw({ moment: "before", children: page });
    screen.getByLabelText("Goal").focus();
    rerender(<FrameView {...base} moment="live">{lines}</FrameView>);
    expect(document.activeElement).toBe(screen.getByRole("region", { name: "James" }));
    // The page of the next call: nobody wrote in it.
    rerender(<FrameView {...base} moment="before">{page}</FrameView>);
    const adjust = button("Languages");
    adjust.focus();
    rerender(<FrameView {...base} moment="live">{lines}</FrameView>);
    expect(document.activeElement).toBe(button("Languages"));
    // Nothing to stand at yet: the middle itself.
    rerender(<FrameView {...base} moment="before">{page}</FrameView>);
    screen.getByLabelText("Goal").focus();
    rerender(<FrameView {...base} moment="live"><p>nothing yet</p></FrameView>);
    expect(document.activeElement).toBe(screen.getByRole("main"));
  });

  it("says why the call cannot start, before it says that a press does nothing yet, and starts nothing", () => {
    const onAction = vi.fn();
    const start = () => button("Start");
    const { rerender } = draw({ moment: "before", onAction, startReason: "Works when everybody said yes" });
    fireEvent.click(start());
    expect(start().getAttribute("aria-disabled")).toBe("true");
    expect(document.getElementById(start().getAttribute("aria-describedby")!)!.textContent).toBe("Works when everybody said yes");
    rerender(<FrameView {...base} moment="before" onAction={onAction} works={["mark"]} startReason="Works when everybody said yes" />);
    expect(document.getElementById(start().getAttribute("aria-describedby")!)!.textContent).toBe("Works when everybody said yes");
    expect(onAction).not.toHaveBeenCalled();
    rerender(<FrameView {...base} moment="before" onAction={onAction} startReason={null} />);
    fireEvent.click(start());
    expect(onAction.mock.calls).toEqual([["start"]]);
  });

  it("has the bottom bar of each moment, and never the parts that are not built", () => {
    const bar = () => within(screen.getByRole("contentinfo")).getAllByRole("button").map((b) => b.textContent);
    const during = ["Your voice", "Their voice", "Languages", "Captions", "Look at screen", "Mark", "Read back"];
    const { rerender } = draw();
    expect(bar()).toEqual([...during, "Pause", "Stop"]);
    rerender(<FrameView {...base} moment="paused" />);
    expect(bar()).toEqual([...during, "Resume", "Stop"]);
    rerender(<FrameView {...base} moment="before" />);
    expect(bar()).toEqual([...during, "Start"]);
    rerender(<FrameView {...base} moment="after" />);
    expect(bar()).toEqual(["Open recording", "Done"]);
  });

  it("has one strong button after a call: while the card is still to be sent, Done is the quieter one", () => {
    const done = () => screen.getByRole("button", { name: "Done" }).className;
    const { rerender } = render(<FrameView {...base} moment="after" toSend />);
    expect(done()).toMatch(/--outlined\b/);
    rerender(<FrameView {...base} moment="after" />);
    expect(done()).toMatch(/--main\b/);
  });

  it("reports each press, and closing is only ever 'close'", () => {
    const onAction = vi.fn();
    draw({ onAction });
    for (const name of ["Pause", "Stop", "Mark", "Read back", "Captions", "Adjust", "Small bar", "Make bigger", /^Close this window/]) fireEvent.click(button(name));
    expect(onAction.mock.calls.map(([a]) => a)).toEqual(["pause", "stop", "mark", "read_back", "captions", "adjust", "small_bar", "bigger", "close"]);
  });

  it("says on the X that the recording goes on, stays paused, or nothing at all when none runs", () => {
    const { rerender } = draw();
    expect(button("Close this window. Recording continues.")).toBeTruthy();
    rerender(<FrameView {...base} moment="paused" />);
    expect(button("Close this window. Recording stays paused.")).toBeTruthy();
    rerender(<FrameView {...base} moment="before" />);
    expect(button("Close this window")).toBeTruthy();
  });

  it("keeps a button that cannot work now reachable, with its reason, and a press does nothing", () => {
    const onAction = vi.fn();
    draw({ moment: "before", onAction });
    for (const name of ["Captions", "Look at screen", "Mark", "Read back"]) {
      const b = button(name);
      expect(b.getAttribute("aria-disabled")).toBe("true");
      expect(b.hasAttribute("disabled")).toBe(false);
      expect(document.getElementById(b.getAttribute("aria-describedby")!)!.textContent).toBe("Works when you are in a call");
      fireEvent.click(b);
    }
    expect(onAction).not.toHaveBeenCalled();
    fireEvent.click(button("Languages"));
    expect(onAction).toHaveBeenCalledWith("languages");
  });

  it("is green only when the core proved it private, and every other state says its own words", () => {
    const kinds: ShareLineKind[] = ["private", "not_checked", "may_show", "black_box", "remote_desktop", "could_not_hide", "visible"];
    for (const privacy of kinds) {
      const { container, unmount } = draw({ privacy });
      const sign = button(word(`window.privacy.${privacy}`, "en"));
      expect([sign.dataset.tone, container.querySelector<HTMLElement>(".mdf")!.dataset.edge]).toEqual(privacy === "private" ? ["private", "private"] : ["care", "care"]);
      unmount();
    }
  });

  it("says every warning in words in the narrow window too; only when all is well one word, or the lock, is enough", () => {
    const sign = () => document.querySelector<HTMLElement>(".mdf-sign[data-tone]")!;
    const kinds: ShareLineKind[] = ["not_checked", "may_show", "black_box", "remote_desktop", "could_not_hide", "visible"];
    const yes = <span className="mdf-sign-place"><button type="button">They said yes</button></span>;
    for (const lang of ["en", "ar", "ur"] as const) for (const width of [418, 360]) {
      sizeTo(width, 860);
      for (const privacy of kinds) {
        const { unmount } = draw({ privacy, lang, sideView: true, signs: yes });
        expect(sign().textContent).toBe(word(`window.privacy.${privacy}`, lang));
        unmount();
      }
      const { unmount } = draw({ lang, sideView: true, signs: yes });
      expect(sign().textContent).toBe(width === 418 ? word("side.private", lang) : "");
      expect(sign().getAttribute("aria-label")).toContain(word("window.privacy.private", lang));
      unmount();
    }
    draw({ sideView: true });
    expect(sign().textContent).toBe("Private");
  });

  it("says in the sign's pop-up where a computer is checked, by the names that stand there, and only while it has not been checked", async () => {
    const names = ["share_privacy", "share_privacy.check"].map((id) => setting(id)!.title);
    for (const app of ["en", "ur"] as const) {
      await act(() => setLanguage(app, { root: false }));
      const place = `${t("Check now")}: EchoLedger › ${["Settings", ...names].map((name) => t(name)).join(" › ")}`;
      for (const [width, height] of [[1101, 719], [418, 860]] as const) for (const privacy of Object.keys(PRIVACY) as PrivacyKind[]) {
        sizeTo(width, height);
        const { container, unmount } = draw({ privacy, lang: app, sideView: width === 418 });
        fireEvent.click(container.querySelector(".mdf-sign[data-tone]")!);
        const says = [...screen.getByRole("dialog").querySelectorAll("p")].map((p) => p.textContent);
        expect(says, `${app} ${width} ${privacy}`).toEqual(privacy === "not_checked" ? [place] : []);
        unmount();
      }
    }
  });

  it("says once what a pause means, in every form of the window, and Resume is its strong button", () => {
    const strong = (name: string) => button(name).classList.contains("mdf-bar-button--main");
    for (const [width, height, sideView] of [[1440, 900, false], [860, 620, false], [418, 860, true]] as const) for (const keepsNothing of [false, true]) {
      sizeTo(width, height);
      const { rerender, unmount } = draw({ sideView, keepsNothing });
      const says = () => screen.getAllByRole("status").filter((e) => e.textContent!.includes(word(keepsNothing ? "readOnly.paused" : "window.pausedStrip", "en"))).length;
      expect(says()).toBe(0);
      if (!keepsNothing) expect(strong("Read back")).toBe(true);
      rerender(<FrameView {...base} sideView={sideView} keepsNothing={keepsNothing} moment="paused" />);
      expect(says()).toBe(1);
      expect([strong("Resume"), strong("Read back")]).toEqual([true, false]);
      unmount();
    }
  });

  it("says of a web page that others see it on a shared screen, and offers no way to hide it", () => {
    draw({ privacy: "web" });
    fireEvent.click(button("Seen if you share this screen"));
    expect(screen.getByRole("dialog").textContent).toContain("A web page cannot be hidden.");
    expect(document.querySelector(".mdf")!.getAttribute("data-edge")).toBe("care");
  });

  it("greys what is not connected and leaves the rest as it is", () => {
    const onAction = vi.fn();
    draw({ onAction, works: ["mark"], them: "" });
    for (const name of ["Pause", "Stop", "Read back"]) fireEvent.click(button(name));
    expect(onAction).not.toHaveBeenCalled();
    expect(button("Stop").className).toContain("plain");
    fireEvent.click(button("Mark"));
    expect(onAction.mock.calls).toEqual([["mark"]]);
  });

  it("names the other side as such while nobody knows their name", () => {
    draw({ lang: "ar", them: "" });
    expect(button(`صوت ${word("before.they", "ar")}`)).toBeTruthy();
  });

  it("explains the privacy sign on a press, changes nothing, and Esc closes only the explanation", () => {
    const onAction = vi.fn();
    const key = vi.fn();
    window.addEventListener("keydown", key);
    draw({ privacy: "may_show", onAction });
    const sign = button("Others may see this");
    fireEvent.click(sign);
    expect(screen.getByRole("dialog").textContent).toContain(word("window.privacy.may_show.more", "en"));
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(document.activeElement).toBe(sign);
    expect(key).not.toHaveBeenCalled();
    expect(onAction).not.toHaveBeenCalled();
    window.removeEventListener("keydown", key);
  });

  it("says what will stand in the side panel while nothing is there", () => {
    draw({ panel: () => null });
    for (const [tab, says] of [["File", "What Madad knows from earlier calls"], ["Agreed", "What both sides said yes to"], ["Ask", "Your questions about this call"]]) {
      fireEvent.click(button(tab));
      expect(screen.getByRole("complementary").textContent).toContain(says);
    }
  });

  it("gives the page after a call the whole width: no side panel and no button for it", () => {
    draw({ moment: "after" });
    expect(screen.queryByRole("complementary")).toBeNull();
    expect(screen.queryByRole("button", { name: "Side panel" })).toBeNull();
  });

  it("focus gives the newest line the whole width, with the panel behind its button", () => {
    draw({ layout: "focus" });
    expect(screen.queryByRole("complementary")).toBeNull();
    expect(button("Side panel")).toBeTruthy();
  });

  it("for a page that only follows: its own foot in every size and moment, no choice of the person, and Adjust still in reach", () => {
    const follows = { foot: <p>Pause and stop on your computer.</p>, signs: <em>Follows your computer</em>, tabs: ["file", "agreed"], fileFixed: true, ownButtons: false, adjust: () => <p>choices</p> } satisfies Partial<FrameViewProps>;
    for (const [width, height] of [[1440, 900], [512, 350], [418, 860]]) for (const moment of ["before", "live", "paused", "after"] as const) {
      sizeTo(width, height);
      const { unmount } = draw({ ...follows, moment });
      const at = `${width} ${moment}`;
      expect(screen.getByRole("contentinfo").textContent, at).toBe("Pause and stop on your computer.");
      expect(within(screen.getByRole("contentinfo")).queryAllByRole("button"), at).toEqual([]);
      expect(screen.getByRole("banner").textContent, at).toContain("Follows your computer");
      expect(screen.queryByRole("button", { name: /Harbor Foods/ }), at).toBeNull();
      expect(screen.queryByRole("button", { name: "Back to the big window" }), at).toBeNull();
      expect(screen.queryByRole("button", { name: "Ask" }), at).toBeNull();
      fireEvent.click(button("Adjust"));
      expect(screen.getByRole("dialog", { name: "Make it yours" }).textContent, at).toBe("choices");
      unmount();
    }
  });

  it("has the side panel beside the page when there is room, and behind a button when not", () => {
    const { unmount } = draw();
    fireEvent.click(button("Agreed"));
    expect(screen.getByRole("complementary").textContent).toContain("panel agreed");
    unmount();
    sizeTo(1024, 700);
    draw();
    expect(screen.queryByRole("complementary")).toBeNull();
    fireEvent.click(button("Side panel"));
    expect(screen.getByRole("dialog", { name: "Side panel" }).textContent).toContain("panel file");
  });

  it("keeps Pause and Stop in the smallest window, and the rest behind More", () => {
    sizeTo(512, 350);
    const onAction = vi.fn();
    draw({ onAction });
    expect(within(screen.getByRole("contentinfo")).getAllByRole("button").map((b) => b.textContent)).toEqual(["Pause", "Stop", "More"]);
    fireEvent.click(button("More"));
    fireEvent.click(within(screen.getByRole("dialog")).getByRole("button", { name: "Mark" }));
    expect(onAction).toHaveBeenCalledWith("mark");
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("is a narrow window next to the call in the side view: who, how it stands, five buttons, and the way back", () => {
    sizeTo(418, 860);
    const onAction = vi.fn();
    const { rerender } = draw({ onAction, strip: (as) => <p>card {as}</p> });
    expect(within(screen.getByRole("contentinfo")).getAllByRole("button").map((b) => b.textContent)).toEqual(["Languages", "Adjust", "Read back", "Pause", "Stop"]);
    expect(screen.getByRole("banner").textContent).toBe("Call windowJames · Harbor FoodsRecording4:16PrivateBack to the big windowClose this window. Recording continues.");
    expect(screen.getByRole("region", { name: "Madad" }).textContent).toBe("card stack");
    fireEvent.click(button("Back to the big window"));
    expect(onAction).toHaveBeenLastCalledWith("whole_window");
    // All is well: one word, and the full sentence is in the sign's name. A warning is there in words.
    expect(button("Private. Only you can see this").textContent).toBe("Private");
    rerender(<FrameView {...base} privacy="may_show" />);
    expect(button("Others may see this").textContent).toBe("Others may see this");
    rerender(<FrameView {...base} moment="before" />);
    expect(within(screen.getByRole("contentinfo")).getAllByRole("button").map((b) => b.textContent)).toEqual(["Languages", "Adjust", "Read back", "Start"]);
  });

  it("holds the strip's place with quiet words until a card fills it", () => {
    const { rerender } = draw();
    expect(screen.getByRole("region", { name: "Madad" }).textContent).toContain("Price, date and promise checks appear here during the call.");
    rerender(<FrameView {...base} strip={(as) => <p>card {as}</p>} />);
    expect(screen.getByRole("region", { name: "Madad" }).textContent).toBe("Madadcard cards");
  });

  it("draws the window's words in Urdu and Arabic from right to left, in the menu face", () => {
    for (const lang of ["ar", "ur"] as const) {
      const { container, unmount } = draw({ lang });
      const root = container.querySelector<HTMLElement>(".mdf")!;
      expect([root.lang, root.dir, root.dataset.face]).toEqual([lang, "rtl", "ar"]);
      expect(button(word("bar.9", lang))).toBeTruthy();
      unmount();
    }
  });

  it("counts the recording's time by itself, and stands still while paused", () => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "performance"] });
    const { container, rerender } = draw({ time: { ms: 256_400, running: true } });
    const time = () => container.querySelector(".mdf-time")!.textContent;
    expect(time()).toBe("4:16");
    act(() => void vi.advanceTimersByTime(3_700));
    expect(time()).toBe("4:20");
    rerender(<FrameView {...base} moment="paused" time={{ ms: 260_000, running: false }} />);
    act(() => void vi.advanceTimersByTime(5_000));
    expect(time()).toBe("4:20");
    expect([timeText(0), timeText(3_736_000)]).toEqual(["0:00", "1:02:16"]);
  });
});

describe("the small bar", () => {
  it("says what the recording does and opens the window again", () => {
    const onOpen = vi.fn();
    const says = { recording: "Window closed. Recording continues.", paused: "Window closed. Recording is paused.", crashed: "Recording continues. Open the window again to see the captions." } as const;
    for (const [state, text] of Object.entries(says)) {
      const { unmount } = render(<SmallBarView lang="en" state={state as keyof typeof says} privacy="private" onOpen={onOpen} />);
      expect(screen.getByRole("status").textContent).toBe(text);
      fireEvent.click(button("Open again"));
      unmount();
    }
    expect(onOpen).toHaveBeenCalledTimes(3);
  });
});
