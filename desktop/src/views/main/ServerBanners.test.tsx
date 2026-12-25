import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { backAbout, isHoldMessage, ServerBanners, showsAnnouncement, updateBannerLine } from "./ServerBanners";
import MainApp from "./MainApp";
import { callsOf, emitEvent, flushAsync, resetTauriMock, respond } from "../../test/tauri";
import { makeItem, makeSettings, makeStatus, anyTarget } from "../../test/fixtures";
import { MAINTENANCE_TEXT, UPDATE_REQUIRED_TEXT, type ServerNotices } from "../../lib/ipc";
import { clockTime, setClock24 } from "../../lib/format";
import { dateLocale, FSI, PDI, resetLanguageForTests, setLanguage } from "../../i18n";
import { restartForTests } from "../../components/StateBanner";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const NONE: ServerNotices = { appUpdate: null, announcement: null, maintenance: null, waiting: null };
const UPDATE = { minimum: "1.6.0", required: true, refused: false, message: "Please update EchoLedger to 1.6.0 or later.", url: "https://ledger.example.test/downloads" };

beforeEach(() => {
  resetTauriMock();
  window.localStorage.clear();
  setClock24(false);
});
afterEach(async () => {
  await flushAsync();
  vi.useRealTimers();
  vi.restoreAllMocks();
  resetLanguageForTests();
});

