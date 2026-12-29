// The desktop v2 screens the checks open (the gallery's sample screens and the app's own v2 screens in fixture mode,
// scripts/screens/main.tsx), with the steps that reach each one. The bug bash (bugbash.mjs) checks every one; the Gate
// 3 set (shoot.mjs --app) photographs the ones GATE3 names.
import { LAUNCH_CA_FLAGS } from "../caFlagsSwitch.ts";

export const FLAGS = "ui_v2.ask,ui_v2.shell,ui_v2.library,ui_v2.settings,ui_v2.setup_health,ui_v2.home,ui_v2.live,live_assist,ui_v2.recording_controls,ui_v2.after_call";
// The flags the launch turns on for everyone (Call Assistant's card, Get ready, its names and its tiers, the "Record?"
// prompt and the privacy switches), from the one list the launch-flags tests run with: pictures of the app as people will
// see it add these to FLAGS.
export const LAUNCH_FLAGS = LAUNCH_CA_FLAGS.join(",");
export const app = (screen) => `scripts/screens/index.html?screen=${screen}&uiflags=${FLAGS}`;
/** The app as people will see it: the v2 screens' FLAGS with the launch's (LAUNCH_FLAGS). Every case opens it. */
export const appAtLaunch = (screen) => `${app(screen)},${LAUNCH_FLAGS}`;
/** Every Call Assistant flag (src/v2/flags.ts CA_FLAG_NAMES, held to it by flags.test.ts), as the owner turns them on together. */
export const CA_FLAGS = "ca_screen_help,ca_project_folder,ca_mic_prompt_v2,ca_privacy_v2,ca_card_v2,ca_names,ca_prep_v2,ca_tiers,ca_phone_view";
/** The Call Assistant flags a picture script asks for: the launch's (`own`, LAUNCH_FLAGS), or every one with CA_FLAGS_ON=1. */
export const caFlags = (own) => (process.env.CA_FLAGS_ON === "1" ? CA_FLAGS : own);
/** Where a picture script writes with CA_FLAGS_ON=1: docs/design/screens/desktop/ca-flags-on/<name>. */
export const caFlagsFolder = (name) => (process.env.CA_FLAGS_ON === "1" ? `ca-flags-on/${name}` : null);

// How each app screen is reached in the launch's app, shared by the checks (CASES below, a11y.mjs): a rail place by its
// id, Home from the palette, a recording from the Library's list, Settings by its group in the panel.
const rail = (page) => page.locator('nav[data-nav="main"]');
/** The rail places' English names at launch, for a short window that keeps a place in ⋯ More. */
const PLACE_NAMES = { library: "Library", projects: "Projects", live: "Tools", coach: "Assistant", ask: "Ask", activity: "Activity", settings: "Settings" };
/**
 * A narrow window's panel, opened over the page (the rail's current place opens it), is closed again: the page under it
 * is what a step goes on with.
 */
