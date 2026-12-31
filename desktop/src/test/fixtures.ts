// Builders for the wire types the UI receives from the Rust core.
import type {
  AfterCallState,
  AppStatus,
  AskPayload,
  Entitlements,
  OfferedPlan,
  UpgradeRequest,
  LibraryItem,
  MicUser,
  NavigatePayload,
  PendingItem,
  PlanInfo,
  PrivacyStatus,
  RecordingInfo,
  RecordingState,
  CallDone,
  CallGroup,
  ScreenMoment,
  Segment,
  SkippedItem,
  Settings,
  SiteRule,
  TranscriptDetail,
  UploadItem,
} from "../lib/ipc";
import UPGRADE_STAGES from "./upgradeStages.json";

export function makeStatus(overrides: Partial<AppStatus> = {}): AppStatus {
  return {
    paired: true,
    serverUrl: "https://ledger.example.test",
    deviceName: "Work laptop",
    pinned: true,
    recording: null,
    captionsLive: false,
    screensOn: false,
    dictationActive: false,
    autoMode: true,
    pendingUploads: 0,
    uploadErrors: [],
    shortcutErrors: [],
    levels: [0, 0],
    platform: "windows",
    paused: false,
    elapsedMs: 0,
    pillHidden: false,
    pendingDecisions: 0,
    failedUploads: 0,
    signIn: "sign-in-1",
    trayState: "idle",
    budget: "ok",
    plan: makePlan(),
    server: { appUpdate: null, announcement: null, maintenance: null, waiting: null },
    ...overrides,
  };
}

/** A v1.5 plan with every feature and no limits, the person a member of "Personal" (override what a test needs). */
export function makePlan(overrides: Partial<PlanInfo> = {}): PlanInfo {
  return {
    known: true,
    name: "Personal",
    liveTranslate: true,
    screenMoments: true,
    aiNotes: true,
    connector: true,
    monthlyMinutes: null,
    storageBytes: null,
    retentionDays: null,
    seats: null,
    usedMinutes: 0,
    usedStorageBytes: 0,
    workspace: "Personal",
    role: "owner",
    ...overrides,
  };
}

export function makeRecording(overrides: Partial<RecordingInfo> = {}): RecordingInfo {
  return {
    clientRef: "ref-1",
    mode: "call",
    sourceApp: "zoom",
    clientId: null,
    startedAt: "2026-10-24T09:00:00Z",
    backend: "process_loopback",
    ...overrides,
  };
}