describe("what the server says to every app (v1.6, P2.7)", () => {
  it("shows nothing when the server says nothing", () => {
    const { container } = render(<ServerBanners server={NONE} notify={vi.fn()} />);
    expect(container).toBeEmptyDOMElement();
  });

  it("asks for the update; Update tries the app's own updater first, then the Downloads page", async () => {
    respond("update_check", { phase: "up_to_date", current: "1.5.0", version: null, notes: null, checkedAt: null, message: null, progress: null });
    respond("server_page_open", undefined);
    const notify = vi.fn();
    render(<ServerBanners server={{ ...NONE, appUpdate: UPDATE }} notify={notify} />);
    const banner = screen.getByTestId("app-update");
    expect(banner).toHaveTextContent("Please update EchoLedger to 1.6.0 or later.");
    expect(banner).toHaveClass("warn");
    expect(banner).not.toHaveTextContent("no longer accepts");
    fireEvent.click(within(banner).getByRole("button", { name: "Update" }));
    await waitFor(() => expect(callsOf("server_page_open")).toEqual([{ page: "downloads", serverUrl: null }]));
    expect(callsOf("update_check")).toHaveLength(1);
    expect(notify).toHaveBeenCalledWith("The Downloads page opened in your browser", false, anyTarget);
  });

  it("lets the updater do it when it has a newer build", async () => {
    respond("update_check", { phase: "downloading", current: "1.5.0", version: "1.6.0", notes: null, checkedAt: null, message: null, progress: 10 });
    const notify = vi.fn();
    render(<ServerBanners server={{ ...NONE, appUpdate: UPDATE }} notify={notify} />);
    fireEvent.click(screen.getByRole("button", { name: "Update" }));
    await waitFor(() => expect(notify).toHaveBeenCalledWith("Downloading the update. EchoLedger says when it is ready to restart.", false, anyTarget));
    expect(callsOf("server_page_open")).toHaveLength(0);
  });

  it("says plainly that a refused version waits, and keeps the recordings", () => {
    render(<ServerBanners server={{ ...NONE, appUpdate: { ...UPDATE, refused: true }, waiting: "update_required" }} notify={vi.fn()} />);
    const banner = screen.getByTestId("app-update");
    expect(banner).toHaveClass("danger");
    // One short sentence on the banner; the details behind Learn more.
    const details = within(banner).getByText("The server no longer accepts this version: your recordings wait on this computer and upload after the update.");
    expect(details).not.toBeVisible();
    fireEvent.click(within(banner).getByRole("button", { name: "Learn more" }));
    expect(details).toBeVisible();
    expect(within(banner).queryByRole("button", { name: /Close/ })).not.toBeInTheDocument();
  });

  it("asks again after a restart while this version is still refused; a dated maintenance stays closed", () => {
    const until = new Date(Date.now() + 3_600_000).toISOString();
    const server = { ...NONE, appUpdate: { ...UPDATE, refused: true }, maintenance: { message: "Upgrading the database.", until }, waiting: "update_required" as const };
    const first = render(<ServerBanners server={server} notify={vi.fn()} />);
    for (const id of ["app-update", "maintenance"]) fireEvent.click(within(screen.getByTestId(id)).getByRole("button", { name: "Dismiss" }));
    first.unmount();
    restartForTests();
    render(<ServerBanners server={server} notify={vi.fn()} />);
    expect(screen.getByTestId("app-update")).toBeInTheDocument();
    expect(screen.queryByTestId("maintenance")).toBeNull();
  });

  it("shows maintenance as a quiet line that says when it ends and that uploads wait", () => {
    const until = new Date(Date.now() + 3_600_000);
    until.setSeconds(0, 0);
    render(<ServerBanners server={{ ...NONE, maintenance: { message: "Upgrading the database.", until: until.toISOString() }, waiting: "maintenance" }} notify={vi.fn()} />);
    const banner = screen.getByTestId("maintenance");
    expect(banner).toHaveClass("quiet");
    expect(banner).toHaveTextContent("Upgrading the database.");
    expect(banner).toHaveTextContent("Recordings and uploads wait on this computer and go when it is back.");
    expect(banner).toHaveTextContent(/Back about/);
    expect(within(banner).getByText(/Recordings and uploads wait/)).not.toBeVisible();
  });

  it("closes an announcement for its text, remembers it, and shows the next one", () => {
    const announcement = { text: "New: Send to WhatsApp from any recording.", level: "info", until: null };
    const { unmount } = render(<ServerBanners server={{ ...NONE, announcement }} notify={vi.fn()} />);
    expect(screen.getByTestId("announcement")).toHaveClass("info");
    fireEvent.click(screen.getByRole("button", { name: "Dismiss" }));
    expect(screen.queryByTestId("announcement")).not.toBeInTheDocument();
    unmount();
    const again = render(<ServerBanners server={{ ...NONE, announcement }} notify={vi.fn()} />);
    expect(screen.queryByTestId("announcement")).not.toBeInTheDocument();
    again.unmount();
    render(<ServerBanners server={{ ...NONE, announcement: { text: "Maintenance on Sunday at 02:00.", level: "warning", until: null } }} notify={vi.fn()} />);
    expect(screen.getByTestId("announcement")).toHaveClass("warn");
  });

  it("keeps an announcement up only until its time", () => {
    const now = Date.parse("2026-11-09T10:00:00Z");
    const a = { text: "Hello", level: "info", until: "2026-11-09T12:00:00Z" };
    expect(showsAnnouncement(a, [], now)).toBe(true);
    expect(showsAnnouncement(a, [], Date.parse("2026-11-09T12:00:00Z"))).toBe(false);
    expect(showsAnnouncement({ ...a, until: null }, [], now)).toBe(true);
    expect(showsAnnouncement({ ...a, until: "soon" }, [], now)).toBe(true);
    expect(showsAnnouncement(a, ["Hello"], now)).toBe(false);
    expect(showsAnnouncement({ ...a, text: "  " }, [], now)).toBe(false);
    expect(showsAnnouncement(null, [], now)).toBe(false);
  });

  it("says when maintenance should end, only while it is ahead", () => {
    const now = new Date(2026, 10, 9, 10, 0);
    expect(backAbout(new Date(2026, 10, 9, 11, 30).toISOString(), now)).toBe("Back about 11:30 AM.");
    expect(backAbout(new Date(2026, 10, 10, 9, 0).toISOString(), now)).toMatch(/^Back about Nov 10, 9:00 AM\.$/);
    expect(backAbout(new Date(2026, 10, 9, 9, 0).toISOString(), now)).toBe("");
    expect(backAbout(null, now)).toBe("");
  });

  it("says the update and maintenance in Urdu in an Urdu window; an admin's own message stays as it was written", async () => {
    // A fixed morning: an hour from now is the same day, so the banner says only the time (see the 23:30 case below).
    vi.useFakeTimers({ toFake: ["Date"], now: new Date(2026, 10, 9, 10, 0) });
    await setLanguage("ur", { root: false });
    const until = new Date(Date.now() + 3_600_000);
    render(<ServerBanners server={{ ...NONE, appUpdate: { ...UPDATE, refused: true }, maintenance: { message: MAINTENANCE_TEXT, until: until.toISOString() }, waiting: "maintenance" }} notify={vi.fn()} />);
    const update = screen.getByTestId("app-update");
    expect(update).toHaveTextContent(`براہ کرم EchoLedger کو ${FSI}1.6.0${PDI} یا اس کے بعد کے ورژن پر اپ ڈیٹ کریں۔`);
    expect(update).toHaveTextContent("سرور اب یہ ورژن قبول نہیں کرتا");
    expect(within(update).getByRole("button", { name: "اپ ڈیٹ کریں" })).toBeInTheDocument();
    fireEvent.click(within(update).getByRole("button", { name: "مزید جانیں" }));
    expect(within(update).getByRole("button", { name: "کم دکھائیں" })).toHaveAttribute("aria-expanded", "true");
    const maintenance = screen.getByTestId("maintenance");
    expect(maintenance).toHaveTextContent("سرور کی دیکھ بھال جاری ہے۔");
    expect(maintenance).toHaveTextContent(`تقریباً ${FSI}${clockTime(until)}${PDI} تک واپس آ جائے گا۔`);
    expect(maintenance).toHaveTextContent("ریکارڈنگز اور اپ لوڈز اس کمپیوٹر پر انتظار کرتے ہیں");
    expect(`${update.textContent}${maintenance.textContent}`).not.toMatch(/Please|Back about|Recordings|maintenance|Update|Learn more|Show less/);
    expect(updateBannerLine({ minimum: "1.6.0", message: "نیا ورژن ڈاؤن لوڈز کے صفحے پر ہے۔" })).toBe("نیا ورژن ڈاؤن لوڈز کے صفحے پر ہے۔");
    expect(updateBannerLine({ minimum: "1.6.0", message: "Version 1.6 is required from Monday." })).toBe("Version 1.6 is required from Monday.");
  });

  it("at 23:30 a maintenance that ends in an hour ends tomorrow, so the Urdu banner says the date with the time", async () => {
    vi.useFakeTimers({ toFake: ["Date"], now: new Date(2026, 10, 9, 23, 30) });
    await setLanguage("ur", { root: false });
    const until = new Date(Date.now() + 3_600_000);
    render(<ServerBanners server={{ ...NONE, maintenance: { message: MAINTENANCE_TEXT, until: until.toISOString() }, waiting: "maintenance" }} notify={vi.fn()} />);
    const day = until.toLocaleDateString(dateLocale(), { month: "short", day: "numeric" });
    const maintenance = screen.getByTestId("maintenance");
    expect(maintenance).toHaveTextContent(`تقریباً ${FSI}${day}${PDI}، ${FSI}${clockTime(until)}${PDI} تک واپس آ جائے گا۔`);
    expect(maintenance).not.toHaveTextContent(`تقریباً ${FSI}${clockTime(until)}${PDI} تک`);
  });

  it("knows the core's two sentences for a held request", () => {
    expect(isHoldMessage(MAINTENANCE_TEXT)).toBe(true);
    expect(isHoldMessage(UPDATE_REQUIRED_TEXT)).toBe(true);
    expect(isHoldMessage("Server returned 500.")).toBe(false);
  });
});

