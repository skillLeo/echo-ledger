// The storage on screen (STO-C): the banner (amber at warning, hidden for a day; red at urgent and full, never hidden;
// none with Unlimited storage or on an older server), Free up space (a preview first, the chosen sum, a new preview for
// another age, Empty Trash asked twice, nothing to free, only the chosen sent), Settings › Storage's block (the bar's
// lines, the plan, what waits here, the safety net, Unlimited, the older server's row), the recording whose audio is in
// the Trash (Restore audio, and gone for good), and every word of them in Urdu.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { readdirSync, readFileSync, statSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { callsOf, emitEvent, fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeStatus } from "../../test/fixtures";
import { makeFreeUp, makeSpace, NOTHING } from "../../test/storageFixtures";
import { AUDIO_GONE_TEXT, AUDIO_IN_TRASH_TEXT, type FreeUpRequest } from "../../lib/ipc";
import { closeFreeUp, GB, MB, PILL_NOT_RECORDED } from "../../lib/storage";
import { StorageBanner } from "./StorageBanner";
import { FreeUpSheet } from "./FreeUpSheet";
import { StorageSpaceRows, StorageSpaceView } from "./StorageSpaceRows";
import { AudioTrashLine } from "./AudioTrash";
import { StorageFullSheet } from "./StorageFullSheet";
import { openGetMore } from "./getMore";
import { closeUpgradeSheet, useUpgradeSheet } from "../../lib/entitlements";
import { useFreeUpRequest } from "../../lib/storage";
import { textsIn } from "../../i18n/rawText";
import ur from "../../i18n/ur.json";
import { resetLanguageForTests, setLanguage } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const flush = () => act(flushAsync);
const src = join(dirname(fileURLToPath(import.meta.url)), "..", "..");

beforeEach(() => {
  resetTauriMock();
  window.localStorage.clear();
  respond("entitlements", null);
});
afterEach(() => {
  cleanup();
  closeFreeUp();
  resetLanguageForTests();
});

describe("the storage banner", () => {
  const banner = (space = makeSpace(), handlers = { onFreeUp: vi.fn(), onGetMore: vi.fn() }) => {
    render(<StorageBanner space={space} {...handlers} />);
    return handlers;
  };

  it("warning: amber, its sizes, both actions, and hidden for a day once closed", () => {
    const { onFreeUp, onGetMore } = banner();
    const shown = screen.getByTestId("storage-banner");
    expect(shown).toHaveAttribute("data-level", "warning");
    expect(shown).toHaveClass("el-banner--warning");
    expect(shown).toHaveTextContent("Storage almost full: 1.8 GB of 2 GB.");
    fireEvent.click(within(shown).getByRole("button", { name: "Free up space" }));
    fireEvent.click(within(shown).getByRole("button", { name: "Upgrade" }));
    expect(onFreeUp).toHaveBeenCalledTimes(1);
    expect(onGetMore).toHaveBeenCalledTimes(1);
    fireEvent.click(within(shown).getByRole("button", { name: "Hide for a day" }));
    expect(screen.queryByTestId("storage-banner")).toBeNull();
    cleanup();
    // Drawn again (a restart): still hidden within the day.
    banner();
    expect(screen.queryByTestId("storage-banner")).toBeNull();
  });

  it("urgent and full are red and can't be closed; a closed warning doesn't hide them", () => {
    banner();
    fireEvent.click(screen.getByRole("button", { name: "Hide for a day" }));
    cleanup();
    banner(makeSpace({ level: "urgent", used_bytes: Math.round(1.9 * GB), addons_allowed: true }));
    const urgent = screen.getByTestId("storage-banner");
    expect(urgent).toHaveClass("el-banner--danger");
    expect(urgent).toHaveTextContent("1.9 GB of 2 GB");
    expect(within(urgent).getByRole("button", { name: "Get more storage" })).toBeInTheDocument();
    expect(within(urgent).queryByRole("button", { name: "Hide for a day" })).toBeNull();
    cleanup();
    banner(makeSpace({ level: "full", used_bytes: 2 * GB }));
    const full = screen.getByTestId("storage-banner");
    expect(full).toHaveAttribute("data-level", "full");
    expect(full).toHaveTextContent("Storage full: new recordings can't be saved to your account. They stay on this computer.");
    expect(within(full).queryByRole("button", { name: "Hide for a day" })).toBeNull();
  });

  it("full with the safety net off says calls aren't recorded", () => {
    banner(makeSpace({ level: "full", full_device_days: 0 }));
    expect(screen.getByTestId("storage-banner")).toHaveTextContent("Storage full: new calls aren't recorded until there's space.");
  });

  it("nothing below warning, with Unlimited storage, or on a server without storage", () => {
    banner(makeSpace({ level: "notice" }));
    banner(makeSpace({ level: "full", total_bytes: null }));
    render(<StorageBanner space={null} onFreeUp={vi.fn()} onGetMore={vi.fn()} />);
    render(<StorageBanner space={undefined} onFreeUp={vi.fn()} onGetMore={vi.fn()} />);
    expect(screen.queryByTestId("storage-banner")).toBeNull();
  });
});