export function makeSettings(overrides: Partial<Settings> = {}): Settings {
  return {
    serverUrl: "https://ledger.example.test",
    pins: ["sha256/abc"],
    deviceId: "dev-1",
    deviceName: "Work laptop",
    installId: null,
    signInId: null,
    shortcuts: {
      record_now: "CommandOrControl+Alt+R",
      toggle_captions: "CommandOrControl+Shift+Space",
      toggle_saving: "CommandOrControl+Shift+R",
      copy_last2_min: "CommandOrControl+Shift+C",
      dictation: "CommandOrControl+Shift+D",
      mark: "CommandOrControl+Shift+B",
      hide_all: "CommandOrControl+Alt+Shift+P",
      capture_screen: "CommandOrControl+Alt+Shift+M",
    },
    shortcutsVersion: 2,
    captionsOnRecord: true,
    assistEveryCall: false,
    recordingReminder: true,
    autoMode: true,
    hideFromSharing: "all",
    mainShareHide: null,
    shareNotice: false,
    oldWindowsSharing: "black_box",
    shareOneWindow: false,
    sendDiagnostics: false,
    overlayCorner: "bottom_right",
    autostart: false,
    menuBarIcon: true,
    menuBarTimer: true,
    dockBadge: true,
    closeQuits: false,
    closeTipShown: false,
    trayTipShown: false,
    dictationOutput: "type",
    clientId: null,
    consentAcknowledged: false,
    afterCall: "ask",
    afterCallNotice: false,
    askWhen: "after",
    callWindowOpens: "always",
    cardHintSeen: true,
    cardStreak: null,
    alwaysOffered: false,
    skipCallsShorterThanS: 10,
    askUnknownApps: false,
    siteRules: [],
    captionLines: 3,
    pillPosition: null,
    pillDisplays: [],
    assistCardPosition: null,
    assistCardOffset: null,
    assistHintLevel: null,
    assistAnswerLanguages: {},
    assistThinking: null,
    assistScreenHelp: false,
    assistPhoneActions: true,
    errorReports: true,
    screenHelpTarget: "auto",
    assistStyleReset: false,
    assistHeadphonesTip: false,
    captionOffset: null,
    captionPlace: null,
    captionPlaceShareLine: false,
    privateCallsMigrated: false,
    privateCallsNotice: false,
    assistCardPlace: null,
    floatingPlaces: { captions: [], assist: [] },
    dictationPlace: null,
    afterCallPlace: null,
    browserAutomation: false,
    browserAutomationAsked: false,
    autoRecordApps: {},
    captionStyle: { size: "medium", width: "normal", opacity: 85, compact: false, autoHideSeconds: 0, meColor: null, clientColor: null },
    inputDevice: null,
    farSideWarning: true,
    transcriptionLanguage: null,
    dictationMode: "toggle",
    dictationCleanup: true,
    dictationSounds: true,
    dictationReplacements: [],
    dictationSnippets: [],
    appLock: false,
    lockAfterMinutes: 5,
    activityNotifications: true,
    quietHours: false,
    quietFrom: "22:00",
    quietTo: "07:00",
    notificationCategories: {},
    notificationSounds: {},
    onboardingDone: true,
    screenMoments: true,
    screenTarget: "meeting_window",
    screenExcludedApps: ["1Password", "Bitwarden", "KeePass"],
    screenAutoOff: [],
    screensDuring: "calls",
    ...overrides,
  };
}

export function makeSiteRule(overrides: Partial<SiteRule> = {}): SiteRule {
  return {
    id: "user-1",
    app: "google_meet",
    host: "meet.example.test",
    titlePrefix: null,
    titleContains: null,
    titleEquals: null,
    priority: 100,
    enabled: true,
    ...overrides,
  };
}

/** A browser identified as Google Meet that auto-records (the explainer's happy path). */
export function makeMicUser(overrides: Partial<MicUser> = {}): MicUser {
  return {
    name: "chrome.exe",
    app: "google_meet",
    holdsMic: true,
    playsAudio: true,
    site: "meet.google.com",
    decision: "auto_record",
    reason: null,
    ...overrides,
  };
}

export function makeRecordingState(overrides: Partial<RecordingState> = {}): RecordingState {
  return {
    active: true,
    paused: false,
    elapsedMs: 65_000,
    sourceApp: "zoom",
    mode: "call",
    captions: false,
    levels: [0.4, 0.2],
    auto: true,
    hidden: false,
    bluetoothMic: false,
    screens: null,
    ...overrides,
  };
}

/** A finished automatic Zoom call waiting for Keep or Discard in the Library (no chip counts down for it). */
export function makePendingItem(id = "pend-1", overrides: Partial<PendingItem> = {}): PendingItem {
  return {
    id,
    sourceApp: "zoom",
    auto: true,
    mode: "call",
    title: null,
    clientId: null,
    clientName: null,
    startedAt: "2026-10-24T09:00:00Z",
    endedAt: "2026-10-24T09:12:30Z",
    durationMs: 750_000,
    firstLine: "Thanks for joining, shall we start with the invoice?",
    deadlineAt: null,
    callerName: null,
    ...overrides,
  };
}

/** "Saved · Call with Omar · 4:12 · Undo", on screen for another 6 s from `now`. */
/** A confirmation after a choice ("Transcribing…", "Saved as audio", "Deleted"), shown until 5 s from `now`. */
export function makeCallDone(overrides: Partial<CallDone> = {}, now = Date.now()): CallDone {
  return {
    kind: "transcribe",
    id: "rec-1",
    title: null,
    callerName: "Omar",
    sourceApp: "whatsapp",
    mode: "call",
    durationMs: 252_000,
    until: new Date(now + 5_000).toISOString(),
    offerAlways: null,
    ...overrides,
  };
}