describe("the main window while the server holds the work (v1.6, P2.7)", () => {
  async function renderApp(server: ServerNotices, extra: Parameters<typeof makeStatus>[0] = {}) {
    respond("app_status", makeStatus({ server, ...extra }));
    respond("library_list", [makeItem("a", { title: "Zoom with Acme" })]);
    respond("library_refresh", [makeItem("a", { title: "Zoom with Acme" })]);
    respond("get_settings", makeSettings());
    respond("list_clients", { data: [] });
    render(<MainApp />);
    await screen.findByRole("heading", { name: "Library", level: 1 });
    await flushAsync();
  }

  it("shows the banners above the page, and the waiting recordings as waiting, not uploading", async () => {
    await renderApp({ ...NONE, maintenance: { message: MAINTENANCE_TEXT, until: null }, waiting: "maintenance" }, { pendingUploads: 2 });
    expect(screen.getByTestId("maintenance")).toHaveTextContent("The server is in maintenance.");
    const sidebar = document.querySelector(".sidebar") as HTMLElement;
    expect(within(sidebar).getByText("2 recordings wait: the server is in maintenance")).toBeInTheDocument();
    expect(within(sidebar).queryByText(/Uploading/)).not.toBeInTheDocument();
  });

  it("never shows a held request as a failure", async () => {
    await renderApp(NONE);
    await emitEvent("app:error", MAINTENANCE_TEXT);
    expect(screen.getByRole("status")).toHaveTextContent(MAINTENANCE_TEXT);
    expect(screen.getByRole("status")).not.toHaveClass("error");
    await emitEvent("app:error", "The server could not be reached.");
    expect(screen.getByRole("alert")).toHaveClass("error");
  });

  it("asks for the update when this version is refused, and says the recordings wait", async () => {
    await renderApp({ ...NONE, appUpdate: { ...UPDATE, refused: true }, waiting: "update_required" }, { pendingUploads: 1 });
    expect(screen.getByTestId("app-update")).toHaveTextContent("your recordings wait on this computer");
    expect(within(document.querySelector(".sidebar") as HTMLElement).getByText("1 recording waits: update EchoLedger")).toBeInTheDocument();
  });
});