describe("Free up space", () => {
  const open = async (preview = makeFreeUp()) => {
    respondWith("storage_free_up", (args) => {
      const request = (args as { request: FreeUpRequest }).request;
      return request.preview ? preview : makeFreeUp({}, false);
    });
    const notify = vi.fn();
    const onClose = vi.fn();
    render(<FreeUpSheet notify={notify} onClose={onClose} />);
    await flush();
    return { notify, onClose };
  };
  const requests = () => callsOf("storage_free_up").map((a) => (a as { request: FreeUpRequest }).request);

  it("previews every choice first, with old audio and large imports chosen, and sums them: that audio moves to the Trash, nothing is free yet", async () => {
    await open();
    expect(requests()).toEqual([{ preview: true, old_audio_days: 30, large_imports: true, empty_trash: true }]);
    const sheet = screen.getByTestId("free-up-sheet");
    expect(within(sheet).getByRole("checkbox", { name: /Delete old audio of transcribed recordings/ })).toBeChecked();
    expect(within(sheet).getByRole("checkbox", { name: /large imported files/ })).toBeChecked();
    expect(within(sheet).getByRole("checkbox", { name: /Empty Trash/ })).not.toBeChecked();
    expect(sheet).toHaveTextContent("12 recordings · 1.1 GB");
    expect(sheet).toHaveTextContent("4 items · 30 MB · Can't be undone");
    expect(sheet).toHaveTextContent("The space comes back when the Trash is emptied.");
    expect(screen.getByTestId("free-up-apply").textContent).toBe("Move 1.4 GB to Trash");
    fireEvent.click(within(sheet).getByRole("checkbox", { name: /Delete old audio/ }));
    fireEvent.click(within(sheet).getByRole("checkbox", { name: /large imported files/ }));
    expect(screen.getByTestId("free-up-apply")).toBeDisabled();
  });

  it("another age previews again", async () => {
    await open();
    fireEvent.click(screen.getByRole("combobox"));
    fireEvent.click(screen.getByRole("option", { name: "90 days" }));
    await flush();
    expect(requests().map((r) => r.old_audio_days)).toEqual([30, 90]);
    expect(requests().every((r) => r.preview)).toBe(true);
  });

  it("frees only the chosen ones, then says what was freed and closes", async () => {
    const { notify, onClose } = await open();
    fireEvent.click(screen.getByRole("checkbox", { name: /large imported files/ }));
    fireEvent.click(screen.getByTestId("free-up-apply"));
    await flush();
    expect(requests()[1]).toEqual({ preview: false, old_audio_days: 30, large_imports: false, empty_trash: false });
    expect(notify).toHaveBeenCalledWith("Audio moved to the Trash. 1.1 GB comes back when the Trash is emptied.", false, { kind: "account", section: "storage" });
    expect(onClose).toHaveBeenCalled();
  });

  it("Empty Trash says it can't be undone and asks once more before anything goes", async () => {
    const { notify } = await open();
    for (const name of [/Delete old audio/, /large imported files/, /Empty Trash/]) fireEvent.click(screen.getByRole("checkbox", { name }));
    fireEvent.click(screen.getByTestId("free-up-apply"));
    expect(requests()).toHaveLength(1);
    expect(screen.getByTestId("free-up-sheet")).toHaveTextContent("Everything in the Trash is deleted for good. This can't be undone.");
    const confirm = screen.getByTestId("free-up-apply");
    expect(confirm).toHaveTextContent("Empty Trash and free 30 MB");
    fireEvent.click(confirm);
    await flush();
    expect(requests()[1]).toEqual({ preview: false, old_audio_days: null, large_imports: false, empty_trash: true });
    expect(notify).toHaveBeenCalledWith("30 MB freed", false, expect.anything());
  });

  it("the button names only the space that is free after the press: the Trash's own, never the audio's that moves there meanwhile", async () => {
    await open();
    const sheet = screen.getByTestId("free-up-sheet");
    const button = () => screen.getByTestId("free-up-apply");
    // All three: the Trash is emptied first, so the audio waits there for the next time.
    fireEvent.click(within(sheet).getByRole("checkbox", { name: /Empty Trash/ }));
    expect(button().textContent).toBe("Free 30 MB");
    expect(sheet).toHaveTextContent("The audio's space comes back the next time the Trash is emptied.");
    fireEvent.click(button());
    expect(button().textContent).toBe("Empty Trash and free 30 MB");
    fireEvent.click(screen.getByRole("button", { name: "Back" }));
    // The Trash alone: nothing waits.
    for (const name of [/Delete old audio/, /large imported files/]) fireEvent.click(within(sheet).getByRole("checkbox", { name }));
    expect(button().textContent).toBe("Free 30 MB");
    expect(sheet).not.toHaveTextContent("comes back");
    // Nothing chosen: no size, off.
    fireEvent.click(within(sheet).getByRole("checkbox", { name: /Empty Trash/ }));
    expect(button().textContent).toBe("Free up");
    expect(button()).toBeDisabled();
  });

  it("in Urdu too", async () => {
    await act(() => setLanguage("ur", { root: false }));
    await open();
    const sheet = screen.getByTestId("free-up-sheet");
    // Without the marks that keep a size in its own order inside an Urdu line.
    const button = () => screen.getByTestId("free-up-apply").textContent?.replace(/[\u2066-\u2069]/g, "");
    expect(button()).toBe("1.4 GB ردی میں ڈالیں");
    fireEvent.click(within(sheet).getByRole("checkbox", { name: new RegExp(ur["Empty Trash"]) }));
    expect(button()).toBe("30 MB خالی کریں");
    expect(sheet).toHaveTextContent("آڈیو کی جگہ اگلی بار ردی خالی ہونے پر واپس ملے گی۔");
  });

  it("while it works it says what it does: audio is moving, the Trash is being freed", async () => {
    await open();
    respondWith("storage_free_up", (args) => ((args as { request: FreeUpRequest }).request.preview ? makeFreeUp() : new Promise(() => undefined)));
    fireEvent.click(screen.getByTestId("free-up-apply"));
    expect(screen.getByTestId("free-up-apply")).toHaveTextContent("Moving…");
    cleanup();
    await open();
    respondWith("storage_free_up", (args) => ((args as { request: FreeUpRequest }).request.preview ? makeFreeUp() : new Promise(() => undefined)));
    fireEvent.click(screen.getByRole("checkbox", { name: /Empty Trash/ }));
    fireEvent.click(screen.getByTestId("free-up-apply"));
    fireEvent.click(screen.getByTestId("free-up-apply"));
    expect(screen.getByTestId("free-up-apply")).toHaveTextContent("Freeing…");
  });

  it("nothing to free: says so, with Done", async () => {
    const { onClose } = await open(makeFreeUp({ old_audio: NOTHING, large_imports: NOTHING, empty_trash: NOTHING }));
    expect(screen.getByText("Nothing to free")).toBeInTheDocument();
    expect(screen.queryByTestId("free-up-apply")).toBeNull();
    fireEvent.click(screen.getByRole("button", { name: "Done" }));
    expect(onClose).toHaveBeenCalled();
  });

  it("a preview that failed offers Try again", async () => {
    fail("storage_free_up", "The server can't be reached.");
    render(<FreeUpSheet notify={vi.fn()} onClose={vi.fn()} />);
    await flush();
    expect(screen.getByText("Couldn't check what can be freed")).toBeInTheDocument();
    respond("storage_free_up", makeFreeUp());
    fireEvent.click(screen.getByRole("button", { name: "Try again" }));
    await flush();
    expect(screen.getByTestId("free-up-apply")).toBeEnabled();
  });
});