/** The grouped card for back-to-back calls: each call with what happens to it (the newest last), for 8 s from `now`. */
export function makeCallGroup(calls: CallDone[], now = Date.now()): CallGroup {
  const until = new Date(now + 8_000).toISOString();
  return { count: calls.length, until, calls: calls.map((c) => ({ ...c, until })) };
}

/** The card of a WhatsApp call, whose audio is saved by itself (not transcribed) 8 s from `now`. */
export function makeChipItem(id = "pend-1", overrides: Partial<PendingItem> = {}, now = Date.now()): PendingItem {
  return makePendingItem(id, { sourceApp: "whatsapp", durationMs: 252_000, deadlineAt: new Date(now + 8_000).toISOString(), ...overrides });
}

/** A 6-second WhatsApp call skipped as too short, restorable until a day after 09:12 on 24 Oct 2026. */
export function makeSkippedItem(id = "skip-1", overrides: Partial<SkippedItem> = {}): SkippedItem {
  return {
    id,
    sourceApp: "whatsapp",
    title: null,
    callerName: null,
    startedAt: "2026-10-24T09:12:00Z",
    durationMs: 6_000,
    reason: "too_short",
    expiresAt: "2026-10-25T09:12:06Z",
    ...overrides,
  };
}

export function makeAfterCallState(overrides: Partial<AfterCallState> = {}): AfterCallState {
  return { ask: null, hint: false, held: [], done: null, group: null, ...overrides };
}

export function makeAskPayload(overrides: Partial<AskPayload> = {}): AskPayload {
  return {
    id: "ask-1", name: "chrome.exe", app: "Google Chrome", browser: true, site: "call.example.test", product: null, mark: null, canRule: true, ai: false, assessment: false,
    v2: false, assist: false, prep: null, seconds: 8, ...overrides,
  };
}

export function makeUploadItem(id = "up-1", overrides: Partial<UploadItem> = {}): UploadItem {
  return {
    id,
    sourceApp: "zoom",
    title: null,
    startedAt: "2026-10-24T09:00:00Z",
    durationMs: 750_000,
    state: "queued",
    lastError: null,
    attempts: 0,
    imported: false,
    progress: null,
    heldFor: null,
    ...overrides,
  };
}

export function makeNavigate(overrides: Partial<NavigatePayload> = {}): NavigatePayload {
  return { view: "library", pendingId: null, rename: false, ...overrides };
}

export function makeItem(id: string, overrides: Partial<LibraryItem> = {}): LibraryItem {
  return {
    id,
    deleted: false,
    updated_at: "2026-10-24T08:00:00Z",
    source_device: "desktop",
    source_device_label: "Desktop",
    source_app: "zoom",
    source_app_label: "Zoom",
    title: `Recording ${id}`,
    started_at: "2026-10-24T08:00:00Z",
    duration_ms: 125_000,
    status: "completed",
    transcript: { final_status: "completed", final_transcript_id: `tr-${id}`, live_available: false, preview: null },
    ...overrides,
  };
}

export const CALL_SEGMENTS: Segment[] = [
  { channel: 1, speaker: "Me", start_ms: 0, end_ms: 4_000, text: "Hello, this is Sam." },
  { channel: 2, speaker: "Client", start_ms: 12_400, end_ms: 15_000, text: "Hi Sam, thanks for calling back." },
  { channel: 1, speaker: "Me", start_ms: 65_000, end_ms: 70_000, text: "Let us go over the invoice." },
  { channel: 2, speaker: "Client", start_ms: 3_725_000, end_ms: 3_730_000, text: "That works for us." },
];

export function makeTranscript(overrides: Partial<TranscriptDetail> = {}): TranscriptDetail {
  return {
    id: "tr-1",
    kind: "final",
    provider: "assemblyai",
    status: "completed",
    language: "en",
    text: null,
    segments: CALL_SEGMENTS,
    ...overrides,
  };
}