export const closePanel = async (page) => {
  const close = page.locator(".el-panel--flyout").getByRole("button", { name: "Close panel", exact: true }).first();
  if (await close.isVisible().catch(() => false)) {
    await close.click();
    await page.waitForTimeout(400);
  }
};
/** A rail place by its id (NavRail's data-place), whatever the launch calls it: "live" is Tools, "coach" Assistant. */
export const place = (id) => async (page) => {
  const item = rail(page).locator(`[data-place="${id}"]`).first();
  if (PLACE_NAMES[id] && !(await item.isVisible().catch(() => false))) {
    await rail(page).getByRole("button", { name: /^More|^مزید/ }).first().click();
    await page.getByRole("menuitem", { name: PLACE_NAMES[id], exact: true }).first().click();
  } else await item.click();
  await page.waitForTimeout(1200);
  await closePanel(page);
};
/** A command by its words in the palette (Ctrl+K): Home is no longer a rail place (REC-04) but the palette's "Home". */
export const palette = (words) => async (page) => {
  await closePanel(page);
  await page.keyboard.press("Control+K");
  await page.waitForTimeout(400);
  await page.keyboard.type(words);
  await page.waitForTimeout(400);
  await page.keyboard.press("Enter");
  await page.waitForTimeout(1200);
  await closePanel(page);
};
export const steps = (...all) => async (page, lang) => {
  for (const step of all) await step(page, lang);
};
export const click = (name, wait = 900) => async (page) => {
  await page.getByRole("button", { name, exact: true }).first().click();
  await page.waitForTimeout(wait);
};
export const tab = (name, wait = 800) => async (page) => {
  await page.getByRole("tab", { name, exact: true }).first().click();
  await page.waitForTimeout(wait);
};
/** An item of the place's panel by its name (Trash, Live Translate): a narrow window's panel opened for it, then closed. */
export const fromPanel = (name, wait = 900) => async (page) => {
  const item = page.locator(".el-panel").getByRole("button", { name, exact: true }).first();
  if (!(await item.isVisible().catch(() => false))) {
    await page.locator(".el-root").getByRole("button", { name: /^Show the .* panel$|پینل دکھائیں/ }).first().click();
    await page.waitForTimeout(500);
  }
  await item.click();
  await page.waitForTimeout(wait);
  await closePanel(page);
};
/** The Library's first recording (its row, by the recording it opens). */
export const firstRecording = steps(place("library"), async (page) => {
  await page.locator("button[data-row-id]").first().click();
  await page.waitForTimeout(1200);
});
/** The sample recording with screen moments. */
export const northwind = steps(place("library"), click("Weekly sync with Northwind", 1500));
/** Its first screen moment, opened from the Screens strip. */
export const screenMoment = steps(northwind, async (page) => {
  await page.locator(".el-screens-strip").getByRole("button").first().click();
  await page.waitForTimeout(800);
});
/** Call Assistant's hub, a Job interview's Get ready opened (by its kind, in any language). */
export const prep = steps(place("coach"), async (page) => {
  await page.locator('.el-hub-choice[data-kind="interview"]').click();
  await page.waitForTimeout(800);
});
/**
 * Settings is two levels: a group from the panel's list (a narrow window's panel opened for it, then closed), whose page
 * holds its pages as sections. `section` scrolls one into view; `open` opens a row's own page (Replacements) by its name;
 * `press` presses a control by its selector (a row's own, by its setting id).
 */
export const settings = (group, { section, open, press } = {}) => async (page) => {
  const inPanel = page.locator(".el-panel").getByRole("button", { name: group, exact: true }).first();
  // A narrow window has the groups on Settings' own page; on any other page its panel is opened for them.
  const onPage = page.locator("[data-v2=settings]").getByRole("button", { name: group, exact: true }).first();
  const beside = await inPanel.isVisible().catch(() => false);
  if (!beside && (await onPage.isVisible().catch(() => false))) await onPage.click();
  else {
    if (!beside) {
      await page.locator(".el-root").getByRole("button", { name: /^Show the .* panel$|پینل دکھائیں/ }).first().click();
      await page.waitForTimeout(500);
    }
    await inPanel.click();
  }
  await page.getByRole("heading", { name: group, exact: true }).first().waitFor();
  const close = page.locator(".el-panel--flyout").getByRole("button", { name: "Close panel", exact: true }).first();
  if (await close.isVisible().catch(() => false)) await close.click();
  await page.waitForTimeout(900);
  if (section) await page.getByRole("heading", { name: section, exact: true }).first().scrollIntoViewIfNeeded();
  if (open) await click(open)(page);
  if (press) {
    await page.locator(press).first().click();
    await page.waitForTimeout(500);
  }
};
/** Shortcuts & start-up with Dictation's global shortcut listening for new keys. */
export const changeDictation = settings("Shortcuts & start-up", { press: '[data-setting="shortcuts.global.dictation"] button[aria-pressed]' });
/** Plan & usage on Free with every feature shown. */
export const everyFeature = steps(settings("Account & plan", { section: "Plan & usage" }), async (page) => {
  await page.getByRole("button", { name: "See every feature" }).first().click();
  await page.waitForTimeout(500);
});
/** Help (the palette opens it at every width: the rail has it only when there is room) and its Guides. */
export const help = palette("Help");
export const guides = steps(help, tab("Guides"));
/** A guide that opens one of its pages (Mac check) by words in its name. */
const guide = (words) => steps(guides, async (page) => {
  await page.getByRole("button", { name: words }).first().click();
  await page.waitForTimeout(900);
});
/** Help's Mac check guide. */
export const macCheck = guide("Mac check");

