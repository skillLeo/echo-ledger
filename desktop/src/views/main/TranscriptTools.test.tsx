import { beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { ExportMenu, HistoryPanel, PlayerControls, PlayerDock, ReplaceBar, SharePanel, SpeakersPanel, VocabularyHint, WAVE_BARS, Waveform } from "./TranscriptTools";
import { callsOf, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { answerConfirm } from "../../test/confirm";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

beforeEach(() => resetTauriMock());

/** A line for each voice. */
const said = (...labels: string[]) => labels.map((speaker, i) => ({ channel: 1, speaker, start_ms: i * 1000, end_ms: i * 1000 + 900, text: `Line ${i + 1}.` }));

describe("player controls and timeline (B6)", () => {
  it("changes the speed and the two switches", () => {
    const onRate = vi.fn();
    const onSkip = vi.fn();
    const onFollow = vi.fn();
    render(<PlayerControls rate={1} onRate={onRate} skipSilence={false} onSkipSilence={onSkip} follow onFollow={onFollow} />);
    fireEvent.change(screen.getByLabelText("Speed"), { target: { value: "1.5" } });
    fireEvent.click(screen.getByLabelText("Skip silence"));
    fireEvent.click(screen.getByLabelText("Follow"));
    expect(onRate).toHaveBeenCalledWith(1.5);
    expect(onSkip).toHaveBeenCalledWith(true);
    expect(onFollow).toHaveBeenCalledWith(false);
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(["0.5×", "0.75×", "1×", "1.25×", "1.5×", "1.75×", "2×"]);
  });

  it("draws each side's speech, the bookmarks and how far it played, and seeks where it is clicked", () => {
    const onSeek = vi.fn();
    render(<Waveform durationMs={100_000} nowMs={50_000} onSeek={onSeek}
      segments={[{ channel: 1, speaker: "Me", start_ms: 0, end_ms: 10_000, text: "a" }, { channel: 2, speaker: "Client", start_ms: 20_000, end_ms: 30_000, text: "b" }]}
      bookmarks={[{ id: "m", at_ms: 25_000, tag: null, note: null }]} />);
    const wave = screen.getByRole("slider", { name: "Position in the recording" });
    const bars = [...wave.querySelectorAll<HTMLElement>(".wf-bar")];
    expect(bars).toHaveLength(WAVE_BARS);
    // 96 bars over 100 s: bar 0 is Me speaking, bar 24 (25 s) the client, bar 48 (50 s) silence.
    expect(bars[0]).toHaveClass("ch-1");
    expect(bars[24]).toHaveClass("ch-2");
    expect(parseFloat(bars[48].style.height)).toBeLessThan(parseFloat(bars[24].style.height));
    expect(bars.filter((b) => b.classList.contains("played"))).toHaveLength(48);
    expect(wave.querySelector(".wf-mark")).toHaveStyle({ left: "25%" });
    expect(wave).toHaveAttribute("aria-valuetext", "0:50 of 1:40");
    wave.getBoundingClientRect = () => ({ left: 0, width: 200, top: 0, height: 30, right: 200, bottom: 30, x: 0, y: 0, toJSON: () => ({}) });
    fireEvent.click(wave, { clientX: 50 });
    expect(onSeek).toHaveBeenCalledWith(25_000);
  });

  it("draws nothing without lines or bookmarks", () => {
    const { container } = render(<Waveform durationMs={1000} nowMs={0} onSeek={vi.fn()} segments={[]} bookmarks={[]} />);
    expect(container).toBeEmptyDOMElement();
  });

  it("docks play / pause and ±10 s beside the waveform", () => {
    const onToggle = vi.fn();
    const onSkip = vi.fn();
    const { rerender } = render(<PlayerDock playing={false} nowMs={12_000} durationMs={125_000} onToggle={onToggle} onSkip={onSkip}><span /></PlayerDock>);
    expect(screen.getByText("0:12 / 2:05")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Play" }));
    // D-047: the tooltips name the keys that do it.
    expect(screen.getByRole("button", { name: "Back 10 seconds" })).toHaveAttribute("title", "Back 10 s (Shift+←)");
    expect(screen.getByRole("button", { name: "Forward 10 seconds" })).toHaveAttribute("title", "Forward 10 s (Shift+→)");
    fireEvent.click(screen.getByRole("button", { name: "Back 10 seconds" }));
    fireEvent.click(screen.getByRole("button", { name: "Forward 10 seconds" }));
    expect(onToggle).toHaveBeenCalledTimes(1);
    expect(onSkip.mock.calls).toEqual([[-10], [10]]);
    rerender(<PlayerDock playing nowMs={12_000} durationMs={125_000} onToggle={onToggle} onSkip={onSkip}><span /></PlayerDock>);
    expect(screen.getByRole("button", { name: "Pause" })).toBeInTheDocument();
  });
});

describe("editing tools (B7)", () => {
  it("replaces all and says how many", async () => {
    const onReplace = vi.fn(async () => 3);
    render(<ReplaceBar onReplace={onReplace} onClose={vi.fn()} />);
    expect(screen.getByRole("button", { name: "Replace all" })).toBeDisabled();
    fireEvent.change(screen.getByLabelText("Find"), { target: { value: "acme" } });
    fireEvent.change(screen.getByLabelText("Replace with"), { target: { value: "Acme Ltd" } });
    fireEvent.click(screen.getByLabelText("Match case"));
    fireEvent.click(screen.getByRole("button", { name: "Replace all" }));
    await waitFor(() => expect(screen.getByRole("status")).toHaveTextContent("Replaced 3 times."));
    expect(onReplace).toHaveBeenCalledWith("acme", "Acme Ltd", true, true);
  });

  it("renames speakers, clears a blank name and offers remembering for the client", async () => {
    const onSave = vi.fn(async () => "saved" as const);
    const onClose = vi.fn();
    render(<SpeakersPanel segments={said("Me", "Client")} heard="en" names={{ Me: "Sam" }} failed={false} onReload={vi.fn()} hasClient onSave={onSave} onClose={onClose} />);
    expect(screen.getByLabelText("Name for Me")).toHaveValue("Sam");
    fireEvent.change(screen.getByLabelText("Name for Me"), { target: { value: "  " } });
    fireEvent.change(screen.getByLabelText("Name for Client"), { target: { value: " Jane " } });
    fireEvent.click(screen.getByLabelText(/Remember these names/));
    fireEvent.click(screen.getByRole("button", { name: "Save names" }));
    await waitFor(() => expect(onClose).toHaveBeenCalled());
    expect(onSave).toHaveBeenCalledWith({ Me: "", Client: "Jane" }, true);
  });

  it("hides the remember option without a client", () => {
    render(<SpeakersPanel segments={said("Speaker")} heard="en" names={{}} failed={false} onReload={vi.fn()} hasClient={false} onSave={vi.fn(async () => "saved" as const)} onClose={vi.fn()} />);
    expect(screen.queryByLabelText(/Remember these names/)).not.toBeInTheDocument();
  });

  it("speakers: no fields and no Save before the names are read, Try again when they could not be, then only what changed (BW-123)", async () => {
    const onSave = vi.fn(async () => "saved" as const);
    const onReload = vi.fn();
    const panel = (names: Record<string, string> | null, failed: boolean) =>
      <SpeakersPanel segments={said("Me", "Client")} heard="en" names={names} failed={failed} onReload={onReload} hasClient onSave={onSave} onClose={vi.fn()} />;
    const { rerender } = render(panel(null, false));
    expect(screen.getByRole("status")).toHaveTextContent("Loading the names…");
    expect(screen.queryByRole("textbox")).toBeNull();
    expect(screen.getByRole("button", { name: "Save names" })).toBeDisabled();
    fireEvent.submit(screen.getByRole("form", { name: "Rename speakers" }));
    expect(onSave).not.toHaveBeenCalled();
    rerender(panel(null, true));
    expect(screen.getByRole("alert")).toHaveTextContent("Couldn’t load the names.");
    expect(screen.getByRole("button", { name: "Save names" })).toBeDisabled();
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    expect(onReload).toHaveBeenCalledTimes(1);
    rerender(panel({ Me: "Sam", Client: "Omar" }, false));
    fireEvent.change(screen.getByLabelText("Name for Me"), { target: { value: "Sana" } });
    // Somebody else renames the other speaker meanwhile: shown, and not sent back.
    rerender(panel({ Me: "Sam", Client: "Omar Khan" }, false));
    expect(screen.getByLabelText("Name for Client")).toHaveValue("Omar Khan");
    fireEvent.click(screen.getByRole("button", { name: "Save names" }));
    await waitFor(() => expect(onSave).toHaveBeenCalledWith({ Me: "Sana" }, false));
  });

  it("lists the history and restores the original after a confirmation", async () => {
    respond("transcript_revisions", { data: [
      { id: "r2", source: "edit", author: "Work laptop", created_at: "2026-10-25T10:00:00Z" },
      { id: "r1", source: "original", author: null, created_at: "2026-10-25T09:00:00Z" },
    ] });
    const onRestore = vi.fn(async () => undefined);
    answerConfirm().mockReturnValue(true);
    render(<HistoryPanel transcriptId="t1" edited onRestore={onRestore} onClose={vi.fn()} />);
    expect(await screen.findByText("First version, as it was heard")).toBeInTheDocument();
    expect(screen.getByText("by Work laptop")).toBeInTheDocument();
    fireEvent.click(screen.getByRole("button", { name: "Restore original" }));
    await waitFor(() => expect(onRestore).toHaveBeenCalled());
  });

  it("offers no restore for a transcript that was never edited", async () => {
    respond("transcript_revisions", { data: [] });
    render(<HistoryPanel transcriptId="t1" edited={false} onRestore={vi.fn()} onClose={vi.fn()} />);
    expect(await screen.findByText(/Not edited yet/)).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Restore original" })).not.toBeInTheDocument();
  });

  it("offers the vocabulary for new terms and can be dismissed", () => {
    const onAdd = vi.fn();
    const onDismiss = vi.fn();
    render(<VocabularyHint terms={["Farah", "Q3"]} clientName="Acme" onAdd={onAdd} onDismiss={onDismiss} />);
    expect(screen.getByRole("status")).toHaveTextContent("Add to Acme’s vocabulary");
    fireEvent.click(screen.getByRole("button", { name: "Farah" }));
    fireEvent.click(screen.getByRole("button", { name: "Not now" }));
    expect(onAdd).toHaveBeenCalledWith("Farah");
    expect(onDismiss).toHaveBeenCalled();
  });
});

describe("export and share (B10)", () => {
  it("exports in the chosen format", () => {
    const onExport = vi.fn();
    render(<ExportMenu onExport={onExport} />);
    expect(screen.getAllByRole("option").map((o) => o.textContent)).toEqual(
      ["Export…", "Text (.txt)", "Word (.docx)", "PDF (print)", "Subtitles (.srt)", "JSON (.json)", "Markdown (.md)", "Web subtitles (.vtt)"]);
    expect(screen.getByLabelText("Export")).toHaveAttribute("title", "PDF (print) opens a print page in your browser: choose Save as PDF there.");
    fireEvent.change(screen.getByLabelText("Export"), { target: { value: "docx" } });
    expect(onExport).toHaveBeenCalledWith("docx");
  });

  it("names the view it exports in", () => {
    render(<ExportMenu onExport={vi.fn()} viewLabel="Roman Urdu" />);
    expect(screen.getAllByRole("option")[0]).toHaveTextContent("Export as Roman Urdu…");
  });

  it("makes a link, shows it once with Copy, lists the links and revokes one", async () => {
    let links = [{ id: "s1", session_id: "x", has_password: false, include_audio: false, expires_at: "2026-10-26T10:00:00Z", revoked_at: null, active: true, view_count: 2, last_viewed_at: null, created_by: "Laptop", created_at: "2026-10-25T10:00:00Z" }];
    respondWith("share_list", () => ({ data: links }));
    respond("share_create", { ...links[0], id: "s2", url: "https://ledger.example.test/s/abc" });
    respondWith("share_revoke", () => { links = links.map((l) => ({ ...l, active: false, revoked_at: "2026-10-25T11:00:00Z" })); });
    const writeText = vi.fn(async () => undefined);
    Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText } });
    const notify = vi.fn();
    render(<SharePanel sessionId="x" hasAudio notify={notify} onClose={vi.fn()} />);
    expect(await screen.findByText(/2 views/)).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText("Expires after"), { target: { value: "604800" } });
    fireEvent.change(screen.getByLabelText("Password"), { target: { value: "abc" } });
    expect(screen.getByRole("button", { name: "Make link" })).toBeDisabled();
    fireEvent.change(screen.getByLabelText("Password"), { target: { value: "secret12" } });
    fireEvent.click(screen.getByLabelText("Include the recording"));
    fireEvent.click(screen.getByRole("button", { name: "Make link" }));
    expect(await screen.findByText("https://ledger.example.test/s/abc")).toBeInTheDocument();
    expect(callsOf("share_create")[0]).toEqual({ sessionId: "x", expiresIn: 604800, password: "secret12", includeAudio: true });
    fireEvent.click(screen.getByRole("button", { name: "Copy" }));
    await waitFor(() => expect(writeText).toHaveBeenCalledWith("https://ledger.example.test/s/abc"));

    // Revoke asks first: no answer, nothing revoked; then yes.
    const asked = answerConfirm().mockReturnValueOnce(false).mockReturnValueOnce(true);
    fireEvent.click(within(screen.getByRole("list", { name: "Share links" })).getByRole("button", { name: "Revoke" }));
    await waitFor(() => expect(asked).toHaveBeenCalledWith("Revoke this link? It stops working for everyone who has it."));
    expect(callsOf("share_revoke")).toEqual([]);
    fireEvent.click(within(screen.getByRole("list", { name: "Share links" })).getByRole("button", { name: "Revoke" }));
    await waitFor(() => expect(screen.getByText("Revoked")).toBeInTheDocument());
  });
});