/** A screen moment of a recording (docs/API.md "Screen moments"): Screen `index` at `at_ms`. */
export function makeScreen(index: number, at_ms: number, overrides: Partial<ScreenMoment> = {}): ScreenMoment {
  return {
    id: `sc${index}`, index, at_ms, width: 1920, height: 1080, trigger: "change", ocr_text: null, description: null,
    image_url: `https://ledger.example.test/screens/${index}.webp?sig=1`, thumb_url: `https://ledger.example.test/screens/${index}-thumb.webp?sig=1`,
    ...overrides,
  };
}

/** `GET /api/me/entitlements` (v1.6) for a Free account: views, screens, Live Translate and the rest locked. */
export function makeEntitlements(overrides: Partial<Entitlements> = {}): Entitlements {
  const paid = (enabled: boolean, lowest: string, name: string | null = null) => ({ enabled, name, description: null, cost: "paid", lowest_plan: lowest });
  return {
    plan: { key: "free", name: "Free", badge: "FREE", color: "#64748b", expires_at: null, trial_minutes_left: 0 },
    features: {
      record: { enabled: true, name: null, description: null, cost: "free", lowest_plan: null },
      platform_transcription: paid(false, "pro", "Transcription on EchoLedger"),
      views: { enabled: false, name: "Transcript views", description: "Read any transcript in Roman Urdu, English or Urdu script.", cost: "paid", lowest_plan: "pro" },
      double_check: paid(false, "pro"),
      screen_moments: paid(false, "pro"),
      connector: paid(false, "pro"),
      live_translate: paid(false, "business"),
      ai_notes: paid(false, "business"),
      team: paid(false, "business"),
      premium_engines: paid(false, "business"),
    },
    limits: {
      monthly_minutes: { limit: 0, used: 0 },
      devices: { limit: 2, used: 1 },
      storage_bytes: { limit: 1073741824, used: 52428800 },
      retention_days: { limit: 30, used: null },
    },
    engines: ["own_groq"],
    transcription_key: { provider: "groq", set: false, last4: null },
    upgrade_request: null,
    plans: [
      { key: "pro", name: "Pro", badge: "PRO", color: "#7c3aed", price: "Rs 2,000 a month", description: "For one person who records a lot.",
        features: ["platform_transcription", "views", "double_check", "screen_moments", "connector"], limits: { monthly_minutes: 600, devices: 5, storage_bytes: 21474836480 } },
      { key: "business", name: "Business", badge: "BUSINESS", color: "#0f766e", price: "Rs 6,000 a month", description: "For a team.",
        features: ["platform_transcription", "views", "double_check", "screen_moments", "connector", "team", "premium_engines", "live_translate", "ai_notes"],
        limits: { monthly_minutes: null, devices: 20, storage_bytes: 107374182400 } },
    ],
    ...overrides,
  };
}

/** The same answer with `feature` in the plan. */
export function withFeature(e: Entitlements, feature: string): Entitlements {
  return { ...e, features: { ...e.features, [feature]: { ...e.features[feature], enabled: true } } };
}

/** Any notice target, none included (v1.6.1: every notify call says where it goes; a test that is not about that). */
export const anyTarget = { asymmetricMatch: () => true, toString: () => "anyTarget", toAsymmetricMatcher: () => "anyTarget" };

/**
 * The feature registry as docs/api-samples/entitlements.json sends it (v1.6.2, All features): key, name, what it
 * does, and the lowest plan that has it. `registry.test.ts` keeps this list equal to the real sample.
 */