/** Whether a gallery page was opened in Urdu (its steps then use the Urdu words). */
const urdu = (page) => new URL(page.url()).searchParams.get("lang") === "ur";
/** The sample lists (D14) by their English name, in the page's language. */
const LIST_UR = { Clients: "کلائنٹس", Home: "گھر", Family: "خاندان" };
const listChip = (page, name) => page.getByRole("group", { name: urdu(page) ? "فہرستیں" : "Lists" })
  .getByRole("button", { name: urdu(page) ? LIST_UR[name] : name, exact: true });

/** [name, kind, path (theme added), languages, steps] */
export const CASES = [
  ["g-library", "gallery", "?v2gallery&screen=library", ["en", "ur"]],
  ["g-recording", "gallery", "?v2gallery&screen=recording", ["en", "ur"]],
  ["g-plan", "gallery", "?v2gallery&screen=plan", ["en", "ur"]],
  ["g-settings", "gallery", "?v2gallery&screen=settings", ["en", "ur"]],
  ["g-library-error", "gallery", "?v2gallery&screen=library&state=error", ["en", "ur"]],
  ["g-assist", "gallery", "?v2gallery&screen=assist", ["en"]],
  ["g-kit", "gallery", "?v2gallery&screen=kit", ["en", "ur"]],
  ["g-kit-menus", "gallery", "?v2gallery&screen=kit", ["en", "ur"], async (page) => { await page.locator(".el-sortgroup").first().click(); await page.waitForTimeout(300); }],
  ["g-kit-scrolled", "gallery", "?v2gallery&screen=kit", ["en", "ur"], async (page) => { await page.locator(".g-kit-scroller").evaluate((el) => { el.scrollTop = el.scrollHeight; }); await page.waitForTimeout(300); }],
  ["g-lists", "gallery", "?v2gallery&screen=lists", ["en", "ur"]],
  ["g-lists-clients", "gallery", "?v2gallery&screen=lists", ["en", "ur"], async (page) => { await listChip(page, "Clients").click(); await page.waitForTimeout(300); }],
  ["g-lists-dialog", "gallery", "?v2gallery&screen=lists", ["en", "ur"], async (page) => {
    const ur = urdu(page);
    await page.getByRole("group", { name: ur ? "فہرستیں" : "Lists" }).getByRole("button", { name: ur ? "نئی فہرست" : "New list", exact: true }).click();
    await page.getByRole("textbox", { name: ur ? "فہرست کا نام" : "List name" }).fill(ur ? "سپلائرز" : "Suppliers");
    await page.getByRole("radio", { name: ur ? "نیلا" : "Blue" }).click();
    await page.getByRole("textbox").focus();
    await page.waitForTimeout(300);
  }],
  ["g-lists-addto", "gallery", "?v2gallery&screen=lists", ["en", "ur"], async (page) => { await page.locator('[data-row-id="r6"]').click({ button: "right", position: { x: 260, y: 28 } }); await page.waitForTimeout(300); }],
  ["g-lists-chipmenu", "gallery", "?v2gallery&screen=lists", ["en", "ur"], async (page) => {
    // Right-clicked low on the chip, so the menu opens under it and the chip stays in sight.
    const chip = listChip(page, "Home");
    const box = await chip.boundingBox();
    await chip.click({ button: "right", position: { x: box.width / 3, y: box.height - 2 } });
    await page.waitForTimeout(300);
  }],
  ["g-rows", "gallery", "?v2gallery&screen=rows", ["en", "ur"], async (page) => { await page.locator(".el-row--library").nth(3).hover(); await page.waitForTimeout(200); }],
  ["g-split", "gallery", "?v2gallery&screen=split", ["en", "ur"], async (page) => {
    // Open: the chevron by keyboard, so the menu's first item shows its focus. Focus: the chevron of its own case (the
    // last input was a key, so the ring shows). Hover: the pointer over the main part of its case.
    await page.locator('[data-case="open"] .el-split__more').focus();
    await page.keyboard.press("Enter");
    await page.waitForTimeout(150);
    await page.locator('[data-case="focus"] .el-split__more').evaluate((el) => el.focus());
    await page.locator('[data-case="hover"] .el-split__main').hover();
    await page.waitForTimeout(200);
  }],
  ["a-library", "app", appAtLaunch("library"), ["en"], place("library")],
  ["a-recording", "app", appAtLaunch("library"), ["en"], firstRecording],
  ["a-recording-screens", "app", appAtLaunch("library"), ["en"], northwind],
  ["a-screen-viewer", "app", appAtLaunch("library"), ["en"], screenMoment],
  ["a-trash", "app", appAtLaunch("library"), ["en"], fromPanel("Trash", 1200)],
  ["a-home", "app", appAtLaunch("library"), ["en"], palette("Home")],
  // The launch's names (LAUNCH_FLAGS): Live is Tools, Coach is Call Assistant (its page the hub, where a prep starts).
  ["a-live", "app", appAtLaunch("library"), ["en"], place("live")],
  ["a-live-translate", "app", appAtLaunch("library"), ["en"], steps(place("live"), fromPanel("Live Translate", 800))],
  ["a-live-translate-ended", "app", `${appAtLaunch("library")}&translate=ended`, ["en"], steps(place("live"), fromPanel("Live Translate", 800))],
  ["a-ask", "app", appAtLaunch("library"), ["en"], place("ask")],
  ["a-workspace", "app", appAtLaunch("project"), ["en"], steps(click("Acme Holdings", 1200), tab("Memory & instructions"))],
  ["a-workspace-menu", "app", appAtLaunch("project"), ["en"], steps(click("Acme Holdings", 1200), async (page) => { await page.getByRole("button", { name: "Project menu" }).click(); await page.waitForTimeout(300); })],
  ["a-prep", "app", `${appAtLaunch("library")}&assistant=1`, ["en"], prep],
  ["a-settings", "app", appAtLaunch("settings"), ["en"]],
  ["a-settings-page", "app", appAtLaunch("settings"), ["en"], settings("Recording")],
  ["a-setup", "app", appAtLaunch("settings-mac"), ["en"], settings("Setup & health")],
  ["a-help", "app", appAtLaunch("settings"), ["en"], help],
  ["a-help-guide", "app", appAtLaunch("settings"), ["en"], steps(guides, click("After a call", 800))],
  ["a-whats-new", "app", appAtLaunch("settings"), ["en"], steps(help, tab("What's new"))],
  ["a-contact", "app", appAtLaunch("settings"), ["en"], steps(help, tab("Contact support", 500))],
  ["a-set-voice", "app", appAtLaunch("settings"), ["en"], settings("Recording", { section: "Voice notes & dictation" })],
  ["a-set-replacements", "app", appAtLaunch("settings"), ["en"], settings("Recording", { open: "Replacements" })],
  ["a-set-snippets", "app", appAtLaunch("settings"), ["en"], settings("Recording", { open: "Snippets" })],
  ["a-set-history", "app", appAtLaunch("settings"), ["en"], settings("Recording", { open: "Recent dictations" })],
  ["a-set-captions", "app", appAtLaunch("settings"), ["en"], settings("Tools & overlays", { section: "Captions" })],
  ["a-set-caption-style", "app", appAtLaunch("settings"), ["en"], settings("Tools & overlays", { open: "Style" })],
  ["a-set-calls", "app", appAtLaunch("settings"), ["en"], settings("Recording", { section: "Calls & meetings" })],
  ["a-set-call-sites", "app", appAtLaunch("settings"), ["en"], settings("Recording", { open: "Call sites" })],
  ["a-set-language", "app", appAtLaunch("settings"), ["en"], settings("Transcription & language", { section: "Language" })],
  ["a-set-words", "app", appAtLaunch("settings"), ["en"], settings("Transcription & language", { section: "Custom words" })],
  ["a-set-key", "app", `${appAtLaunch("settings")}&plan=free`, ["en"], settings("Transcription & language", { section: "Transcription key" })],
  ["a-set-privacy", "app", appAtLaunch("settings"), ["en"], settings("Privacy & data")],
  ["a-set-consent", "app", appAtLaunch("settings"), ["en"], settings("Privacy & data", { open: "Recording consent" })],
  ["a-set-delete", "app", appAtLaunch("settings"), ["en"], settings("Privacy & data", { open: "Delete my account" })],
  ["a-set-lock", "app", appAtLaunch("settings"), ["en"], settings("Privacy & data", { section: "App lock" })],
  ["a-set-pin", "app", appAtLaunch("settings"), ["en"], settings("Privacy & data", { open: "PIN" })],
  ["a-set-security", "app", appAtLaunch("settings"), ["en"], settings("Account & plan", { section: "Sign-in & security" })],
  ["a-set-activity", "app", appAtLaunch("settings"), ["en"], settings("Account & plan", { open: "Sign-in activity" })],
  ["a-set-share", "app", appAtLaunch("settings"), ["en"], settings("Tools & overlays", { section: "Screen-share privacy" })],
  ["a-set-share-mac", "app", appAtLaunch("settings-mac"), ["en"], settings("Tools & overlays", { section: "Screen-share privacy" })],
  ["a-set-share-check", "app", appAtLaunch("settings-mac"), ["en"], settings("Tools & overlays", { open: "Check screen-share privacy" })],
  ["a-set-notifications", "app", appAtLaunch("settings"), ["en"], settings("Notifications")],
  ["a-set-mic", "app", appAtLaunch("settings"), ["en"], settings("Recording", { section: "Microphone & audio" })],
  ["a-set-mic-mac", "app", appAtLaunch("settings-mac"), ["en"], settings("Recording", { section: "Microphone & audio" })],
  ["a-set-screen", "app", `${appAtLaunch("settings")}&plan=pro`, ["en"], settings("Recording", { section: "Screen moments" })],
  ["a-set-excluded", "app", `${appAtLaunch("settings")}&plan=pro`, ["en"], settings("Recording", { open: "Never capture these apps" })],
  ["a-set-storage", "app", `${appAtLaunch("settings")}&plan=pro`, ["en"], settings("Storage")],
  ["a-set-appearance", "app", appAtLaunch("settings"), ["en"], settings("Appearance")],
  ["a-set-shortcuts", "app", appAtLaunch("settings"), ["en"], settings("Shortcuts & start-up", { section: "Keyboard shortcuts" })],
  ["a-set-shortcuts-mac", "app", appAtLaunch("settings-mac"), ["en"], changeDictation],
  ["a-set-profile", "app", appAtLaunch("settings"), ["en"], settings("Account & plan", { section: "Profile" })],
  ["a-set-plan-free", "app", `${appAtLaunch("settings")}&plan=free`, ["en"], everyFeature],
  ["a-set-plan-pro", "app", `${appAtLaunch("settings")}&plan=pro`, ["en"], settings("Account & plan", { section: "Plan & usage" })],
  ["a-set-plan-request", "app", `${appAtLaunch("settings")}&plan=free&request=awaiting_payment`, ["en"], settings("Account & plan", { section: "Plan & usage" })],
  ["a-set-plan-near", "app", `${appAtLaunch("settings")}&plan=pro&near=1`, ["en"], settings("Account & plan", { section: "Plan & usage" })],
  ["a-set-devices", "app", appAtLaunch("settings"), ["en"], settings("Account & plan", { section: "Devices" })],
  ["a-set-about", "app", appAtLaunch("settings"), ["en"], settings("About & help", { section: "About" })],
  ["a-set-technical", "app", appAtLaunch("settings"), ["en"], settings("About & help", { open: "Technical details" })],
  ["a-set-mac-check", "app", appAtLaunch("settings-mac"), ["en"], macCheck],
  ["a-set-mac-check-report", "app", appAtLaunch("settings-mac-check"), ["en"], macCheck],
  // The controls canvas is taller than the window (the pill below its fold, where nothing scrolls): opened by its keys.
  ["a-controls", "app", appAtLaunch("controls"), ["en"], async (page) => { await page.getByRole("button", { name: /Show the controls/ }).press("Enter"); await page.waitForTimeout(400); }],
];

