import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import type { RecordingState } from "../../lib/ipc";
import { word, type WindowLang } from "../words";
import { onlyYouOf, type OnlyYou } from "./onlyYou";
import { SmallBarView } from "./SmallBarView";
import { SwitchedOff } from "./SwitchedOff";

const missing = (otherSide?: "permission" | "no_sound" | "not_yet"): NonNullable<RecordingState["missing"]> => [{ kind: "system_audio", sentence: "", otherSide }];
const of = (over: Partial<RecordingState>) => onlyYouOf({ active: true, mode: "call", missing: missing("not_yet"), ...over });

describe("a call of which only the microphone is recorded", () => {
  it("is known from what the core says, and from nothing else", () => {
    expect(of({})).toBe("voice.onlyYouYet");
    expect(of({ missing: missing("permission") })).toBe("voice.onlyYou");
    // The microphone is not allowed either: "only your microphone" and "Recording continues" would both be wrong.
    for (const side of ["not_yet", "permission"] as const) expect(of({ missing: [{ kind: "microphone", sentence: "" }, ...missing(side)] })).toBe("voice.nothing");
    expect(of({ missing: [{ kind: "microphone", sentence: "" }, ...missing("no_sound")] })).toBeNull();
    for (const over of [{ missing: [] }, { missing: undefined }, { missing: missing() }, { missing: missing("no_sound") }, { active: false }, { mode: "mic_note" as const }]) expect(of(over), JSON.stringify(over)).toBeNull();
  });

  it.each<WindowLang>(["en", "ar", "ur"])("stands in the window in %s for as long as it is true, without a button", (lang) => {
    const row = (onlyYou: OnlyYou, recorded = true) => <SwitchedOff lang={lang} them="James" voicesOff={null} captionsOff={false} recorded={recorded} onlyYou={onlyYou} onTurnOn={vi.fn()} />;
    const { rerender } = render(row("voice.onlyYouYet"));
    expect(screen.getByRole("status").textContent).toBe(word("voice.onlyYouYet", lang));
    expect(screen.queryByRole("button")).toBeNull();
    rerender(row("voice.onlyYou"));
    expect(screen.getByRole("status").textContent).toBe(word("voice.onlyYou", lang));
    // In a pause nothing is recorded, so it would not be true.
    // Their voice is switched off as well: nothing of it is recorded, so nothing says that the text after the call can have it.
    const off = (onlyYou: OnlyYou) => <SwitchedOff lang={lang} them="James" voicesOff={{ me: true, them: true }} captionsOff={false} recorded onlyYou={onlyYou} onTurnOn={() => {}} />;
    const said = () => screen.getByRole("status").textContent!.split(word("voice.recorded", lang)).length - 1;
    rerender(off(null));
    expect(said()).toBe(2);
    rerender(off("voice.onlyYou"));
    expect(said()).toBe(1);
    rerender(off("voice.nothing"));
    expect(said()).toBe(0);
    rerender(row("voice.onlyYouYet", false));
    expect(screen.getByRole("status").textContent).toBe("");
    rerender(row(null));
    expect(screen.getByRole("status").textContent).toBe("");
  });

  it("takes the place of 'Recording continues' in the small bar, and never of a pause", () => {
    const bar = (state: "recording" | "paused" | "crashed", onlyYou: OnlyYou) => <SmallBarView lang="en" state={state} privacy="private" onlyYou={onlyYou} onOpen={vi.fn()} />;
    const { rerender } = render(bar("recording", "voice.onlyYouYet"));
    expect(screen.getByRole("status").textContent).toBe("Only your microphone is recorded. The other person is not recorded yet.");
    rerender(bar("crashed", "voice.onlyYou"));
    expect(screen.getByRole("status").textContent).toBe(word("voice.onlyYou", "en"));
    rerender(bar("paused", "voice.onlyYouYet"));
    expect(screen.getByRole("status").textContent).toBe(word("window.closedPaused", "en"));
    rerender(bar("recording", "voice.nothing"));
    expect(screen.getByRole("status").textContent).toBe("Nothing is recorded now. The microphone is off for EchoLedger.");
    rerender(bar("recording", null));
    expect(screen.getByRole("status").textContent).toBe(word("L.closedT", "en"));
  });
});