export const FEATURE_REGISTRY: readonly (readonly [string, string, string, string | null])[] = [
  ["record", "Record and upload", "Record calls, meetings and voice notes on your phone and computer, and upload files.", null],
  ["organise", "Organise", "Projects, labels, pins and filing rules for your recordings.", null],
  ["search", "Search", "Find any word in your recordings and transcripts.", null],
  ["share_links", "Share links", "Links to a recording or a project that you can take back at any time.", null],
  ["export", "Export", "Transcripts as text and subtitles.", null],
  ["ready_check", "Ready check", "Checks that your phone or computer will record your calls.", null],
  ["platform_transcription", "Transcription on EchoLedger", "Your recordings are transcribed for you, with no key of your own.", "pro"],
  ["views", "Roman Urdu, English and Urdu", "Read any call in Roman Urdu, English or Urdu, side by side with what was said.", "pro"],
  ["double_check", "Double-check", "A second engine listens again to the words the first one was unsure of, and to every short note.", "pro"],
  ["screen_moments", "Screen moments", "What was on the screen during a meeting, next to the words that were said.", "pro"],
  ["connector", "Ask an AI assistant", "Ask your AI assistant about your recordings.", "pro"],
  ["team", "Team workspace", "Invite people to a shared workspace, with roles and seats.", "business"],
  ["live_translate", "Live Translate", "Live subtitles in your language for games and videos.", "business"],
  ["ai_notes", "AI notes", "Project notes, memory and Ask about a project.", "business"],
];

const PRO_FEATURES = FEATURE_REGISTRY.filter(([, , , lowest]) => lowest === "pro").map(([key]) => key);
const PAID_KEYS = FEATURE_REGISTRY.filter(([, , , lowest]) => lowest).map(([key]) => key);

/**
 * The real sample's answer for a plan: `free` has the six free features, `pro` adds its five, and `business` (the top
 * plan, by the key and name the server sends for it) has all fourteen. A fifteenth, premium engines, is sent only while the
 * server may use one (docs/API.md); an app reads both answers.
 */
export function sampleEntitlements(planKey: "free" | "pro" | "business"): Entitlements {
  const top = { key: "business", name: "Business", badge: "BUSINESS", color: "#0369a1" };
  // Since v1.7 the plans carry their price in rupees and as written, and the server's highlights (docs/API.md).
  const plans: OfferedPlan[] = [
    { key: "free", name: "Free", badge: "FREE", color: "#64748b", price: null, price_pkr: null, price_text: null, highlights: [], description: "Record, organise, search, share links and export.",
      features: FEATURE_REGISTRY.filter(([, , , lowest]) => !lowest).map(([key]) => key), limits: { monthly_minutes: 0, devices: 2, storage_bytes: 1073741824, retention_days: 30, seats: 1, max_file_minutes: 180, uploads_per_day: 50 } },
    { key: "pro", name: "Pro", badge: "PRO", color: "#7c3aed", price: "Rs 2,999 a month", price_pkr: 2999, price_text: "Rs 2,999 a month",
      highlights: ["600 transcription minutes a month, no key needed", "Roman Urdu, English and Urdu side by side", "A second check on words that were unclear", "Screenshots of shared screens, placed in the transcript", "Ask your AI assistant about your recordings"],
      description: "Transcripts made for you, Roman Urdu and English views, double-check, screen moments and asking an AI assistant.",
      features: PRO_FEATURES, limits: { monthly_minutes: 600, devices: 5, storage_bytes: 21474836480, retention_days: 365, seats: 1, max_file_minutes: 240, uploads_per_day: 200 } },
    { ...top, price: "Rs 12,499 a month", price_pkr: 12499, price_text: "Rs 12,499 a month",
      highlights: ["3,000 transcription minutes a month", "A team of up to 10 people", "More accurate transcription for difficult audio", "Live Translate for games and videos", "AI notes for projects"],
      description: "Everything in Pro, and a team with roles, premium engines, Live Translate and AI notes.",
      features: PAID_KEYS, limits: { monthly_minutes: 3000, devices: 5, storage_bytes: 107374182400, retention_days: 365, seats: 10, max_file_minutes: 480, uploads_per_day: 500 } },
  ];
  const has = (lowest: string | null) => !lowest || planKey === "business" || (planKey === "pro" && lowest === "pro");
  const plan = planKey === "free" ? { key: "free", name: "Free", badge: "FREE", color: "#64748b" } : planKey === "pro" ? { key: "pro", name: "Pro", badge: "PRO", color: "#7c3aed" } : top;
  return {
    plan: { ...plan, expires_at: planKey === "free" ? null : "2026-12-09T10:00:00Z", trial_minutes_left: planKey === "free" ? 0 : null },
    features: Object.fromEntries(FEATURE_REGISTRY.map(([key, name, description, lowest]) => [key, {
      enabled: has(lowest), name, description, cost: lowest ? "paid" : "free", lowest_plan: lowest,
    }])),
    // All eight limits, as the server sends them (DK9); the minutes say when they reset.
    limits: planKey === "free"
      ? { monthly_minutes: { limit: 0, used: 0, resets_at: "2026-12-01" }, devices: { limit: 2, used: 1 }, storage_bytes: { limit: 1073741824, used: 125829120 }, retention_days: { limit: 30, used: null },
          seats: { limit: 1, used: 1 }, max_file_minutes: { limit: 180, used: null }, uploads_per_day: { limit: 50, used: 3 }, ai_usd_month: { limit: 0, used: 0 } }
      : { monthly_minutes: { limit: planKey === "pro" ? 600 : 3000, used: 230, resets_at: "2026-12-01" }, devices: { limit: 5, used: 3 },
          storage_bytes: { limit: planKey === "pro" ? 21474836480 : 107374182400, used: 1503238554 }, retention_days: { limit: 365, used: null },
          seats: { limit: planKey === "pro" ? 1 : 10, used: planKey === "pro" ? 1 : 2 }, max_file_minutes: { limit: planKey === "pro" ? 240 : 480, used: null },
          uploads_per_day: { limit: planKey === "pro" ? 200 : 500, used: 4 }, ai_usd_month: { limit: 5, used: 1.2 } },
    engines: planKey === "free" ? ["own_groq", "on_device"] : ["own_groq", "on_device", "assemblyai", "groq", "soniox", "azure_mai", ...(planKey === "business" ? ["elevenlabs", "gemini"] : [])],
    transcription_key: { provider: "groq", set: false, last4: null },
    upgrade_request: null,
    plans,
  };
}