/**
 * The Gate 3 desktop set (shoot.mjs --app): every v2 screen of the app once, as [file name, case above, what it is,
 * the element to scroll into view first]. Each is taken light in English, light right to left (lang=ur) and dark in
 * English, into docs/v2/gate3/desktop/app/, and listed in docs/v2/gate3/desktop/index.md.
 */
export const GATE3 = [
  ["home", "a-home", "Home"],
  ["library", "a-library", "Library"],
  ["recording", "a-recording", "A recording: player and transcript"],
  ["recording-screens", "a-recording-screens", "A recording's screen moments"],
  ["screen-viewer", "a-screen-viewer", "A screen moment, opened"],
  ["trash", "a-trash", "Trash"],
  ["project", "a-workspace", "A project's workspace"],
  ["live", "a-live", "Tools"],
  ["live-translate", "a-live-translate", "Tools › Live Translate", ".el-translate"],
  ["live-translate-ended", "a-live-translate-ended", "Tools › Live Translate, a session that ended on its own", ".el-translate__ended"],
  ["live-assist-prep", "a-prep", "Call Assistant: preparing a session"],
  ["recording-controls", "a-controls", "The recording controls window"],
  ["ask", "a-ask", "Ask"],
  ["settings", "a-settings", "Settings"],
  ["setup-health", "a-setup", "Settings › Setup & health (a Mac)"],
  ["help", "a-help", "Help"],
  ["help-guide", "a-help-guide", "Help › a guide"],
  ["whats-new", "a-whats-new", "Help › What's new"],
  ["contact", "a-contact", "Help › Contact support"],
  ["mac-check", "a-set-mac-check-report", "Help › Mac check, with its last report"],
  ["set-voice", "a-set-voice", "Settings › Voice notes & dictation"],
  ["set-replacements", "a-set-replacements", "Settings › Voice notes & dictation › Replacements"],
  ["set-snippets", "a-set-snippets", "Settings › Voice notes & dictation › Snippets"],
  ["set-history", "a-set-history", "Settings › Voice notes & dictation › Recent dictations"],
  ["set-captions", "a-set-captions", "Settings › Captions"],
  ["set-caption-style", "a-set-caption-style", "Settings › Captions › Style"],
  ["set-calls", "a-set-calls", "Settings › Calls & meetings"],
  ["set-call-sites", "a-set-call-sites", "Settings › Calls & meetings › Call sites"],
  ["set-language", "a-set-language", "Settings › Language"],
  ["set-words", "a-set-words", "Settings › Custom words"],
  ["set-key", "a-set-key", "Settings › Transcription key (Free)"],
  ["set-privacy", "a-set-privacy", "Settings › Privacy & data"],
  ["set-consent", "a-set-consent", "Settings › Privacy & data › Recording consent"],
  ["set-lock", "a-set-lock", "Settings › App lock"],
  ["set-security", "a-set-security", "Settings › Sign-in & security"],
  ["set-activity", "a-set-activity", "Settings › Sign-in & security › Sign-in activity"],
  ["set-share", "a-set-share", "Settings › Screen-share privacy"],
  ["set-share-check", "a-set-share-check", "Settings › Screen-share privacy › Check (a Mac)"],
  ["set-notifications", "a-set-notifications", "Settings › Notifications"],
  ["set-mic", "a-set-mic", "Settings › Microphone & audio"],
  ["set-screen", "a-set-screen", "Settings › Screen moments (Pro)"],
  ["set-excluded", "a-set-excluded", "Settings › Screen moments › Never capture these apps"],
  ["set-storage", "a-set-storage", "Settings › Storage"],
  ["set-appearance", "a-set-appearance", "Settings › Appearance"],
  ["set-shortcuts", "a-set-shortcuts", "Settings › Keyboard shortcuts"],
  ["set-profile", "a-set-profile", "Settings › Profile"],
  ["set-plan", "a-set-plan-free", "Settings › Plan & usage (Free, every feature shown)"],
  ["set-plan-pro", "a-set-plan-near", "Settings › Plan & usage (Pro, near its minutes)"],
  ["set-plan-request", "a-set-plan-request", "Settings › Plan & usage (a request waiting for payment)"],
  ["set-devices", "a-set-devices", "Settings › Devices"],
  ["set-about", "a-set-about", "Settings › About"],
  ["set-technical", "a-set-technical", "Settings › About › Technical details"],
];

/**
 * Design-review pictures (shoot.mjs --review=<id>): [file stem, case above, window widths]. Each is taken light and
 * dark, in English and Urdu, at every width given (the width then goes in the name: desktop-lists-800-dark-ur.png),
 * or at 1280 alone when none is given (desktop-lists-dialog-light-en.png), into the review's folder.
 */
export const REVIEWS = {
  D14: {
    dir: "docs/v2/design-review/D14",
    shots: [
      ["desktop-lists", "g-lists", [1280, 800]],
      ["desktop-lists-clients", "g-lists-clients", [1280, 800]],
      ["desktop-lists-dialog", "g-lists-dialog"],
      ["desktop-lists-addto", "g-lists-addto"],
      ["desktop-lists-chipmenu", "g-lists-chipmenu"],
    ],
  },
  // D12: the Library rows and the split Copy button.
  D12: {
    dir: "docs/v2/design-review/D12",
    shots: [
      ["desktop-rows", "g-rows", [1280, 800]],
      ["splitbutton", "g-split"],
    ],
  },
};