describe("the once-a-day Storage full sheet", () => {
  function FreeUpOpen() {
    return <span data-testid="free-up-open">{useFreeUpRequest() ? "open" : "closed"}</span>;
  }

  it("at full: Storage full, what happens to new recordings, Free up space, Get more storage and Not now; once a day", () => {
    const onGetMore = vi.fn();
    render(<><StorageFullSheet space={makeSpace({ level: "full", addons_allowed: true })} onGetMore={onGetMore} /><FreeUpOpen /></>);
    const sheet = screen.getByRole("dialog", { name: "Storage full" });
    expect(sheet).toHaveTextContent("New recordings stay on this computer and upload once you free up space or get more storage.");
    fireEvent.click(within(sheet).getByRole("button", { name: "Free up space" }));
    expect(screen.queryByRole("dialog")).toBeNull();
    expect(screen.getByTestId("free-up-open")).toHaveTextContent("open");
    cleanup();
    // The same day, drawn again (a restart): not again.
    render(<StorageFullSheet space={makeSpace({ level: "full" })} onGetMore={onGetMore} />);
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("with the safety net off it says calls aren't recorded; Get more and Not now close it", () => {
    const onGetMore = vi.fn();
    render(<StorageFullSheet space={makeSpace({ level: "full", full_device_days: 0 })} onGetMore={onGetMore} />);
    const sheet = screen.getByRole("dialog", { name: "Storage full" });
    expect(sheet).toHaveTextContent("New calls aren't recorded until you free up space or get more storage.");
    fireEvent.click(within(sheet).getByRole("button", { name: "Upgrade" }));
    expect(onGetMore).toHaveBeenCalled();
    expect(screen.queryByRole("dialog")).toBeNull();
    window.localStorage.clear();
    cleanup();
    render(<StorageFullSheet space={makeSpace({ level: "full" })} onGetMore={onGetMore} />);
    fireEvent.click(screen.getByRole("button", { name: "Not now" }));
    expect(screen.queryByRole("dialog")).toBeNull();
  });

  it("not below full, nor with Unlimited storage", () => {
    render(<StorageFullSheet space={makeSpace({ level: "urgent" })} onGetMore={vi.fn()} />);
    render(<StorageFullSheet space={makeSpace({ level: "full", total_bytes: null })} onGetMore={vi.fn()} />);
    expect(screen.queryByRole("dialog")).toBeNull();
  });
});

describe("Settings › Storage's block", () => {
  it("used of total, the bar, what uses it, the hours left, the plan, the actions and the safety net", () => {
    render(<StorageSpaceView space={makeSpace({ bonus_bytes: 512 * MB, addon_bytes: GB })} held={{ count: 0, bytes: 0 }} />);
    const block = screen.getByTestId("storage-space");
    expect(block).toHaveAttribute("data-level", "warning");
    expect(block).toHaveTextContent("1.8 GB of 2 GB used");
    expect(within(block).getByRole("meter")).toHaveAttribute("aria-valuenow", "90");
    for (const part of ["Audio1.5 GB", "Screen moments200 MB", "Files80 MB", "Trash30 MB"]) expect(block).toHaveTextContent(part);
    expect(block).toHaveTextContent("You've used 90% of your storage");
    expect(block).toHaveTextContent("about 14 hours of calls left");
    expect(within(block).queryByRole("button")).toBeNull();
    expect(screen.getByRole("button", { name: "Free up space" })).toHaveClass("el-button--primary");
    // A plan without add-ons: Change plan by the plan, no Extra storage and no second Upgrade.
    expect(screen.getByRole("button", { name: "Change plan" })).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: /Upgrade|Get more storage/ })).toBeNull();
    expect(document.querySelector('[data-part="extra"]')).toBeNull();
    expect(screen.getByText("Free · 2 GB")).toBeInTheDocument();
    expect(screen.getByText("Bonus storage +512 MB · Extra storage +1 GB")).toBeInTheDocument();
    expect(within(block).getByText("What's using space")).toBeInTheDocument();
    expect(screen.getByText(/stay on this computer for up to 7 days/)).toBeInTheDocument();
    expect(screen.queryByText("Waiting on this computer")).toBeNull();
  });

  it("what waits here while the storage is full", () => {
    render(<StorageSpaceView space={makeSpace({ level: "full" })} held={{ count: 2, bytes: 140 * MB }} />);
    expect(screen.getByText("Waiting on this computer")).toBeInTheDocument();
    expect(screen.getByText("2 recordings · 140 MB")).toBeInTheDocument();
  });

  it("Unlimited: no bar, no Get more, no safety net", () => {
    const space = makeSpace({ total_bytes: null, percent: null, level: "ok", used_bytes: 40 * GB, plan: { key: "business", name: "Business", storage_bytes: null } });
    render(<StorageSpaceView space={space} held={{ count: 0, bytes: 0 }} />);
    expect(screen.getByTestId("storage-space")).toHaveTextContent("40 GB used");
    expect(screen.queryByRole("meter")).toBeNull();
    expect(screen.queryByRole("button", { name: /Upgrade|Get more storage/ })).toBeNull();
    expect(screen.getByText("Business · Unlimited")).toBeInTheDocument();
    expect(screen.queryByTestId("storage-safety-net")).toBeNull();
  });

  it("reads the storage, follows the core's status, and keeps the earlier row on an older server", async () => {
    respond("storage_space", makeSpace({ level: "ok", percent: 40, used_bytes: Math.round(0.8 * GB) }));
    respond("app_status", makeStatus());
    render(<StorageSpaceRows fallback={<p>Earlier row</p>} />);
    await flush();
    expect(screen.getByTestId("storage-space")).toHaveTextContent("819.2 MB of 2 GB used");
    await act(() => emitEvent("app:status", makeStatus({ storage: makeSpace({ level: "full", used_bytes: 2 * GB }), storageHeld: { count: 1, bytes: 30 * MB } })));
    expect(screen.getByTestId("storage-space")).toHaveAttribute("data-level", "full");
    expect(screen.getByText("1 recording · 30 MB")).toBeInTheDocument();
    cleanup();
    resetTauriMock();
    respond("entitlements", null);
    respond("storage_space", null);
    respond("app_status", makeStatus());
    render(<StorageSpaceRows fallback={<p>Earlier row</p>} />);
    await flush();
    expect(screen.getByText("Earlier row")).toBeInTheDocument();
    expect(screen.queryByTestId("storage-space")).toBeNull();
  });
});