/** The free Pro trial as the server sends it: Pro without an end date, `trial` with the days left and the plan after it,
 * and each plan's place counted from Pro. */
export function trialEntitlements(daysLeft = 5): Entitlements {
  const e = sampleEntitlements("pro");
  const place: Record<string, "lower" | "current" | "higher"> = { free: "lower", pro: "current", business: "higher" };
  return { ...e, plan: { ...e.plan!, expires_at: null, trial: { days_left: daysLeft, after: "free" } }, plans: e.plans.map((p) => ({ ...p, change: place[p.key] })) };
}

/** An upgrade request at a stage, as the v1.7 server sends it (`upgradeStages.json`: real answers of the server for each
 * stage). The proofs' URLs need the device token; the core reads them, the page never does. */
export function makeUpgradeRequest(stage: "awaiting_payment" | "in_review" | "needs_receipt" | "approved" | "declined" | "cancelled", overrides: Partial<UpgradeRequest> = {}): UpgradeRequest {
  const real = structuredClone((UPGRADE_STAGES as unknown as Record<string, UpgradeRequest>)[stage]);
  return { ...real, ...overrides };
}

/** Screen-share privacy (since v1.8.1): a Windows 11 computer whose flags read back as set, checked today. */
export function makePrivacyStatus(overrides: Partial<PrivacyStatus> = {}): PrivacyStatus {
  return {
    platform: "windows",
    badge: "private",
    badgeLabel: "Private",
    system: "Windows 11 24H2",
    hiding: "all",
    oldWindows: false,
    lines: [],
    demoSecondsLeft: null,
    mainHide: null,
    mainHiddenUntil: null,
    callDetected: false,
    showCard: false,
    showCaptions: false,
    hiddenByShortcut: false,
    hiddenForShare: false,
    mainInShare: false,
    shareNumber: 0,
    barOnScreen: false,
    share: null,
    lastCheck: { at: new Date().toISOString(), result: "pass", reason: null, methods: [{ method: "wgc", result: "pass", reason: null }, { method: "dxgi", result: "pass", reason: null }] },
    checkRunning: false,
    checkDue: null,
    apps: [],
    zoomInstalled: false,
    permission: true,
    floatingOpen: false,
    displays: 1,
    ...overrides,
  };
}