describe("hours of calls left", () => {
  it("are the server's own (hours_left), whatever the rate; none when the server says none", async () => {
    const { hoursLeftLine } = await import("../../lib/storage");
    expect(hoursLeftLine(makeSpace({ hours_left: 7.4, bytes_per_hour: 28 * MB }))).toBe("about 7 hours of calls left");
    expect(hoursLeftLine(makeSpace({ hours_left: 7.4, bytes_per_hour: 14 * MB }))).toBe("about 7 hours of calls left");
    expect(hoursLeftLine(makeSpace({ hours_left: null, bytes_per_hour: 28 * MB }))).toBeNull();
  });

  it("no file of the app works them out from a rate of its own (STO-E changes the server's)", () => {
    const files: string[] = [];
    const walk = (dir: string) => {
      for (const name of readdirSync(dir)) {
        const path = join(dir, name);
        if (statSync(path).isDirectory()) walk(path);
        else if (/\.(ts|tsx)$/.test(name) && !/\.test\.|test[\\/]|gallery/.test(path)) files.push(path);
      }
    };
    walk(src);
    const found = files.filter((f) => /bytes_per_hour\s*[*/]|\/\s*\(?\s*1[0-9]\s*\*\s*(MB|MiB|1024)|MB_PER_HOUR|BYTES_PER_HOUR/.test(readFileSync(f, "utf8")));
    expect(found).toEqual([]);
  });
});

describe("a recording's audio in the Trash", () => {
  it("says so in place of the player, and Restore audio brings it back", async () => {
    const restored = { id: "s1", audio_deleted_at: null };
    respond("session_audio_restore", restored);
    const onRestored = vi.fn();
    const say = vi.fn();
    render(<AudioTrashLine id="s1" state="trash" onRestored={onRestored} onGone={vi.fn()} say={say} />);
    expect(screen.getByTestId("audio-trash")).toHaveTextContent(AUDIO_IN_TRASH_TEXT);
    fireEvent.click(screen.getByRole("button", { name: "Restore audio" }));
    await flush();
    expect(callsOf("session_audio_restore")).toEqual([{ id: "s1" }]);
    expect(onRestored).toHaveBeenCalledWith(restored);
    expect(say).toHaveBeenCalledWith("Audio restored");
  });

  it("gone for good once the Trash let go of it: the line says so, without the button", async () => {
    fail("session_audio_restore", AUDIO_GONE_TEXT);
    const onGone = vi.fn();
    const { rerender } = render(<AudioTrashLine id="s1" state="trash" onRestored={vi.fn()} onGone={onGone} />);
    fireEvent.click(screen.getByRole("button", { name: "Restore audio" }));
    await flush();
    expect(onGone).toHaveBeenCalled();
    rerender(<AudioTrashLine id="s1" state="gone" onRestored={vi.fn()} onGone={onGone} />);
    expect(screen.getByTestId("audio-trash")).toHaveTextContent(AUDIO_GONE_TEXT);
    expect(screen.queryByRole("button", { name: "Restore audio" })).toBeNull();
  });
});

describe("the storage in Urdu", () => {
  it("every word the storage's files give to t() or tc() has its Urdu, and the core's two lines too", () => {
    const keys = new Set<string>([AUDIO_IN_TRASH_TEXT, AUDIO_GONE_TEXT, PILL_NOT_RECORDED]);
    for (const file of ["lib/storage.ts", "v2/storage/StorageBanner.tsx", "v2/storage/FreeUpSheet.tsx", "v2/storage/StorageSpaceRows.tsx", "v2/settings/pages/StorageV2.tsx", "v2/storage/AudioTrash.tsx", "v2/storage/StorageFullSheet.tsx", "v2/controls/NotRecordedCard.tsx", "v2/library/QueueV2.tsx", "v2/shell/RecordButton.tsx", "lib/pending.ts"]) {
      const path = join(src, file);
      for (const found of textsIn(path, readFileSync(path, "utf8"))) if (found.translated) keys.add(found.text);
    }
    expect(keys.size).toBeGreaterThan(50);
    expect([...keys].filter((key) => !(key in ur))).toEqual([]);
  });

  it("the banner and the block read right to left, the sizes as values", async () => {
    await act(() => setLanguage("ur", { root: false }));
    render(<StorageBanner space={makeSpace({ level: "full" })} onFreeUp={vi.fn()} onGetMore={vi.fn()} />);
    const banner = screen.getByTestId("storage-banner");
    expect(banner.textContent).not.toMatch(/Storage|Free up space|Upgrade/);
    expect(within(banner).getByRole("button", { name: "جگہ خالی کریں" })).toBeInTheDocument();
    render(<StorageSpaceView space={makeSpace()} held={{ count: 2, bytes: 140 * MB }} />);
    const block = screen.getByTestId("storage-space");
    expect(block.textContent).toContain("1.8 GB");
    expect(block.textContent).not.toMatch(/used|calls left|Audio/);
    expect(block.querySelector(".el-storage-space__used")).toHaveAttribute("dir", "rtl");
  });
});

describe("Get more storage opens the website's page (STO-D, contract 2.0.0-an)", () => {
  const MORE = "https://echo.example.test/app/settings/storage/more";
  function Probe() {
    const sheet = useUpgradeSheet();
    return <p data-testid="upgrade-sheet">{sheet ? `open ${sheet.seq}` : "closed"}</p>;
  }
  afterEach(() => closeUpgradeSheet());

  it("with get_more_url: the page, the banner and the full sheet open it in the browser, not the upgrade sheet", async () => {
    respond("storage_get_more_open", null);
    const space = makeSpace({ level: "full", addons_allowed: true, get_more_url: MORE });
    render(<><Probe /><StorageSpaceView space={space} held={{ count: 0, bytes: 0 }} /></>);
    fireEvent.click(within(document.querySelector('[data-part="extra"]') as HTMLElement).getByRole("button", { name: "Get more storage" }));
    await flush();
    expect(callsOf("storage_get_more_open")).toEqual([{ url: MORE }]);
    expect(screen.getByTestId("upgrade-sheet")).toHaveTextContent("closed");
    cleanup();
    render(<><Probe /><StorageBanner space={space} onFreeUp={vi.fn()} onGetMore={() => openGetMore(null, space)} /></>);
    fireEvent.click(within(screen.getByTestId("storage-banner")).getByRole("button", { name: "Get more storage" }));
    await flush();
    expect(callsOf("storage_get_more_open")).toHaveLength(2);
    expect(screen.getByTestId("upgrade-sheet")).toHaveTextContent("closed");
  });

  it("without it (an older server): the app's upgrade as before", async () => {
    render(<><Probe /><StorageSpaceView space={makeSpace({ addons_allowed: true })} held={{ count: 0, bytes: 0 }} /></>);
    fireEvent.click(screen.getByRole("button", { name: "Get more storage" }));
    await flush();
    expect(callsOf("storage_get_more_open")).toEqual([]);
    expect(screen.getByTestId("upgrade-sheet")).toHaveTextContent(/^open/);
  });

  it("the core refusing the page (another host) falls back to the app's upgrade", async () => {
    fail("storage_get_more_open", "That page is not on your server.");
    render(<><Probe /><StorageSpaceView space={makeSpace({ addons_allowed: true, get_more_url: "https://elsewhere.example/more" })} held={{ count: 0, bytes: 0 }} /></>);
    fireEvent.click(screen.getByRole("button", { name: "Get more storage" }));
    await flush();
    expect(callsOf("storage_get_more_open")).toHaveLength(1);
    expect(screen.getByTestId("upgrade-sheet")).toHaveTextContent(/^open/);
  });

  it("the running add-ons under Extra storage, each with the day it ends", () => {
    const addons = [{ id: 7, name: "+5 GB", bytes: 5 * GB, period: "month", starts_at: "2026-12-15T10:00:00+00:00", ends_at: "2027-01-15T10:00:00+00:00" }];
    render(<StorageSpaceView space={makeSpace({ addon_bytes: 5 * GB, addons })} held={{ count: 0, bytes: 0 }} />);
    const row = screen.getByText("+5 GB").closest("li")!;
    expect(row).toHaveTextContent("+5 GB");
    expect(row).toHaveTextContent("Until 15 Jan 2027");
  });

  it("in Urdu an add-on's day is in Urdu, as every other date in the Urdu window", async () => {
    await act(() => setLanguage("ur", { root: false }));
    const addons = [{ id: 7, name: "+5 GB", bytes: 5 * GB, period: "month", starts_at: "2026-12-15T10:00:00+00:00", ends_at: "2027-01-15T10:00:00+00:00" }];
    render(<StorageSpaceView space={makeSpace({ addon_bytes: 5 * GB, addons })} held={{ count: 0, bytes: 0 }} />);
    const row = screen.getByText("+5 GB").closest("li")!;
    // The window's Urdu date ("15 جنوری، 2027", as every other), never the English month.
    expect(row).toHaveTextContent(/15 جنوری، 2027.? تک/);
    expect(row.textContent).not.toMatch(/Jan/);
  });
});
