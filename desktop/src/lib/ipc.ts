// Typed wrappers around the Rust commands (src-tauri/src/commands.rs). Tokens never reach the webview.
import { Channel, invoke } from "@tauri-apps/api/core";
import type { ReadOnlySays } from "../madad/readonly/said";
import { listen, type UnlistenFn } from "@tauri-apps/api/event";

/** `translate_lock` and `translate_hide` (v1.3, Live Translate) are bound only while their feature runs and never shown in Settings; `help_now` and `look_at_screen` are chosen in Settings and held only during a call with screen help on; `small_window`, `medium_window` and `large_window` (RD-1) are held only while the captions or the card small by default are on the screen. */
export type ShortcutAction = "record_now" | "toggle_captions" | "toggle_saving" | "copy_last2_min" | "dictation" | "voice_note" | "mark" | "hide_all" | "capture_screen" | "translate_lock" | "translate_hide" | "look_at_screen" | "help_now" | "small_window" | "medium_window" | "large_window";
/** "Hide EchoLedger from screen sharing" (since v1.8.1). */
export type ShareHiding = "all" | "floating" | "off";
/** Windows before 10 version 2004: a black box where EchoLedger is, or the window as it is. */
export type OldWindowsSharing = "black_box" | "show";
export type Corner = "top_left" | "top_right" | "bottom_left" | "bottom_right";
/** After a call (contract 1.8.0-e): `ask` (default), a small chip that saves the audio by itself after 12 s, not
 * transcribed; `always_transcribe` or `always_audio`, kept at once with "Saved · Undo". v1.5's `keep` reads as `ask`. */
/** A Show as view an export can be in. */
export type ExportView = "roman" | "english" | "urdu" | "arabic";
/** `sessions_transcribe` (docs/API.md "Audio only"). */
export interface TranscribeStarted {
  started: string[];
  skipped: { id: string; code: string }[];
  minutes: number;
}
/** `sessions_transcribe_estimate`. */
export interface TranscribeEstimate {
  minutes: number;
  minutes_left: number | null;
  items: { id: string; minutes: number }[];
}
export type AfterCall = "ask" | "always_transcribe" | "always_audio";
/** "When to ask" under Ask me (the call choice): after the call (the card) or at the start (the banner by the pill). */
export type AskWhen = "after" | "start";
/** "Open the call window" (md_window): for which calls it stays once the recording has begun. */
export type CallWindowOpens = "always" | "with_file" | "never";
/** "After each call" as Settings shows it: `off` is Don't record calls (autoMode off; afterCall is kept under it). */
export type AfterEachCall = "ask" | "always_transcribe" | "always_audio" | "off";
/** The three choices of the card and the pill's menu (`delete` is "Stop and delete" on the pill). */
export type CallChoice = "transcribe" | "audio" | "delete";
/** The same choice made on the card this many times in a row ("Always do this?" after 3). */
export interface CardStreak {
  choice: CallChoice;
  count: number;
}
/** Why an automatic call was skipped quietly (v1.5): shorter than the setting, or nobody spoke on either side. */
export type SkipReason = "too_short" | "no_speech";
export type TrayState = "idle" | "recording" | "paused" | "uploading" | "attention";
export type BudgetState = "ok" | "warn" | "reached";
/** The "Record?" prompt's answers (detect::ANSWERS): Record, Record + Assistant, Start with Assistant (the prep due), Not
 *  now (`ignore`), Never for … (`never`; the first look's `always_ignore`), Always record …, and Settings (Not now, Settings
 *  opened). */
export type AskAnswer = "record" | "record_assist" | "assist" | "ignore" | "always_ignore" | "never" | "always_record" | "settings";
export type MicDecision = "auto_record" | "recording" | "ignored" | "ask" | "off";
export type IgnoreReason = "dictation" | "unknown_site" | "unknown_app" | "never_record" | "auto_off" | "app_off" | "call_rule";
export type CaptionSize = "small" | "medium" | "large";
export type CaptionWidth = "narrow" | "normal" | "wide";
/** `reopen`: Screen Recording allowed in System Settings while EchoLedger ran, used once it is quit and reopened. */
export type PermissionState = "allowed" | "denied" | "unknown" | "reopen";
/** `storage_full` (STO-C): the account's storage was full, so the recording waits on this computer and goes once there is room. */
export type UploadState = "queued" | "uploading" | "verifying" | "failed" | "storage_full";

export interface RecordingInfo {
  clientRef: string;
  mode: "call" | "voice_note" | "mic_note";
  sourceApp: string;
  clientId: string | null;
  /** The project a person picked for this recording; the one under Custom words is nobody's pick. */
  pickedClient?: string | null;
  startedAt: string;
  backend: "process_loopback" | "endpoint_loopback" | "core_audio_tap" | "mock";
}

export interface AppStatus {
  paired: boolean;
  serverUrl: string | null;
  deviceName: string | null;
  pinned: boolean;
  recording: RecordingInfo | null;
  captionsLive: boolean;
  /** The running recording captures screens (a call with screen moments on): Capture screen now is offered. */
  screensOn: boolean;
  dictationActive: boolean;
  autoMode: boolean;
  pendingUploads: number;
  uploadErrors: string[];
  shortcutErrors: [ShortcutAction, string][];
  levels: [number, number];
  platform: "windows" | "macos" | "other";
  paused: boolean;
  elapsedMs: number;
  pillHidden: boolean;
  pendingDecisions: number;
  /** Those the server doesn't know (no session was opened for them): the rail and the Dock add only these to the server's
   * badge (UX-08). */
  pendingDecisionsHere?: number;
  failedUploads: number;
  /** The core's id for this sign-in, made at each sign-in (none while signed out; from a core before 2.0.0-p, none). */
  signIn?: string | null;
  trayState: TrayState;
  budget: BudgetState;
  /** What the workspace's plan and the person's role allow (since v1.5). */
  plan: PlanInfo;
  /** This Windows version has no per-app capture: the sentence to show (since v1.5). */
  systemAudioNote?: string | null;
  /** The running recording's devices (since v1.5). */
  deviceNote?: DeviceNote | null;
  /** The last Ready check (Phase 1C): null before the first one. */
  callsReady?: boolean | null;
  readyProblems?: number;
  /** A call goes on with nothing recording it, after its "Record?" question: the status line offers to (recordOffered). */
  callOffered?: boolean;
  /** What the server says to every app (v1.6, P2.7); missing from an older core. */
  server?: ServerNotices;
  /** Said once after "Keep automatically" became Ask me; null otherwise (missing from an older core). */
  afterCallNotice?: string | null;
  /** Said once after the v2.0 update: the main window now shows in screen shares unless the person hides it. */
  shareNotice?: string | null;
  /** Said once after "Private during calls" was turned on for someone who had the live words shown (V23-11). */
  privateCallsNotice?: string | null;
  /** The account's storage (STO-C, `GET /api/v1/storage`): null while signed out, before it is read, or from an older server. */
  storage?: StorageSpace | null;
  /** Recordings kept on this computer because the storage was full, and their size. */
  storageHeld?: StorageHeld;
  /** The four windows in screen shares now, with ca_privacy_v2 (V23-11): Show in screen shares › follows it. */
  shareWindows?: ShareWindows | null;
  /** What the assistant is doing, as the menus say it (assist/stop.rs): the Call menu follows it (menuState.ts). */
  assistant?: "off" | "call" | "armed" | "listening" | "card_hidden" | "practice" | "reconnecting" | "reconnecting_card_hidden" | "no_minutes";
}

/** `config.app_update`: this version is below the server's minimum; `refused`: its other requests are refused. */
export interface AppUpdateNotice {
  minimum: string;
  required: boolean;
  refused: boolean;
  message: string;
  url: string | null;
}
/** `config.announcement`: a banner until `until` (none: until it is taken down). */
export interface AnnouncementNotice {
  text: string;
  level: "info" | "warning" | string;
  until: string | null;
}
export interface MaintenanceNotice {
  message: string;
  until: string | null;
}
/** The update, the announcement, maintenance, and why uploads wait (none: they go as usual). */
export interface ServerNotices {
  appUpdate: AppUpdateNotice | null;
  announcement: AnnouncementNotice | null;
  maintenance: MaintenanceNotice | null;
  waiting: "maintenance" | "update_required" | null;
}

/** What feedback is about (Settings › Help › Send feedback). */
export type FeedbackKind = "idea" | "problem" | "other";
/** `config.support`, as the core keeps it: the WhatsApp number to show and its link (only WhatsApp's, on https). */
export interface SupportContact {
  whatsapp: string | null;
  whatsappUrl: string | null;
}

/** `GET /api/auth/options` (Phase 1C): what this server's sign-in offers; links only on the server's own address. */
export interface AuthOptions {
  password: boolean;
  google: boolean;
  signUp: boolean;
  signUpUrl: string | null;
  resetUrl: string | null;
  browserSignIn: boolean;
  /** Email codes are offered (since v1.6). */
  code: boolean;
  /** What a new password needs (since 2.0.0-l); null from an older server. */
  passwordRules?: { min: number; letters: boolean; numbers: boolean } | null;
}

/** "Email → Continue" (since v1.6): `older` is a server without the route (the v1.5 sign-in then). */
export interface AuthStart {
  account: "existing" | "new" | "older";
  methods: string[];
  signUp: boolean;
}
/** A code on its way, or (`sent: false`) one went out a moment ago and another may be asked for in `resendAfter` s. */
export interface CodeSent {
  resendAfter: number;
  expiresIn: number | null;
  sent: boolean;
}
export type CodeResult = "signed_in" | "otp_required" | "profile";
export interface CodeOutcome {
  result: CodeResult;
  status: AppStatus | null;
}

/** `GET /api/me/entitlements` (since v1.6), as the server writes it; the core drops malformed parts and odd colours. */
export interface Entitlements {
  plan: EntitlementPlan | null;
  features: Record<string, FeatureEntitlement>;
  limits: Record<string, LimitEntitlement>;
  engines: string[];
  transcription_key: TranscriptionKeyState | null;
  upgrade_request: UpgradeRequest | null;
  plans: OfferedPlan[];
  /** Since 1.9.0-v (V23-15): Call Assistant's tiers and features on this plan; none from an older server. */
  call_assistant?: { tiers: string[]; features: string[]; trial: boolean | null } | null;
  /** Since 1.9.0-t (V23-14): Get ready's limits (`limits.prep`), never a meter. */
  prep_limits?: PrepLimits | null;
}
export interface EntitlementPlan {
  key: string;
  name: string;
  badge: string | null;
  color: string | null;
  expires_at: string | null;
  trial_minutes_left: number | null;
  /** Since 2.0.0-cw: on this plan (the free one, with minutes) the person's own key is used once the month's minutes are
   *  used up; absent from an older server. */
  own_key_after_minutes?: boolean;
  /** Since 2.2: the free Pro trial while it runs (`days_left`, and the plan it goes back to), else null or absent. */
  trial?: { days_left: number; after?: string | null } | null;
  /** Since 2.0.0-ap: the plan approved to start when this one ends (a lower plan waiting), else none. */
  next?: NextPlan | null;
  /** Since 2.0.0-bt: the free trial an app sign-up may still start on the console's trial page (`/app/trial`, which runs
   *  the anti-bot check the apps can't), else null or absent. */
  trial_offer?: TrialOffer | null;
}
/** `plan.trial_offer` (2.0.0-bt): where to start the free trial, its length and the plan it gives. */
export interface TrialOffer {
  url: string;
  days: number;
  plan: string;
}
/** A plan change waiting to start (`plan.next`, the preview's `waiting`; since 2.0.0-ap). */
export interface NextPlan {
  key: string;
  name: string;
  starts_at: string | null;
  until: string | null;
}
export interface FeatureEntitlement {
  enabled: boolean;
  name: string | null;
  description: string | null;
  cost: string | null;
  lowest_plan: string | null;
}
export interface LimitEntitlement {
  limit: number | null;
  used: number | null;
  /** Since v1.7, `monthly_minutes` only: when the minutes start again (the 1st of next month). */
  resets_at?: string | null;
}
export interface TranscriptionKeyState {
  provider: string | null;
  set: boolean;
  last4: string | null;
}
export interface UpgradeRequest {
  id: string;
  plan: string;
  status: "pending" | "approved" | "declined" | string;
  message: string | null;
  payment_instructions: string | null;
  created_at: string | null;
  decided_at: string | null;
  reply: string | null;
  /** Since v1.6.2: the promo code on the request, its discount and the price after it. */
  promo_code?: string | null;
  percent?: number | null;
  amount_due?: string | null;
  /** Since v1.6.2: a 100 % code approves at once; the plan switched on and until when. */
  approved_plan?: string | null;
  approved_until?: string | null;
  /** Since v1.7 (payment receipts): the reference for the transfer, the amount in rupees, how to pay, the steps. */
  reference_code?: string | null;
  amount_due_pkr?: number | null;
  currency?: string | null;
  payment?: PaymentState | null;
  timeline?: TimelineStep[];
  /** Since 2.0.0-ap: `higher` or `lower` as it was when asked, and when the approved plan starts (none until approved). */
  change?: "higher" | "lower" | string | null;
  starts_at?: string | null;
}
/** Where a request stands (since v1.7), computed by the server. */
export type PaymentStage = "awaiting_payment" | "in_review" | "needs_receipt" | "approved" | "declined" | "cancelled";
export interface PaymentState {
  stage: PaymentStage | string;
  accounts: PaymentAccount[];
  note: string | null;
  review_hours: string | null;
  paid_at: string | null;
  reference: string | null;
  payer_name: string | null;
  proof_request: { note: string | null; at: string | null } | null;
  proofs: Proof[];
  max_proofs: number | null;
  max_bytes: number | null;
  accepts: string[];
}
/**
 * One account to pay into. Since 2.0.0-bw `method` is "bank" (as before) or "jazzcash" (a JazzCash mobile account:
 * `title` its name, `account_number` 03 and 9 digits, no branch or IBAN); an older server sends none: a bank.
 */
export interface PaymentAccount {
  bank: string | null;
  branch: string | null;
  title: string | null;
  account_number: string | null;
  iban: string | null;
  method?: "bank" | "jazzcash" | string | null;
}
/** One receipt on a request; its picture is read through the core (`receiptFile`). */
export interface Proof {
  id: string;
  kind: "image" | "pdf" | string;
  mime: string | null;
  name: string | null;
  bytes: number | null;
  width: number | null;
  height: number | null;
  created_at: string | null;
  locked: boolean;
}
export interface TimelineStep {
  step: "requested" | "receipt_sent" | "receipt_requested" | "decided" | "cancelled" | string;
  at: string | null;
}
/** A receipt's picture from the core: its type and base64 bytes, for a `blob:` URL that is let go on close. */
export interface ProofFile {
  mime: string;
  data: string;
}
/** `POST /api/promo-codes/check` (since v1.6.2): a code that applies to the plan asked. */
export interface PromoCheck {
  code: string;
  plan: string;
  plan_name: string | null;
  percent: number | null;
  price: string | null;
  final_price: string | null;
  /** A 100 % code: nothing to pay, the plan switches on at once. */
  free: boolean;
  months: number | null;
}
/** What the sheet hears about a promo code; `unsupported` is an older server without them. */
export type PromoAnswer =
  | { result: "valid"; check: PromoCheck }
  | { result: "invalid"; message: string }
  | { result: "other_plan"; plan: string; message: string }
  | { result: "unsupported" };
export interface OfferedPlan {
  key: string;
  name: string;
  badge: string | null;
  color: string | null;
  price: string | null;
  /** Since v1.7: the price in whole rupees and as written ("Rs 2,999 a month"); highlights when the server sends them. */
  price_pkr?: number | null;
  price_text?: string | null;
  highlights?: string[];
  description: string | null;
  features: string[];
  limits: Record<string, number | null>;
  /** Since 2.0.0-ap: against the plan in use; none from an older server, where the window ranks the plans itself. */
  change?: "current" | "higher" | "lower" | null;
  /** Call Assistant's tiers and features on this plan, when the card carries them (the Change plan sheet's rows). */
  call_assistant?: { tiers: string[]; features: string[] } | null;
}

/** `GET /api/v1/plan-change?plan=` (since 2.0.0-ap): what moving to a plan would do; a part the core could not read is none. */
export interface PlanChangePreview {
  plan: OfferedPlan | null;
  change: "current" | "higher" | "lower" | null;
  current: { key: string; name: string; expires_at: string | null } | null;
  /** false: this person may not ask for any change (`403 not_allowed`). */
  allowed: boolean | null;
  /** false: nothing to pay, approved at once. */
  payment: boolean | null;
  /** true: asking needs the box ticked (`confirm_retention`). */
  needs_confirm: boolean | null;
  starts_at: string | null;
  waiting: NextPlan | null;
  /** `addons_lost`: the plan takes no storage add-ons (those running keep running until they end). */
  storage: { used_bytes: number; total_bytes: number | null; over: boolean; over_bytes: number; addons_lost?: boolean } | null;
  monthly_minutes: PlanChangeCount | null;
  devices: PlanChangeCount | null;
  seats: PlanChangeCount | null;
  retention_days: PlanChangeKeeping | null;
  features_lost: string[];
}
export interface PlanChangeCount {
  used: number;
  limit: number | null;
  over: boolean;
}
export interface PlanChangeKeeping {
  now: number | null;
  new: number | null;
  shorter: boolean;
  scope?: string | null;
  recordings?: number;
  bytes?: number;
  warn_days?: number | null;
  trash_days?: number | null;
  /** A sentence in the person's app language, shown as it is. */
  message: string | null;
}
/** What asking for a plan says (since 2.0.0-ap). */
export type PlanChangeAnswer =
  | { result: "made"; request: UpgradeRequest }
  | { result: "not_allowed"; message: string }
  | { result: "needs_confirm"; message: string; retention_days: PlanChangeKeeping | null }
  | { result: "waiting"; plan: string | null; starts_at: string | null; message: string };
/** What cancelling the change waiting to start says (since 2.0.0-ap). */
export type PlanCancelAnswer =
  | { result: "cancelled"; request: UpgradeRequest }
  | { result: "not_allowed"; message: string }
  | { result: "none_waiting" }
  | { result: "started" };

/** The Ready check (Phase 1C): one check per thing that can stop the next call from being recorded. */
export type ReadyFixAction = "sign_in" | "allow_microphone" | "allow_system_audio" | "open_sound_settings" | "software_update"
  | "turn_on_auto_mode" | "turn_on_apps" | "restart_detection" | "open_shortcuts" | "open_share_privacy";
/**
 * A core line with values (a version, a level, an error, a list), said in the window's language (D-295): the English
 * line with `:name` where each value goes; a list's items are said one by one. The line filled in, in English, is the
 * check's `detail` (what Copy report copies).
 */
export interface CoreSentence {
  line: string;
  values: Record<string, string | string[]>;
}
export interface ReadyCheck {
  id: "account" | "microphone" | "headset" | "microphone_permission" | "other_side" | "detection" | "shortcuts" | "overlay_protection";
  label: string;
  ok: boolean;
  detail: string | null;
  /** The detail as a line with values; none for a fixed one. */
  sentence?: CoreSentence;
  fix: { label: string; action: ReadyFixAction } | null;
  /** Shown with its state and fix, but never makes the computer "Not ready" (shortcuts, screen sharing; since v2.0). */
  advisory: boolean;
}
export interface ReadyReport {
  ready: boolean;
  checks: ReadyCheck[];
  checkedAt: string;
}
/** After a call where one side was never heard (`capture:one_sided`, Phase 1C). */
export interface OneSided {
  title: string;
  reason: string;
  fix: string;
  /** The recording it is about (absent from an older core): dismissed, it never shows again for it. */
  clientRef?: string | null;
}

/** Notification categories (Phase 1C), the phone's channels; `call_capture` is Critical (never held by quiet hours). */
export type NotificationCategory = "recording" | "transcription" | "enhancement" | "uploads" | "call_capture" | "sharing"
  | "account" | "usage" | "plan_payments" | "live_translate" | "app_updates" | "other";

/** The plan and role (since v1.5); `known` is false on a server without plans (every feature on, no plan limits). */
export interface PlanInfo {
  known: boolean;
  name: string | null;
  liveTranslate: boolean;
  screenMoments: boolean;
  aiNotes: boolean;
  connector: boolean;
  /** Limits; null is no limit. */
  monthlyMinutes: number | null;
  storageBytes: number | null;
  retentionDays: number | null;
  seats: number | null;
  usedMinutes: number | null;
  usedStorageBytes: number | null;
  workspace: string | null;
  /** null when the server did not say (the app acts as a member). */
  role: WorkspaceRole | null;
}

export type WorkspaceRole = "owner" | "admin" | "member" | "viewer";

/** A sign-in with an account (since v1.5): signed in, the account wants its two-factor code, or the server only pairs. */
export type SignInResult = "signed_in" | "otp_required" | "pairing_only";
export interface SignInOutcome {
  result: SignInResult;
  status: AppStatus | null;
}

/** `GET /api/account` as the server writes it (since v1.5). */
export interface Account {
  name: string;
  email: string;
  email_verified: boolean;
  two_factor: boolean;
  google: boolean;
  created_at: string | null;
  workspace: { id: unknown; name: string; role: string } | null;
  /** When the account will be deleted; null when it is not. */
  deletes_at: string | null;
  /** The server's operator (v1.6 shell; false when the server does not say): the avatar menu offers the admin panel. */
  super_admin?: boolean;
  /** Every workspace of the person (v1.6 shell; empty when the server does not list them). */
  workspaces?: { id: unknown; name: string; role?: string | null; current?: boolean | null }[];
  /** The person's picture (since 2.0.0-l): a signed link and the version it is kept by; null shows the initials. */
  avatar_url?: string | null;
  avatar_version?: number | null;
  /** The colour of the initials' circle without a photo, 0–7 (since 2.0.0-r, BE-06); left out, one from the email. */
  avatar_color?: number | null;
  /** The interface language of the apps and the console, "en" or "ur" (since 2.0.0-r, BE-06): the same everywhere. */
  language?: string | null;
  /** How Arabic and Urdu speak of the person, "her" or "him"; null: not said. */
  spoken_to_as?: string | null;
  /** The account has a password (one made with Google may not); null from a server before 2.0.0-l. */
  has_password?: boolean | null;
  /** An email change waiting for its code, and until when. */
  pending_email?: string | null;
  pending_email_expires_at?: string | null;
  passkeys_available?: boolean | null;
  /** Settings › Storage › Keep recordings for and What to delete (since 2.0.0-al, STO-A); left out by an older server. */
  retention?: Retention | null;
}

/** How long the person's recordings are kept (`account.retention`, `GET /api/settings/retention`, 2.0.0-am). */
export interface Retention {
  /** The person's choice in days (1–3650), 0 for Never delete; null when they never chose, so the plan's days apply. */
  days: number | null;
  /** What goes once a recording is past its days: its audio only (transcripts, summaries and screens stay), or all of it. */
  scope: RetentionScope;
  /** What applies now; null when nothing is deleted. */
  effective_days: number | null;
  /** What applies with no choice (the plan's); null when the plan deletes nothing. */
  default_days: number | null;
  /** The longest the plan allows; null for up to 3650 days. */
  max_days: number | null;
  /** The plan allows Never delete. */
  never_allowed: boolean;
  /** 7, 14, 30, 60, 90, then 0 (Never delete): whether each can be chosen here and, when a plan would allow it, that plan's key. */
  options: { days: number; available: boolean; lowest_plan: string | null }[];
  /** What Custom… may be now. */
  custom: { min: number; max: number } | null;
  trash_days: number | null;
  trash_hours: number | null;
}
export type RetentionScope = "audio" | "all";

/** `GET /api/settings/retention/preview`: what a choice would move to Trash at the next run. */
export interface RetentionPreview {
  days: number;
  scope: RetentionScope;
  recordings: number;
  bytes: number;
  trash_days: number | null;
}

/** Signed updates from the server (since v1.5). */
export type UpdatePhase = "idle" | "checking" | "up_to_date" | "downloading" | "ready" | "failed" | "unavailable";
/** The Mac menu bar the page draws (app_menu.rs app_menu_set; built by v2/actions/menuBar.ts). */
export type NativeMenuBar = { menus: { title: string; role?: "window" | "help"; items: NativeBarEntry[] }[] };
export type NativeBarEntry =
  | {
    kind: "item"; action: string; value?: string; label: string; accelerator: string | null; enabled: boolean; checked: boolean | null;
    /** One of the core's own commands: what its look follows while there is no page (app_menu.rs CoreItem). */
    core?: { when: string[]; state: string | null; off: string | null; on: string | null; check: string | null };
  }
  /** One of macOS's own items: the system's action and key; its words in the window's language ("&" written "&&"). */
  | { kind: "native"; action: string; native: string; label: string }
  | { kind: "separator" }
  | { kind: "submenu"; action?: string; label: string; enabled: boolean; items: NativeBarEntry[] };

/** One line of a native menu (native_menu.rs): the action it sends (none: a line), its words, keys, tick. */
export interface NativeMenuItem {
  /** The action it sends; none: a hairline, or with a label a greyed title line ("3 Recordings"). */
  action: string | null;
  label?: string;
  /** Tauri's accelerator ("CmdOrCtrl+Shift+N"). */
  accelerator?: string | null;
  enabled?: boolean;
  checked?: boolean | null;
  /** What it acts on, when that isn't the selection (the project right-clicked in the panel's tree): "action:<id>@<target>". */
  target?: string | null;
  /**
   * A sub-menu's choice (UX-22): picked, it comes back as `<action>=<value>`. A target or value is an id we build (a
   * project's, a label's, a sort key), never a display name; the core percent-encodes any "%", "=", "@" or "~" in it.
   */
  value?: string | null;
  /** A sub-menu's items (one level). */
  items?: NativeMenuItem[] | null;
}

export interface UpdateStatus {
  phase: UpdatePhase;
  /** This app's version. */
  current: string;
  /** The new version, while it downloads and once it is ready. */
  version: string | null;
  notes: string | null;
  /** The last check that reached the server (RFC 3339). */
  checkedAt: string | null;
  message: string | null;
  /** 0 to 100 while downloading, when the size is known. */
  progress: number | null;
}

/** Export my data (since v1.5): the ZIP is made on the server; `url` works for 24 hours once it is ready. */
export interface AccountExport {
  id: string;
  status: "making" | "ready" | "failed";
  url: string | null;
  expires_at: string | null;
}

export interface Settings {
  serverUrl: string | null;
  pins: string[];
  deviceId: string | null;
  deviceName: string | null;
  installId: string | null; // since v1.6: sent with every sign-in, never exported
  signInId: string | null; // since 2.0.0-p: made at each sign-in, forgotten at sign-out (AppStatus.signIn)
  shortcuts: Partial<Record<ShortcutAction, string>>;
  shortcutsVersion: number; // the default keys moved so far (the core moves each once)
  captionsOnRecord: boolean;
  assistEveryCall: boolean;
  recordingReminder: boolean; // "Let them know you're recording" by the pill when a call starts recording (on by default)
  autoMode: boolean;
  hideFromSharing: ShareHiding; // since v1.8.1, replaces contentProtection; since v2.0 the other floating windows only
  mainShareHide: MainShareHide | null; // since v2.0: the main window hidden from screen shares, and until when (since 2.1 only a hide made before is honoured)
  shareNotice: boolean; // the one-time notice after the v2.0 update
  oldWindowsSharing: OldWindowsSharing; // Windows before build 19041
  shareOneWindow: boolean; // "I share one window or a tab" (macOS)
  sendDiagnostics: boolean; // Share Check results to the server, off until turned on
  overlayCorner: Corner;
  autostart: boolean;
  menuBarIcon: boolean; // FIX-11: EchoLedger's icon in the Mac menu bar
  menuBarTimer: boolean; // FIX-11: the recording's time beside it
  dockBadge: boolean; // FIX-11: the Activity number on the Dock icon
  closeQuits: boolean; // FIX-12: Windows' ✕ quits ("When I close the window")
  closeTipShown: boolean; // FIX-12: the first ✕ said EchoLedger keeps running
  trayTipShown: boolean; // FIX-12: the tray tip after install was shown
  dictationOutput: "type" | "clipboard";
  clientId: string | null;
  consentAcknowledged: boolean;
  afterCall: AfterCall;
  afterCallNotice: boolean;
  askWhen: AskWhen; // "When to ask" under Ask me
  callWindowOpens: CallWindowOpens; // "Open the call window" (md_window)
  cardHintSeen: boolean; // the card's first-time line was shown
  cardStreak: CardStreak | null; // the same card choice in a row
  alwaysOffered: boolean; // "Always do this?" was offered (once)
  skipCallsShorterThanS: number;
  askUnknownApps: boolean;
  siteRules: SiteRule[];
  captionLines: number;
  pillPosition: PillPosition | null;
  pillDisplays: { display: [number, number, number, number]; at: PillPosition }[]; // the pill's last place per display (its usable area x, y, w, h), newest first
  assistCardPosition: PillPosition | null;
  assistCardOffset: PillPosition | null; // where the person left the Live Assist card relative to the pill (logical px; PILL-06)
  assistHintLevel: AssistHintLevel | null; // the card's answer style last chosen during a call; the next call starts with it
  assistAnswerLanguages: Record<string, string>; // since V23-22: the language the card answers in for each prep, by prep id (english, roman_urdu, urdu, arabic); none: English
  assistThinking: AssistThinking | null; // the card's thinking level last chosen during a call; the next call starts with it
  assistScreenHelp: boolean; // the prep's Screen help switch: on as each call's Call Assistant starts (off by default)
  assistPhoneActions: boolean; // V23-33: Let my phone press Help me now, while Show on my phone is on (on by default)
  errorReports: boolean; // Settings › Privacy › Send error reports (error_reports.rs); on by default, this computer only
  screenHelpTarget: "auto" | "meeting" | "mine" | "ask"; // what screen help looks at first; this computer only (V23-17)
  assistStyleReset: boolean; // the card's saved choices went back to Natural once, with card v2 (CA-A2)
  assistHeadphonesTip: boolean; // the card suggested headphones once, when the microphone heard the other side (V23-27)
  captionOffset: PillPosition | null; // the same for the captions
  captionPlaceShareLine: boolean; // the saved captions place already holds their screen-share line (ca_privacy_v2), grown once
  privateCallsMigrated: boolean; // "Private during calls" was turned on once for someone who had the live words shown (V23-11)
  privateCallsNotice: boolean; // the one-time line after that, until closed
  captionPlace: WindowPlace | null; // where the person dragged or resized the captions to, and their size (overlay/place.rs)
  assistCardPlace: WindowPlace | null; // the same for the Live Assist card
  floatingPlaces: FloatingPlaces; // small by default (ui_compact_floating): their place and size on each display (overlay/floating.rs)
  dictationPlace: WindowPlace | null; // where the person dragged the dictation capsule to (moved only, never resized)
  browserAutomation: boolean;
  browserAutomationAsked: boolean; // macOS: Automation was asked once, as the "Record?" prompt first named a browser (CA-A6)
  autoRecordApps: Record<string, boolean>;
  captionStyle: CaptionStyle;
  inputDevice: string | null;
  farSideWarning: boolean;
  transcriptionLanguage: TranscriptionLanguage | null;
  dictationMode: DictationMode;
  dictationCleanup: boolean;
  dictationSounds: boolean;
  dictationReplacements: DictationReplacement[];
  dictationSnippets: DictationSnippet[];
  appLock: boolean;
  lockAfterMinutes: LockAfterMinutes;
  activityNotifications: boolean;
  quietHours: boolean;
  quietFrom: string;
  quietTo: string;
  notificationCategories: Partial<Record<NotificationCategory, boolean>>;
  notificationSounds: Partial<Record<NotificationCategory, boolean>>;
  onboardingDone: boolean;
  screenMoments: boolean;
  screenTarget: ScreenTarget;
  screenExcludedApps: string[];
  screenAutoOff: string[];
  screensDuring: ScreensDuring; // SCR-01: calls (the default), or every meeting, also one started by hand
}

/** What screen moments capture (since v1.5): the meeting app's window, or the whole screen it is on. */
export type ScreenTarget = "meeting_window" | "whole_screen";
/** Which recordings start with screens on (SCR-01): voice notes and dictation never keep any. */
export type ScreensDuring = "calls" | "all_meetings";

/** One notification of the activity centre (B18). */
export interface ActivityItem {
  id: string;
  kind: string | null;
  title: string;
  body: string;
  session_id: string | null;
  read: boolean;
  at: string | null;
  /** The problem is over (2.0.0-r; a server_problem once the server's check passes: "Fixed: uploads work again"). */
  resolved?: boolean;
  /** A page of the website that puts it right (2.4.1): "mail_settings" while the site cannot send mail, for super admins. */
  opens?: string | null;
  /** How many times it happened to this recording (2.0.0-r; 1 for most): the server keeps one item per recording and kind. */
  repeat_count?: number;
  /** `upload_failed` for an upload that didn't finish (2.0.0-r), else null. */
  group?: string | null;
  /** The person it is about (contract 2.0.0-aa): their picture or initials take the kind's icon's place. Null, or no
   * key from an older server, for every other item. */
  actor?: ActivityActor | null;
}

/** A person the API shows beside something (since 2.0.0-l): Shared with me's `from`, an Activity item's `actor`. */
export interface Person {
  name?: string | null;
  email?: string | null;
  /** Their picture: a signed link and the version it is kept by; null shows the initials. */
  avatar_url?: string | null;
  avatar_version?: number | null;
  /** The colour of the initials' circle without a photo, 0–7 (2.0.0-r); left out, one from the name. */
  avatar_color?: number | null;
}

/** The person an Activity item is about (contract 2.0.0-aa): a recording's sender, the staff member who asked for a
 * receipt, unusual use's person. */
export interface ActivityActor extends Person {
  id: number | string;
  name: string | null;
  avatar_url: string | null;
  avatar_version: number | null;
  avatar_color: number | null;
}

/** The one Activity number (2.0.0-r, `GET /api/badge`), the same on the phone and the web console. */
export interface ActivityBadge {
  count: number;
  /** null at 0, the number up to 99, then "99+". */
  label: string | null;
  /** "danger" when one of the counted items is a failure. */
  tone: "accent" | "danger";
}

/** A group of Activity items with at least one unresolved (2.0.0-r, `GET /api/activity/groups`). */
export interface ActivityGroup {
  group: string;
  /** The group's unresolved items. */
  count: number;
  unread: number;
  session_ids: string[];
  /** The newest one's time. */
  at: string | null;
}

/** Retry all's answer: when it was asked, how many the server knows of, and how many were retried on this computer.
 * When the server couldn't be asked (`retry_requested_at` null), why: offline (a network error), or another failure. */
export interface RetryAllAnswer {
  retry_requested_at: string | null;
  count: number;
  here: number;
  others?: "offline" | "failed";
}

/** App lock (B16): Windows Hello / Touch ID or the PIN; 0 minutes = only when the app starts. */
export type LockAfterMinutes = 0 | 1 | 5 | 15 | 60;
/** Main-window material (C2) and the system accent the core can read (Windows); see material.rs. */
export interface WindowAppearance {
  material: "mica" | "vibrancy" | "none";
  accent: string | null;
  platform: "windows" | "macos" | "other";
}

export interface LockStatus {
  enabled: boolean;
  locked: boolean;
  hasPin: boolean;
  osMethod: "windows_hello" | "touch_id" | null;
  retryAfterSeconds: number;
}
export interface SecurityDevice {
  id: string;
  name: string;
  platform: string;
  app_version: string | null;
  last_seen_at: string | null;
  paired_at: string | null;
  current: boolean;
}
export interface SecurityEvent {
  id: number;
  event: string;
  label: string;
  summary: string;
  actor: "web" | "device" | "system";
  device: string | null;
  at: string;
}

/** `toggle`: press to start and press again to insert; `push_to_talk`: hold the shortcut while speaking. */
export type DictationMode = "toggle" | "push_to_talk";
/** Dictionary and replacements: when I say `from`, write `to`. */
export interface DictationReplacement {
  from: string;
  to: string;
}
/** Saying `trigger` inserts `text`. */
export interface DictationSnippet {
  trigger: string;
  text: string;
}
export interface DictationHistoryEntry {
  at: string;
  text: string;
}

/** Languages offered for new recordings; null is automatic (the client's or the console default). */
export type TranscriptionLanguage = "en" | "ur" | "ar" | "fr" | "de" | "es" | "it" | "pt" | "nl" | "tr" | "ru";

/** How the caption overlay looks. utoHideSeconds is 0 (never), 5, 10 or 30; colours are #rrggbb or null (theme). */
export interface CaptionStyle {
  size: CaptionSize;
  width: CaptionWidth;
  opacity: number;
  compact: boolean;
  autoHideSeconds: number;
  meColor: string | null;
  clientColor: string | null;
}

/**
 * The settings `update_settings` accepts (Rust `SettingsPatch`); a missing key keeps the stored value.
 * `clientId: null` clears the client, `siteRules` replaces every user rule, `captionLines` is 2, 3 or 5.
 * `pillPosition` is saved only by `pillMoved`. `autoRecordApps` merges per app; `captionStyle` replaces the style;
 * `inputDevice: null` follows the system default microphone.
 */
export interface SettingsPatch {
  captionsOnRecord?: boolean;
  assistEveryCall?: boolean;
  recordingReminder?: boolean;
  autoMode?: boolean;
  hideFromSharing?: ShareHiding;
  oldWindowsSharing?: OldWindowsSharing;
  shareOneWindow?: boolean;
  sendDiagnostics?: boolean;
  autostart?: boolean;
  menuBarIcon?: boolean;
  menuBarTimer?: boolean;
  dockBadge?: boolean;
  closeQuits?: boolean;
  dictationOutput?: "type" | "clipboard";
  clientId?: string | null;
  consentAcknowledged?: boolean;
  overlayCorner?: Corner;
  afterCall?: AfterCall;
  askWhen?: AskWhen;
  callWindowOpens?: CallWindowOpens;
  skipCallsShorterThanS?: number;
  askUnknownApps?: boolean;
  siteRules?: SiteRule[];
  captionLines?: number;
  browserAutomation?: boolean;
  autoRecordApps?: Record<string, boolean>;
  captionStyle?: CaptionStyle;
  inputDevice?: string | null;
  farSideWarning?: boolean;
  transcriptionLanguage?: TranscriptionLanguage | null;
  dictationMode?: DictationMode;
  dictationCleanup?: boolean;
  dictationSounds?: boolean;
  dictationReplacements?: DictationReplacement[];
  dictationSnippets?: DictationSnippet[];
  appLock?: boolean;
  lockAfterMinutes?: LockAfterMinutes;
  activityNotifications?: boolean;
  quietHours?: boolean;
  quietFrom?: string;
  quietTo?: string;
  notificationCategories?: Partial<Record<NotificationCategory, boolean>>;
  notificationSounds?: Partial<Record<NotificationCategory, boolean>>;
  onboardingDone?: boolean;
  screenMoments?: boolean;
  screenTarget?: ScreenTarget;
  screenExcludedApps?: string[];
  screensDuring?: ScreensDuring;
  screenHelpTarget?: Settings["screenHelpTarget"];
  assistPhoneActions?: boolean;
  errorReports?: boolean;
}

/** A bookmark just made on the current recording (`recording:marked`); `count` is how many it has now. */
export interface MarkPayload {
  atMs: number;
  tag: string | null;
  note: string | null;
  count: number;
}

/** A microphone for the device picker; `id` is what `inputDevice` stores. */
export interface InputDevice {
  id: string;
  name: string;
  isDefault: boolean;
  /** A Bluetooth headset or earbuds (v1.5): "Accuracy is lower with Bluetooth mics". */
  bluetooth: boolean;
}

/** The 10-second test recording: loudest 100 ms per side (0-1), whether each side was heard, and a WAV to play. */
export interface TestResult {
  seconds: number;
  micPeak: number;
  systemPeak: number;
  micHeard: boolean;
  systemHeard: boolean;
  wavBase64: string;
}

/** A permission the guided steps and the Mac check name (since v1.5). */
export type PermissionKind = "microphone" | "system_audio" | "screen";
/** A pane of the system's settings the app can open. */
export type SettingsPane = PermissionKind | "automation" | "sound" | "software_update" | "call_audio";

/** How one side came through Check my setup (V23-27): heard; sound too little to count; the microphone's exact silence;
 * a Mac's other side held back by System Audio Recording. */
export type SetupSide = "heard" | "quiet" | "nothing" | "not_allowed";
/** What Check my setup found (V23-27): local levels only, nothing recorded or sent, no minutes used. */
export interface SetupResult {
  me: SetupSide;
  them: SetupSide;
  /** The microphone heard the other side through the speakers (never with headphones). */
  echo: boolean;
  headphones: boolean;
  platform: "macos" | "windows" | "other";
  /** Stopped before it was done. */
  stopped: boolean;
}

/** Something the system does not let EchoLedger use, and what a recording holds without it. */
export interface MissingPermission {
  kind: PermissionKind;
  sentence: string;
  /** A call's other side found not recorded by the recording itself (2.0.6): a tap held back (System Audio
   * Recording), or `no_sound`: only silence for the call's first 10 s while it played sound ("Can't hear your
   * computer's sound"). A long silence later is the 30-second "not hearing the other side" warning
   * (`capture:far_side`) instead. */
  otherSide?: "permission" | "no_sound" | "not_yet";
}

export interface PermissionsStatus {
  microphone: PermissionState;
  /** This Mac's sound and Screen Recording (since v1.5); `allowed` on Windows. */
  systemAudio?: PermissionState;
  screen?: PermissionState;
  browserAutomation: boolean;
  platform: "windows" | "macos" | "other";
  /** What is off now and what a recording holds without it (since v1.5). */
  missing?: MissingPermission[];
  /** A permission that was granted has gone: one calm sentence, until dismissed or granted again. */
  lost?: string | null;
  /** macOS: allowed before on this computer, "not asked" now (D-120): another copy of EchoLedger may hold it, or the
   * privacy settings were reset, so it is said as a possibility. */
  allowedBefore?: PermissionKind[];
  /** macOS: Screen Recording still reads `reopen` although EchoLedger was reopened since it was allowed: not Quit &
   * reopen again, but switch EchoLedger off and on in System Settings. */
  reopenDidNotApply?: boolean;
  /** macOS: system audio and Screen Recording are read through the privacy call that tells "not asked" apart; `false`:
   * their `unknown` says nothing (D-136). Missing (an older core): as if it could. */
  canTellNotAsked?: boolean;
}

/** One line about the running recording's devices (since v1.5): one that is gone, or news of a change. */
export interface DeviceNote {
  text: string;
  /** The same in the few words the closed pill has room for ("No sound coming in"), when the line is longer. */
  short?: string | null;
  warning: boolean;
  /** Which device a warning is about: `mic` (the microphone) or `sound` (this computer's sound, both devices, or no sound
   * from this computer); none for news. */
  device?: "mic" | "sound" | null;
  /** News that their voice now comes from the device the call app plays on (Windows 10, for 3 s): the pill says it
   * under itself in either look, with the sound icon. Missing for any other note. */
  followed?: boolean;
  /** The device's name as `text` says it (the follow's news): a row too short for the line cuts the name, never the
   * sentence round it (lib/controls aroundName). Missing for any other note. */
  name?: string;
}

/** Help & diagnostics → Run Mac check (since v1.5). */
export type CheckState = "ok" | "limited" | "off" | "failed";
export interface CheckItem {
  key: string;
  title: string;
  state: CheckState;
  detail: string;
  /** The detail as a line with values; none for a fixed one. */
  sentence?: CoreSentence;
  /** A button to the System Settings pane that fixes it, or, with `reopen`, Quit & reopen (Screen Recording allowed while
   * EchoLedger ran). */
  fix: { label: string; settings: SettingsPane; reopen?: boolean } | null;
}
export interface CheckProgress {
  index: number;
  total: number;
  line: string;
  done: CheckItem[];
}
export interface CheckReport {
  /** `macos` or `windows`: the computer the check ran on (an older core leaves it out). */
  platform?: "macos" | "windows";
  items: CheckItem[];
  stopped: string | null;
  finishedAt: string;
  appVersion: string;
  osVersion: string;
  model: string;
  /** Who made the computer ("Apple", "Dell Inc."); empty when the system did not say. */
  brand?: string;
  sentAt: string | null;
}

/** `capture:far_side`: the other side has been silent for `seconds` (`silent`) or is heard again. */
export interface FarSidePayload {
  silent: boolean;
  seconds: number;
}

/**
 * A process holding the microphone and why EchoLedger does or does not record it (Settings › Calls & meetings).
 * `app` is the call app it is identified as, `site` the matched browser host or rule id.
 */
export interface MicUser {
  name: string;
  app: string | null;
  holdsMic: boolean;
  playsAudio: boolean;
  site: string | null;
  decision: MicDecision;
  reason: IgnoreReason | null;
}

/** Live Assist (docs/API_ASSIST.md 1.9.0-g): the core's side of the card's commands (desktop/src/v2/assist/adapter.ts). */
export type AssistMeetingType = "interview" | "boss" | "existing_client" | "new_client" | "general";
export type AssistHintLevel = "keywords" | "outline" | "full" | "natural";
export type AssistThinking = "less" | "medium" | "more";
export type AssistThinkingInfo = { level: AssistThinking; model: string; first_words_ms: { less: number; medium: number; more: number; measured: boolean } };
export type AssistMode = "fast" | "balanced" | "deep" | "max";
export type AssistLanguageHelp = "off" | "urdu" | "roman_urdu" | "arabic";
export type AssistPrepStatus = "draft" | "scheduled" | "armed" | "done" | "cancelled";
export interface AssistPrepDocument {
  file_id: string;
  name: string;
  tokens: number | null;
}
export interface AssistPrepDraft {
  id?: string;
  meeting_type: AssistMeetingType;
  title: string;
  counterpart: string;
  company: string;
  project_id: string | null;
  goals: string;
  done: string;
  not_done: string;
  to_discuss: string;
  instructions: string;
  hint_level: AssistHintLevel;
  mode: AssistMode;
  language_help: AssistLanguageHelp;
  scheduled_at: string | null;
}
export type AssistPrep = AssistPrepDraft & { id: string; status: AssistPrepStatus; documents: AssistPrepDocument[] };

/** Get ready (V23-22, docs/API_ASSIST.md "Get ready"): the composer's boxes. */
export type PrepSection = "job" | "cv" | "extra" | "client_asked" | "my_work" | "notes";
/** One bubble: typed text, a file or photo, a voice note, the saved CV, or the project. Its `text` comes on the single read. */
export interface PrepItem {
  id: string;
  section: PrepSection | string;
  kind: "text" | "file" | "voice" | "saved_cv" | "project" | string;
  name: string | null;
  mime: string | null;
  size_bytes: number | null;
  pages: number | null;
  duration_ms: number | null;
  library_file_id: string | null;
  language: string | null;
  status: "ready" | "reading" | "failed" | string;
  error: string | null;
  edited: boolean | null;
  position: number | null;
  text: string | null;
}
/** What Get ready made of the bubbles (`result`; the pack goes to the relay only). */
export interface PrepBuild {
  status: "none" | "building" | "ready" | "stale" | "failed" | string;
  tier: string | null;
  model: string | null;
  built_at: string | null;
  error: string | null;
  notice: string | null;
  corrections_used: number | null;
  corrections_left: number | null;
  result: PrepResult | null;
}
/** Get ready's result: every part optional (a field the server left out is not shown). */
export interface PrepResult {
  summary?: string | null;
  summary_en?: string | null;
  title?: string | null;
  counterpart?: string | null;
  company?: string | null;
  role?: string | null;
  project?: string | null;
  scope?: string[] | null;
  out_of_scope?: string[] | null;
  strengths?: { text: string; evidence?: string | null }[] | null;
  gaps?: string[] | null;
  questions?: { q: string; why?: string | null; answer?: string | null; type?: string | null; own?: boolean | null }[] | null;
  stories?: { title: string; situation?: string | null; action?: string | null; result?: string | null }[] | null;
  intro?: string | null;
  opening?: string | null;
  asked?: string[] | null;
  done?: string[] | null;
  not_done?: { item: string; status?: string | null; reason?: string | null; date?: string | null }[] | null;
  ask_them?: string[] | null;
  missing_info?: { key: string; question: string }[] | null;
}
/** The plan's limits for preps (a prep's `limits`, the entitlements' `limits.prep`): each only when the server sent it. */
export interface PrepLimits {
  files?: number;
  files_per_box?: number;
  pages?: number;
  voice_notes?: number;
  saved_cvs?: number;
  voice_notes_month?: number;
  corrections?: number;
  file_mb?: number;
  photo_mb?: number;
  voice_seconds?: number;
  item_chars?: number;
  tiers?: string[];
  default_tier?: string;
  /** The server reads a spoken answer's words without keeping a voice note (`voice-words`). */
  voice_words?: boolean;
}
/** A prep with Get ready's parts (1.9.0-t). */
export type AssistPrepV2 = AssistPrep & {
  my_name: string;
  use_project: boolean | null;
  keep: boolean | null;
  items: PrepItem[];
  prep: PrepBuild | null;
  limits: PrepLimits | null;
  /** The voice notes ever added to this prep (the server's count: a deleted one gives none back); none from a server
   *  that doesn't say, when the bubbles are counted. */
  voice_notes_added?: number | null;
  /** When the prep last changed (RFC 3339): Coming up's drafts, newest first. */
  updated_at?: string | null;
};
/** A saved CV ("My documents"). */
export interface LibraryFile {
  id: string;
  kind: string;
  name: string;
  mime: string | null;
  size_bytes: number | null;
  pages: number | null;
  language: string | null;
  status: string;
  error: string | null;
  created_at: string | null;
}
/** The plan's sizes a file is checked against before it is read (`file_mb`, `photo_mb`). */
export type PrepSizes = { fileMb?: number | null; photoMb?: number | null };
export interface AssistStarted {
  session_id: string;
  /** Started from a prep: the call is saved without the after-call card. */
  auto_saved: boolean;
  mode: AssistMode | "captions_only";
  allowed_modes: AssistMode[];
  seconds_left: number | null;
  practice: boolean;
}
/** Where a practice starts (V23-22): a prepared question (its place among Get ready's questions), or the opening. */
export interface PracticeFrom {
  question?: number | null;
  opening?: boolean;
  /** Practice these again (V23-23): these questions only, in order, with the answers shown after the person's. */
  questions?: { q: string; answer: string; type: string }[] | null;
}
export type AssistSendKind = "help_now" | "regenerate" | "shorter" | "formal" | "detailed" | "humanize" | "translate" | "cancel"
  | "deeper" | "translate_roman_urdu" | "translate_arabic"
  /** Practice's Next question (V23-08). */
  | "practice_next";
export interface AssistCardSettings {
  mode?: AssistMode;
  hint_level?: AssistHintLevel;
  thinking?: AssistThinking;
  paused?: boolean;
  muted_seconds?: number;
}
/** `assist:message`: the relay's messages as it sends them (without `seq`) and the core's `turn`, `budget` and `ended`. */
export type AssistMessage =
  | { type: "ready"; session_id: string; mode: AssistMode | "captions_only"; requested_mode: AssistMode; allowed_modes: AssistMode[]; resumed: boolean; practice: boolean; meeting_type?: AssistMeetingType; hint_level?: AssistHintLevel; thinking?: AssistThinkingInfo | null }
  | ({ type: "thinking" } & AssistThinkingInfo)
  | { type: "suggestion_start"; suggestion_id: string; turn_id: string | null; kind: "answer" | "help_now" | "regenerate" | "shorter" | "formal" | "detailed" | "humanize" | "translate" | "upgrade" | "other"; speculative: boolean; replaces: string | null; mode: string; model: string; draft: boolean }
  | { type: "token"; suggestion_id: string; text: string }
  | { type: "suggestion_end"; suggestion_id: string; status: "done" | "cancelled" | "superseded" | "other" }
  | { type: "skip"; suggestion_id: string; turn_id?: string | null }
  | { type: "mode_changed"; from: string; to: string; reason: "budget" | "budget_restored" | "plan" | "assist_time" | "requested" | "other"; requested?: AssistMode | null }
  | { type: "error"; code: string; message: string; retry: boolean; suggestion_id: string | null; in_reply_to: number | null; fatal: boolean }
  | { type: "turn"; turn_id: string; channel: "me" | "other"; text: string; final: boolean }
  | { type: "budget"; seconds_left: number | null; seconds_total: number | null }
  | { type: "session_active"; session_id: string; practice: boolean; text: string; action: string; again?: { prep_id: string | null; client_ref: string | null; mode: string; practice: boolean } }
  | { type: "offer"; prep_id: string; title: string; caller: string | null; question: string; client_ref: string }
  | { type: "companion"; offered: boolean; connected: boolean }
  | { type: "ended"; reason: "closed" | "replaced" | "wrong_session" | "insecure" | "gave_up" | "token_rejected" | "app_update_required"; message: string | null };
/** `assist_state`: the session so far, for a window opened mid-session. */
export interface AssistSnapshot {
  messages: AssistMessage[];
  hint_level: AssistHintLevel;
  thinking?: AssistThinking;
  paused: boolean;
  muted_until: string | null;
  meeting_type: AssistMeetingType | null;
}

/** The interface flags (contract 2.0.0-a): every flag the app knows, on or off, for this person, and the "classic"
 * choice; `ui:flags` carries the same when the cached flags change. */
export interface UiFlagsAnswer {
  ui_flags: Record<string, boolean>;
  ui_classic: boolean;
  /** The design switch (since 2.0.0-g); null from an older server (show only the 2.0.0-a switch). */
  ui_design?: UiDesign | null;
}
/** `ui_design` (docs/API.md "The design switch"): show Try the new design while `can_try`, Switch back to classic
 * while `can_switch_back`. */
export interface UiDesign {
  choice: "v2" | "classic" | null;
  current: "v2" | "classic";
  can_try: boolean;
  can_switch_back: boolean;
}
/** The same, by the name the design switch's reader uses (v2/flags.ts). */
export type UiDesignAnswer = UiDesign;

/** The last app that used the microphone without being recorded, and when it was last seen so (kept by the core). */
export interface NotRecordedMic {
  user: MicUser;
  /** RFC 3339. */
  at: string;
}

/** One of the person's lists (contract 2.0.0-m): a label with its colour and place in the Library's row. */
/** A saved view as the server keeps it (contract 2.0.0-p): a filter set, the search and how the list is shown. */
export interface ServerView {
  id: string;
  name: string;
  filters: Record<string, unknown>;
  search: string | null;
  sort: string;
  group: string;
  density: string;
  position: number;
  client_ref?: string | null;
}

/** A view change the server refused for good (a 4xx: `views_limit`, `view_not_found`, `validation_failed`…), its
 * message in the app's words; offline and passing trouble are errors instead (the change is sent again later). */
export interface ViewRefusal {
  status: number;
  code: string | null;
  message: string;
}
export type ViewAnswer<T> = T | { refused: ViewRefusal };

/** `DELETE /api/lists/{key}`'s answer: the recordings that lost the label, and (2.0.0-ce) until when Undo works. */
export interface ListDeleted {
  key: string;
  changed: number;
  restore_until?: string | null;
}

export interface ListItem {
  /** The name in lower case. */
  key: string;
  name: string;
  /** "#rrggbb", or null (the neutral colour). */
  color: string | null;
  position: number;
  /** The person's recordings in it, not in Trash. */
  count: number;
  /** Its icon, a name from the shared icon list (contract 2.0.0-ce), or null (or absent, from an older server): its dot. */
  icon?: string | null;
}

/** An Improve of a recording's transcript (contract 2.0.0-ab, RTX-01): nothing of its text. */
export interface ImproveJob {
  id: string;
  session_id: string;
  status: "waiting" | "running" | "done" | "failed" | "cancelled";
  /** 0 while waiting, 5–95 while running, 100 when done; it never goes back. */
  progress: number;
  /** What it runs in; null is Auto. */
  language: string | null;
  /** null is Auto; 3 is "3 or more". */
  speakers: 2 | 3 | null;
  /** The plan minutes it was estimated to use when it started; null when it bills nothing (2.0.0-ac). */
  minutes?: number | null;
  transcript_id?: string | null;
  previous_transcript_id?: string | null;
  error_code?: string | null;
  started_at?: string | null;
  finished_at?: string | null;
}

/** `GET /api/sessions/{id}/improve`, and the session's `improve` (2.0.0-ac): the job and what the sheet offers. */
export interface ImproveAnswer {
  job: ImproveJob | null;
  /** The plan minutes an Improve would use now; null when it bills nothing (no "Uses about N min" then). */
  estimate_minutes?: number | null;
  /** Whether the Speakers choice is used (false: Urdu, Arabic, a call's two channels; no Speakers then). */
  speakers_supported?: boolean;
}

/** One version of a recording's transcript (2.0.0-ab): the current one, or one kept until `kept_until`. */
export interface TranscriptVersion {
  transcript_id: string;
  current: boolean;
  language: string | null;
  provider?: string | null;
  provider_label?: string | null;
  completed_at?: string | null;
  kept_until: string | null;
}

export interface LibraryItem {
  id: string;
  deleted: boolean;
  updated_at: string;
  /** When retention moved its audio to Trash (since 2.0.0-al); its transcripts stay. */
  audio_deleted_at?: string | null;
  /** What goes at `expires_at` (since 2.0.0-am): its audio only, or all of it. */
  expires_scope?: RetentionScope | null;
  client_ref?: string;
  source_device?: "phone" | "desktop" | "web";
  source_device_label?: string;
  source_device_icon?: string;
  source_app?: string;
  source_app_label?: string;
  device?: { id: string; name: string } | null;
  client?: { id: string; name: string; color?: string | null; avatar?: string | null } | null;
  title?: string;
  /** The server named it from what was said (Phase 1C); false or missing for a title a person set. */
  title_auto?: boolean;
  /** Where `title` came from (since 2.0.0-k): a person's own rename, the person called ("Call with …"), the automatic
   * title, or the app's name for an untitled recording. Missing on older servers. */
  title_source?: "own" | "person" | "auto" | "app";
  /** The name of the file an imported recording came from, for Details (since 2.0.0-ah); null when not imported, missing
   * on older servers. The title is the automatic one. */
  file_name?: string | null;
  /** Who the call was with, when known (since v1.2): a call app's window title, the phone's contacts… */
  caller?: { name?: string | null; number?: string | null; source?: string | null } | null;
  started_at?: string;
  duration_ms?: number | null;
  status?: string;
  /** Bookmarks on the recording and the distinct tags among them (since v1.1). */
  marker_count?: number;
  tags?: string[];
  /** Pinned to the top and recording labels (since v1.1, B15). */
  pinned?: boolean;
  labels?: string[];
  /** The person's colour of each label that has one, label as spelt here => "#rrggbb" (since 2.0.0-i). */
  label_colors?: Record<string, string>;
  /** The person flagged it (since 2.0.0-i). */
  important?: boolean;
  /** The person has opened it (since v1.3): false is unread. */
  opened?: boolean;
  /** Never deleted by retention (B17). */
  keep?: boolean;
  /** The recording's language (null = automatic) and its chip, "UR+EN" (since v1.1.2). */
  language?: TranscriptionLanguage | null;
  language_chip?: string;
  /** Screen moments of the recording (since v1.5); missing on a server without them. */
  screen_count?: number;
  transcript?: {
    final_status: string | null;
    final_transcript_id: string | null;
    live_available: boolean;
    live_transcript_id?: string | null;
    preview: string | null;
    /** Which language and engine made the final transcript, and a wrong-script warning (since v1.1.2). */
    final_language?: string | null;
    final_provider?: string | null;
    final_provider_label?: string | null;
    final_model?: string | null;
    live_language?: string | null;
    script_warning?: string | null;
    /** Why the final transcript failed; `no_audio`: nothing was heard (since v1.1.2). */
    final_error_code?: string | null;
    /** The other version: the previous transcript after "Re-transcribe as", or a second engine's run (since v1.2). */
    alternate_transcript_id?: string | null;
    alternate_status?: string | null;
    alternate_language?: string | null;
    /** Parts done of all parts while a long recording is transcribed in pieces (since v1.2). */
    final_progress?: TranscriptProgress | null;
    /**
     * The views of the final transcript (since 2.0.0-n on a row): "making" from the moment the transcript is done until
     * the default view is written (`progress` `{}` until the first lines are), "failed" when it stopped or went quiet.
     */
    views?: ViewsSummary | null;
  };
  /** How it got into its project (since v1.5): by hand, the caller is a contact, a filing rule; null = the Inbox. */
  filed_by?: "user" | "contact" | "rule" | null;
  /** When it ended (Needs you's 24 hours are counted from it when no attempt is under way). */
  ended_at?: string | null;
  /** When its current upload or transcript attempt began (since 2.0.0-p): Needs you's 24 hours are counted from it. */
  processing_since?: string | null;
  /** Its value in the Library's Source, Status and Language filters, as the server works them out (since 2.0.0-p), and
   * its state in the glossary's words (`state`, since 2.0.0-r). */
  facets?: { source?: string; status?: string; language?: string; kind?: string; state?: string } | null;
}

/**
 * A client folder (B15), called a project in the apps since v1.5: `avatar` is one emoji or two letters; pinned folders
 * come first. A project can sit in another one (at most 4 levels); an older server sends none of the v1.5 fields.
 */
export interface ClientFolder {
  id: string;
  name: string;
  color?: string | null;
  avatar?: string | null;
  pinned?: boolean;
  /** The client's default language (since v1.1.2); null = the console default. */
  language?: TranscriptionLanguage | null;
  keyterm_count?: number;
  /** Recordings directly in it. */
  session_count?: number;
  /** Claude writes call notes after each kept recording of this client (since v1.4, default on). */
  ai_notes?: boolean;
  /** Its share links also show what came into it by itself (since 2.0.0-dt); missing on an older server. */
  link_yes?: boolean;
  /** The project it sits in (since v1.5); null = the top level. */
  parent_id?: string | null;
  /** Its ancestors from the top (since v1.5), empty at the top. */
  path?: { id: string; name: string }[];
  children_count?: number;
  /** Recordings in it and in its subfolders (since v1.5). */
  nested_session_count?: number;
  /** Screen moments are kept for its meetings (since v1.5, default on); missing on a server without them. */
  screens?: boolean;
  /** Its recordings are never deleted automatically (since 2.0.0-am, STO-A); missing on an older server. */
  keep_forever?: boolean;
  /**
   * Archived (UX-09: listed last in the Projects panel). No server sends it yet; the server piece is to come, as either
   * of these.
   */
  archived?: boolean;
  archived_at?: string | null;
  /** Its icon, one of the contract's Tabler names, or null for its initials (since 2.0.0-cd, used with projects_v2). */
  icon?: string | null;
  /** Its colour, one of 8 names; the server answers the default from the name when none was chosen (since 2.0.0-cd). */
  color_token?: string | null;
  /** The person picked its colour (since 2.0.0-cd). */
  color_token_chosen?: boolean;
  /** One line about it, at most 140 characters (since 2.0.0-cd). */
  description?: string | null;
  /** Its files: documents, images and pasted instructions (since 2.0.0-cd). */
  file_count?: number;
  /** Its newest recording, file or submission (since 2.0.0-cd); "Last activity" sorts by it. */
  last_activity_at?: string | null;
}

/** The smart folders of the Library (since v1.5): views the server computes, never copies. */
export type SmartFolder = "inbox" | "whatsapp" | "whatsapp_business" | "google_meet" | "zoom" | "teams" | "phone" | "voice_notes" | "imported" | "shared";
/** `GET /api/library/views` `folders`: the smart folders, and (2.0.0-cc) `submissions`, those with no project. */
export type LibraryFolderKey = SmartFolder | "submissions";

/** `GET /api/library/views`: counts of the smart views and labels and, since v1.5, of the smart folders. */
export interface LibraryViews {
  views?: Record<string, number>;
  labels?: { label: string; count: number }[];
  /** Missing on an older server, which then shows no smart folders. */
  folders?: Partial<Record<LibraryFolderKey, number>> | null;
}

/** A project's filing rule (since v1.5): the title contains `value`, the recording comes from an app, or the caller is a contact. */
export type RuleKind = "title" | "app" | "contact";
export interface FilingRule {
  id: number | string;
  kind: RuleKind;
  value: string;
  created_at?: string | null;
}

/** Who may open a share link (since v1.5): anyone with it, anyone with it and the password, the people named. */
export type ShareAudience = "public" | "password" | "people";

/** What the share dialog asks for (Rust `sharing::ShareOptions`); `expiresAt` null = the link never expires. */
export interface ShareOptions {
  audience: ShareAudience;
  password?: string | null;
  people?: string[];
  allowDownload: boolean;
  expiresAt?: string | null;
  view?: TranscriptView | null;
}

/** A recording or a project a teammate sent (since v1.5); `session` is read-only. */
export interface SharedItem {
  id: string;
  kind: "session" | "project";
  from: Person | null;
  note: string | null;
  title: string | null;
  sent_at: string | null;
  saved_at: string | null;
  session: LibraryItem | null;
  client: ClientFolder | null;
}

/** A request link (since v1.5): a page where anyone can send voice notes and files into a project or the Inbox. */
export interface RequestLink {
  id: string;
  /** Only right after it was made. */
  url?: string;
  title: string | null;
  client_id: string | null;
  expires_at: string | null;
  max_files: number | null;
  max_mb: number | null;
  received: number;
  revoked_at: string | null;
  created_at?: string | null;
  /** The message page's settings (2.0.0-cc, flag request_messages); absent from an older server. */
  message_max_chars?: number;
  voice_note_max_minutes?: number;
  name_required?: boolean;
  email_required?: boolean;
  /** How many messages (submissions) the link received (2.0.0-cc). */
  submissions?: number;
}

/** One part of a request submission (2.0.0-cc): where it is now and whether it is in Trash. */
export interface SubmissionPart {
  id: string;
  kind: "message" | "voice_note" | "recording" | "screenshot" | "file" | string;
  name: string | null;
  mime: string | null;
  size_bytes: number | null;
  /** Where the part is now: a project, or null (the Inbox for a recording, the submission for the rest). */
  client_id: string | null;
  /** The recording (voice notes and recordings). */
  session_id: string | null;
  /** The project file (the message, screenshots and documents while they are in a project). */
  file_id: string | null;
  removed_at: string | null;
}

/** What someone sent through a request link, as one item (2.0.0-cc, flag request_messages). */
export interface RequestSubmission {
  id: string;
  request_link_id: string;
  request_link_title: string | null;
  client_id: string | null;
  sender: { name: string | null; email: string | null };
  /** The server's cleaned HTML: shown only through lib/messageHtml (an allow-list of elements), never as HTML. */
  message_html: string | null;
  message_text: string | null;
  /** The list cut a very long message (2.0.0-cn): no HTML, and only its first words as text; `requestSubmission` has it
   *  whole. Missing from an older server, which never cuts one. */
  message_cut?: boolean;
  message_chars: number | null;
  counts: { voice_notes: number; recordings: number; screenshots: number; files: number };
  parts: SubmissionPart[];
  created_at: string;
}

/** A request link's message settings (Rust `sharing::RequestLinkSettings`): only those given are sent. */
export interface RequestLinkSettings {
  messageMaxChars?: number;
  voiceNoteMaxMinutes?: number;
  nameRequired?: boolean;
  emailRequired?: boolean;
}

/** What the Request files sheet asks for (Rust `sharing::RequestLinkOptions`); `clientId` null = the Inbox. */
export interface RequestLinkOptions {
  title: string;
  clientId: string | null;
  expiresAt: string | null;
  maxFiles: number | null;
  maxMb: number | null;
  /** The message page's settings (request_messages, 2.0.0-cc); left out = the server's defaults. */
  messageMaxChars?: number;
  voiceNoteMaxMinutes?: number;
  nameRequired?: boolean;
  emailRequired?: boolean;
}

/** What a share, project or request link is for this workspace (`GET /api/links/resolve`, since v1.5). */
export type ResolvedLink =
  | { kind: "session"; session_id: string }
  | { kind: "project"; client_id: string }
  | { kind: "shared"; shared_id: string }
  | { kind: "request"; request_link_id: string };

/** A line of a client's memory (since v1.4): what was decided, asked, changed or is in scope. */
export type MemoryKind = "scope" | "decision" | "question" | "change";
export interface MemoryLine {
  id: string;
  kind: MemoryKind;
  text: string;
  happened_on: string | null;
  pinned: boolean;
  /** Where it came from: a call (at `at_ms`), a file, or a person. */
  source: { type: "call" | "file" | "user"; id?: string | null; at_ms?: number | null } | null;
}

/** The one-page brief of a client; `goal` is a line, the others are lists of lines. */
export interface BriefSections {
  goal?: string | null;
  scope?: string[];
  constraints?: string[];
  deadlines?: string[];
  budget?: string[];
  people?: string[];
  glossary?: string[];
}
export interface ClientBrief {
  sections: BriefSections | null;
  /** A person edited it: it is never rewritten by itself. */
  edited: boolean;
  status: "none" | "working" | "ready" | "failed";
  error: string | null;
  generated_at: string | null;
  updated_at: string | null;
}

/** One line of call notes: `verify` = the transcript was unclear there; `at_ms` = the moment of its first line. */
export interface NoteItem {
  text: string;
  verify: boolean;
  lines: number[];
  at_ms: number | null;
  /** Changes only: what kind of change it is. */
  kind?: "add" | "remove" | "modify";
}
export interface NoteSection {
  key: string;
  heading: string;
  items: NoteItem[];
}
/** The notes Claude writes after a kept recording of a client (since v1.4). */
export interface CallNotes {
  id: string;
  session_id: string;
  status: "pending" | "ready" | "failed" | "skipped";
  error: string | null;
  language: string | null;
  sections: NoteSection[];
  created_at: string | null;
  session?: { id: string; title: string | null; started_at: string | null; duration_ms: number | null } | null;
}

/** A file or pasted instructions in a client's workspace; files are read on the server (`extracting`). */
export interface ClientFile {
  id: string;
  name: string;
  mime: string | null;
  size_bytes: number | null;
  pages: number | null;
  status: "extracting" | "ready" | "failed";
  error: string | null;
  instructions: boolean;
  created_at: string | null;
}

/** `GET /api/clients/{id}/workspace` (since v1.4). */
export interface ClientWorkspace {
  client: { id: string; name: string; ai_notes: boolean };
  ai: { configured: boolean; spent_usd: number; budget_usd: number; client_spent_usd: number };
  brief: ClientBrief | null;
  memory: MemoryLine[];
  notes: CallNotes[];
  files: ClientFile[];
}

/** The language of an Ask answer or of call notes written again. */
export type AnswerLanguage = "en" | "roman_urdu";
/** Where an AI answer was shown, for what the person says about it (POST /api/v1/ai-feedback). */
export type FeedbackSurface = "ask" | "live_assist" | "practice";
export type FeedbackRating = "up" | "down";
export type FeedbackReason = "wrong" | "harmful" | "offensive" | "other";
/** Thumbs up or down, or a report with its reason and an optional note (up to 500 characters), and the answer itself. */
export type AiFeedback = { surface: FeedbackSurface; rating?: FeedbackRating; reason?: FeedbackReason; note?: string; answerExcerpt?: string };
/** A source of an Ask answer: a moment of a call or a page of a file. */
export interface AnswerCitation {
  type: "call" | "file";
  session_id?: string | null;
  file_id?: string | null;
  title: string;
  at_ms?: number | null;
  page?: number | null;
  quote?: string | null;
}
export interface ClientAnswer {
  answer: string;
  citations: AnswerCitation[];
}
export interface SessionOrganisePatch {
  title?: string | null;
  client_id?: string | null;
  pinned?: boolean;
  labels?: string[];
  /** Never deleted by retention (B17). */
  keep?: boolean;
  /** The recording's language, changed without re-transcribing it (null: automatic). */
  language?: TranscriptionLanguage | null;
}

/** The four choices for a call (contract 2.0.0-w "The choices"). */
export type CallAction = "ask" | "always_transcribe" | "always_audio" | "dont_record";

/** One call rule: for a contact (`number` and/or `name`), a contact group (set on the phone) or a Source. */
export interface CallRule {
  id: string;
  kind: "contact" | "group" | "source";
  number?: string | null;
  name?: string | null;
  group?: "favourites" | "saved_contacts" | "unknown_numbers" | null;
  source_app?: string | null;
  action: CallAction;
  created_at?: string | null;
  updated_at?: string | null;
}

/** A new rule as the desktop makes them: a Source, or a contact by name (it knows no numbers). */
export type CallRuleInput = { kind: "source"; source_app: string; action: CallAction } | { kind: "contact"; name: string; action: CallAction };

/** `GET /api/call-rules` (contract 2.0.0-w): the account's settings (`after_call` null: never chosen) and its rules. */
export interface CallRules {
  after_call: CallAction | null;
  ask_when: "after_call" | "at_start" | null;
  short_calls: "dont_keep" | "keep" | null;
  short_call_seconds: number | null;
  version: number | null;
  updated_at: string | null;
  rules: CallRule[];
  /** Turned-down offers (2.0.0-x), as sent. */
  declined: unknown[];
  /** The choices that follow the account (2.0.0-x), as sent. */
  preferences?: unknown;
}

/** Mark as read / unread for many (contract 2.0.0-y): the recordings marked, and every other id as it was sent. */
export type OpenedMany = { done: string[]; not_found: string[] };

export type BulkAction = "move" | "label" | "unlabel" | "pin" | "unpin" | "keep" | "unkeep" | "important" | "unimportant" | "delete";
/** A recording in the undo bin (B17; for the server's hours, lib/trash.ts). */
export interface BinItem {
  id: string;
  title: string;
  client: { id: string; name: string } | null;
  started_at: string;
  duration_ms: number | null;
  deleted_at: string;
  erase_at: string;
  /** Only its audio is in Trash (retention, since 2.0.0-am); restoring brings the audio back. */
  audio_only?: boolean;
}
export interface StorageInfo {
  recordings_bytes: number;
  recordings_count: number;
  disk_free_bytes: number | null;
  disk_total_bytes: number | null;
  retention_days: number;
}
export type BulkExportFormat = "txt" | "md" | "srt" | "vtt" | "json" | "docx";

export interface Segment {
  channel: number;
  speaker: string;
  start_ms: number;
  end_ms: number;
  text: string;
  /** Word timings when the engine gave them (an edited line has none); `confidence` 0-1 when the engine scored it. */
  words?: { text: string; start_ms: number; end_ms: number; confidence?: number | null }[];
  /** The engine was not sure of this line (since v1.2); it is kept as heard. */
  uncertain?: boolean;
  /** Double-check: what a second engine heard on this line when it disagreed (since v1.2); never merged. */
  check?: { provider: string; label: string; text: string } | null;
}

/** Parts done of all parts while a recording is transcribed (since v1.2; for every run since v1.5 Phase 1C, `total` 1 for
 * a run in one piece), and the time left from the server's measured speed (null until there is a measure; missing on an
 * older server). */
export interface TranscriptProgress {
  done: number;
  total: number;
  eta_seconds?: number | null;
}

/** Lines done of lines per view while the views are being made (`views.progress`, Phase 1C); `{}` otherwise. */
export type ViewsProgress = Partial<Record<TranscriptView, { done: number; total: number }>>;

/** A transcript's views as a Library row and the transcript detail carry them: their state, the view the apps open in, how far. */
export interface ViewsSummary {
  status: TranscriptViewsStatus;
  default?: "original" | TranscriptView;
  progress?: ViewsProgress;
}

export interface TranscriptDetail {
  id: string;
  kind: "live" | "final";
  provider: string;
  status: string;
  language: string | null;
  text: string | null;
  segments: Segment[];
  /** Set only when `status` is `failed`: the reason, written for the user. */
  error?: string | null;
  /** Machine-readable reason when `status` is `failed`, e.g. `no_audio` or `budget_exceeded`. */
  error_code?: string | null;
  /** The model the engine reports it used, e.g. `universal-2`. */
  model?: string | null;
  /** When its words were there, by the server's clock. */
  completed_at?: string | null;
  /** Set while the text differs from the engine's original. */
  edited_at?: string | null;
  /** Parts done of all parts while it is being made in pieces (since v1.2). */
  progress?: TranscriptProgress | null;
  /** Show as: the views this transcript can have and whether they are made (since v1.2). */
  views?: { available: TranscriptView[]; status: TranscriptViewsStatus; default?: "original" | TranscriptView; progress?: ViewsProgress } | null;
  /** Suggested fixes: likely mishearings of the client's words, nothing changes until a person decides (since v1.4). */
  suggestions?: TranscriptSuggestion[];
  /**
   * Since v1.5: an Urdu or Auto recording was transcribed by an engine the routing table ranks lower, because the
   * preferred one stayed unavailable for the whole wait (`waited`) or refused this recording (`rejected`). Missing on
   * an older server: false / null.
   */
  backup_engine?: boolean;
  backup_reason?: "waited" | "rejected" | null;
  /** Since v1.5: while an Urdu or Auto transcript waits for its preferred engine, when it tries again and why. */
  retry_at?: string | null;
  retry_reason?: "rate_limited" | "unavailable" | null;
}

/** One suggested fix: in segment `index`, `from` may be `to`. */
export interface TranscriptSuggestion {
  id: number;
  index: number;
  from: string;
  to: string;
  reason?: string | null;
  status: string;
}

/** After a line edit of a client's recording: words the edit changed, to offer "Always write X as Y" (since v1.4). */
export interface LearnOffer {
  from: string;
  to: string;
  client_id: string;
  client_name: string;
}

/** A "Show as" reading view of a transcript (since v1.2); the transcript itself never changes. `arabic` where the server offers it. */
export type TranscriptView = "roman" | "english" | "urdu" | "arabic";
export type TranscriptViewsStatus = "unavailable" | "none" | "making" | "ready" | "failed";

/**
 * What to check in a translated line: a number, amount, percent, date or time that differs from what was said (GT-02).
 * `kind` is amount, percent, number, duration, code, time or date. `heard` is the original's words, null when the
 * translation added a number; `shown` the translation's and `at` its place in the line ([start, end) in UTF-16 units, as
 * strings count here), null when it left the number out.
 */
export type ViewCheck = { kind: string; heard: string | null; shown: string | null; at: [number, number] | null };

/** `GET /api/transcripts/{id}/views`: each view as a list aligned with the segments (null for an empty line). */
export interface TranscriptViewsState {
  status: TranscriptViewsStatus;
  available: TranscriptView[];
  roman: (string | null)[] | null;
  english: (string | null)[] | null;
  urdu?: (string | null)[] | null;
  /** An English or Urdu call in Arabic, while the server offers it; absent on older servers. */
  arabic?: (string | null)[] | null;
  default?: "original" | TranscriptView;
  /** Lines done per view while making (Phase 1C). */
  progress?: ViewsProgress;
  model: string | null;
  made_at: string | null;
  error: string | null;
  /** Lines shown with their original words in a view because the view failed the checks twice (since v1.3). */
  kept?: Partial<Record<TranscriptView, number[]>>;
  /** What to check, by view and line index; {} when every line agrees, missing on an older server. Read with checksOf. */
  check?: Partial<Record<TranscriptView, Record<string, ViewCheck[]>>>;
}

/** A transcript search (`GET /api/search`); empty filters are not sent. */
export interface SearchQuery {
  q: string;
  clientId?: string | null;
  sourceApp?: string | null;
  sourceDevice?: string | null;
  from?: string | null;
  to?: string | null;
  tag?: string | null;
  bookmarked?: boolean;
  page?: number;
}

/** One matching line: jump to `start_ms`; `highlights` are [start, length] ranges in `snippet`. */
export interface SearchHit {
  transcript_id: string;
  kind: string;
  segment_index: number;
  start_ms: number;
  end_ms: number;
  speaker: string;
  snippet: string;
  highlights: [number, number][];
}

export interface SearchResult {
  data: { session: LibraryItem; hits: SearchHit[]; hit_count: number }[];
  next_page: number | null;
}

/** A share link of a recording or (since v1.5) a project; `url` is only present right after it was made. */
/** What this person sent of a recording or a project (`GET /api/sent`, since v1.5). */
export interface SentItem {
  id: string;
  kind: "session" | "project";
  to: { name: string | null; email: string | null } | null;
  title: string | null;
  note: string | null;
  sent_at: string | null;
  saved_at: string | null;
}

export interface ShareLink {
  id: string;
  /** The recording's; null for a project's link. */
  session_id: string | null;
  has_password: boolean;
  include_audio: boolean;
  expires_at: string | null;
  revoked_at: string | null;
  active: boolean;
  view_count: number;
  last_viewed_at: string | null;
  created_by: string | null;
  created_at: string;
  url?: string;
  /** Since v1.5 (missing on an older server). */
  kind?: "session" | "project";
  client_id?: string | null;
  audience?: ShareAudience;
  people?: string[];
  allow_download?: boolean;
}

/** Why a person can open a project: sent to them, or named on a link; of this project (`project` null) or of one it sits in. */
export interface MemberWay {
  via: "sent" | "link";
  project: { id: string; name: string } | null;
}

/** `GET /api/clients/{id}/members` (since 2.0.0-bp): everyone besides the person who can open a project. */
export interface ProjectMembers {
  /** One a person (by email, else name); a link's people have only `email`. */
  people: { name: string | null; email: string | null; avatar_url: string | null; avatar_version: number | null; avatar_color: number | null; ways: MemberWay[] }[];
  /** The open links that open it, newest first, the projects' it sits in included. */
  links: (ShareLink & { project: { id: string; name: string } | null })[];
  /** Since 2.0.0-dt (lib/linkYes.ts), missing on an older server: its links also show what came in by itself. */
  link_yes?: boolean;
  /** How many recordings right in it wait for that yes; 0 once it is said. */
  link_waits?: number;
  /** One waits, or a caller, a rule or a request link may bring one. */
  link_asks?: boolean;
}

export interface TranscriptRevision {
  id: string;
  source: "original" | "edit" | "replace" | "restore";
  author: string | null;
  created_at: string;
}

export type ExportFormat = "docx" | "html" | "txt" | "md" | "srt" | "vtt" | "json";

/** Live captions refused for the plan (API 2.0.0-ch): the plan that has them (its key and its name), for See plans. */
export type CaptionPlanOffer = { plan: string; name: string };

export type CaptionEvent =
  | { kind: "partial"; speaker: string; channel: number; text: string }
  | { kind: "final"; speaker: string; channel: number; text: string; startMs: number; endMs: number }
  /** `retry`: reconnecting or unavailable, the window offers Retry; `plan`: refused for the plan, it offers See plans. */
  | { kind: "status"; live: boolean; recording: boolean; provider: string | null; message: string | null; retry: boolean; plan: CaptionPlanOffer | null }
  | { kind: "clear" }
  /** The latency probe (development only): the caption just sent carried word `id`; say when it is painted. */
  | { kind: "probe"; id: number }
  /** Takes back the newest final line of `channel` with exactly `text`: it was the echo of a sentence the other
   * channel heard where it was said (the microphone re-hearing the speakers). */
  | { kind: "retract"; channel: number; text: string };

export interface RectPx {
  x: number;
  y: number;
  w: number;
  h: number;
  /** A resize handle's edge (components/ResizeHandles.tsx); none for anything else. */
  edge?: ResizeEdge;
}

/** A call-site rule. Settings store only user rules (built-ins live in the core); `app: "never"` = never record. */
export interface SiteRule {
  id: string;
  app: string;
  host: string | null;
  titlePrefix: string | null;
  titleContains: string | null;
  titleEquals: string | null;
  priority: number;
  enabled: boolean;
  /** What Settings calls a rule "Always ignore" made: the app's name ("WhatsApp") or the calling site's ("Slack"). */
  label?: string | null;
}

/** Physical desktop pixels of the recording pill's top-left corner. */
export interface PillPosition {
  x: number;
  y: number;
}

/** Where the person left a floating window and its size: its top-left as windows are placed (points on a Mac,
 * physical pixels on Windows), its size in logical px. */
export interface WindowPlace {
  x: number;
  y: number;
  w: number;
  h: number;
}

/** Small by default (ui_compact_floating): where the captions and the card were left on each display, the newest first.
 * `display` is the display's usable area as windows are placed; `body`, what people see, in CSS px from that area's
 * top-left; `size` S, M or L, null for a dragged size. Kept by the core (overlay/floating.rs); the pages read nothing here. */
export interface FloatingPlaces {
  captions: FloatingSpot[];
  assist: FloatingSpot[];
}

/** A window small by default: its size (S, M or L; null for a dragged size) and whether its text is Urdu
 *  (`floating_size`, `floating_state` and the `floating:size` event). */
export interface FloatingSizeNews {
  size: "S" | "M" | "L" | null;
  urdu: boolean;
}

export interface FloatingSpot {
  display: [number, number, number, number];
  body: { x: number; y: number; width: number; height: number };
  size: "S" | "M" | "L" | null;
}

/** The edge or corner a floating window is resized from, on the screen's sides whatever the language. */
export type ResizeEdge = "n" | "s" | "e" | "w" | "ne" | "nw" | "se" | "sw";

/**
 * A finished recording that is not kept yet. Times are RFC 3339 UTC; `deadlineAt` is when the after-call chip keeps it
 * by itself, null while it waits for Keep or Discard in the Library.
 */
export interface PendingItem {
  id: string;
  sourceApp: string;
  auto: boolean;
  mode: "call" | "voice_note" | "mic_note";
  title: string | null;
  clientId: string | null;
  clientName: string | null;
  startedAt: string;
  endedAt: string;
  durationMs: number;
  firstLine: string | null;
  deadlineAt: string | null;
  /** The language Keep transcribes in; null = automatic (the client's or the console default). */
  language?: TranscriptionLanguage | null;
  /** Who the call was with (a meeting window's title), for "Call with <name>" while it has no title. */
  callerName?: string | null;
  /** Screens kept for this recording on this computer (the after-call card's "3 screens"). */
  screens?: number;
  /** Back in the waiting list because its Delete was still waiting when EchoLedger closed (restored_delete). */
  restoredDelete?: boolean;
  /** Recovered after a restart or a problem: its row says so (it has no first line yet). */
  recovered?: boolean;
  /** Made with another account: the core left its words out, and it can be kept or deleted, nothing else. */
  someoneElses?: boolean;
}

/** A kept recording in the upload queue. */
export interface UploadItem {
  id: string;
  sourceApp: string;
  title: string | null;
  startedAt: string;
  /** How long it is, in ms; of an imported file as its header says, 0 where it doesn't. */
  durationMs: number;
  state: UploadState;
  lastError: string | null;
  attempts: number;
  /** A file brought in with Import or a drop: listed while it uploads; cancelling it loses nothing. */
  imported: boolean;
  /** Its recording on the server once one was made (UX-08: an upload that didn't finish is then in Activity's group). */
  sessionId?: string | null;
  /** Percent sent while `uploading`. */
  progress: number | null;
  /** The account it waits for: it was made while another account was signed in here (since v1.5). */
  heldFor?: string | null;
  /** Made here before anyone's account was known on this server: the claim row can add it to the account signed in. */
  claimable?: boolean;
  /** When the storage was first full for it (STO-C): it waits on this computer since then. */
  storageFullAt?: string | null;
  /** The plan's days the server said when it refused it (the 507's `full_device_days`): how long it waits here. */
  storageFullDays?: number | null;
  /** "in_person" for Record now's recording in the room (REC-02, contract 2.0.0-ag): its row says Recording. */
  recordingMode?: string | null;
  /** The project it goes into: the project's open page lists it while it uploads (PROJECT_LIVE.md). */
  clientId?: string | null;
}

/** The claim row in Waiting for another account: the account its recordings can be added to, whether Keep waiting hid
 * it for this sign-in, the sign-in it is drawn in and the recordings it lists (Add sends both back). None unless a known
 * account of this server is signed in and something waits that it can take. */
export interface ClaimState {
  addTo: string;
  hidden: boolean;
  /** The sign-in the row is drawn in, as the core names it: Add is refused once another is here. */
  account: string;
  /** The uploads the row lists: Add takes these and nothing else. */
  ids: string[];
}

/** What one import did: files queued, already in the queue, of a type that cannot be imported, or unreadable. */
export interface ImportSummary {
  queued: number;
  duplicates: number;
  unsupported: number;
  failed: number;
}

/** What the recording pill shows; sent on every change and once a second while recording. */
/** Where the recording pill opens towards (`overlay::geometry::PillAnchor`): its menu over it when it is low on its
 * display, and its controls growing away from a near side (a pill at the right edge grows to the left). */
export interface PillAnchor {
  up: boolean;
  side: "left" | "centre" | "right";
}

export interface RecordingState {
  active: boolean;
  /** The account's storage while recording (STO-C): "urgent" (almost full) or "full"; none otherwise or Unlimited. */
  storage?: "urgent" | "full" | null;
  /** The recording the pill belongs to; null when nothing records (absent from an older core). */
  recordingId?: string | null;
  paused: boolean;
  elapsedMs: number;
  sourceApp: string | null;
  mode: "call" | "voice_note" | "mic_note" | null;
  captions: boolean;
  levels: [number, number];
  auto: boolean;
  hidden: boolean;
  /** The recording's language chip; null = automatic. */
  language?: TranscriptionLanguage | null;
  /** The recording's microphone is Bluetooth (v1.5): the pill says so when it starts. */
  bluetoothMic: boolean;
  /** Screen moments of the recording (v1.5); null while they are off for it. */
  screens: ScreensPill | null;
  /** "Capture slides automatically" for this meeting's app (MOM-01): on unless turned off for that app. */
  screensAuto?: boolean;
  /** What the system does not let this recording use (since v1.5). */
  missing?: MissingPermission[];
  /** One of its devices is gone, or changed a moment ago (since v1.5). */
  deviceNote?: DeviceNote | null;
  /** Who the call is with, once its meeting window's title says; null until then. */
  callerName?: string | null;
  /** Chosen on the pill's menu: what happens when the call ends (no card then). */
  callChoice?: CallChoice | null;
  /** "Recording this call · Don't record" beside the pill (its first 5 s, "At the start of the call"). */
  startBanner?: boolean;
  /** "Let them know you're recording" (PR-H07): a call records and the Recording reminder is on. */
  consentReminder?: boolean;
  /** A call is taking over from a voice note: nothing records for this moment, and the call comes next in the same pill. */
  switching?: boolean;
  /** A Live Assist session runs and its card is hidden: More offers "Show Live Assist card" (PILL-06). */
  assistCardHidden?: boolean;
  /** A call records, Live Assist is on and no session runs: More offers "Get help on this call". */
  assistHelp?: boolean;
  /** A call records and Live Assist is on for this person: the pill and the captions show their Live Assist button. */
  assistButton?: boolean;
  /** A Live Assist session runs on this computer: the button shows its card (else it starts one on this call). */
  assistRunning?: boolean;
  /** A Live Assist start is under way: both buttons say they are busy, and a click shows the card when it comes. */
  assistStarting?: boolean;
  /** The running session's words of the call wait for the speech engine's busy minute (CA-A9): the tip says "Starting…". */
  assistStreamStarting?: boolean;
  /** What happens when it ends if nothing is chosen on the pill: "After a call", or transcribed for a voice note. */
  defaultChoice?: CallChoice | null;
}

/** Why screen moments are paused (since v1.5): by the person, the recording paused, the meeting window minimised or
 * hidden, no meeting window, an excluded app showing, macOS permission missing, or the project being read. No cap an
 * hour, and the server's limit refuses one screen without pausing the rest (MOM-01b). */
export type ScreenHoldReason = "you" | "recording_paused" | "minimised" | "no_window" | "excluded_app" | "permission" | "starting";

/** The recording pill's Screens chip: on, or paused and why, and how many screens were kept. */
export interface ScreensPill {
  on: boolean;
  reason: ScreenHoldReason | null;
  count: number;
}

/** What Settings → Screen moments says about this computer and the server (`screens_status`). */
export interface ScreensStatus {
  supported: boolean;
  platform: "windows" | "macos" | "other";
  /** No border around what is captured (Windows 11); Windows 10 draws a yellow one. */
  borderless: boolean;
  /** macOS Screen Recording is allowed (always true on Windows). */
  permission: boolean;
  inPlan: boolean;
  onServer: boolean;
}

/** One screen moment of a recording (docs/API.md "Screen moments"); the image links are signed for 30 minutes. */
export interface ScreenMoment {
  id: string;
  /** "Screen 7": the recording's screens in time order from 1. */
  index: number;
  at_ms: number;
  width: number;
  height: number;
  trigger: "change" | "words" | "manual";
  ocr_text: string | null;
  description: string | null;
  image_url: string;
  thumb_url: string;
  created_at?: string;
  /** Since v1.8 P4.2 (docs/API.md 2.0.0-e): its name in the meeting folder, "S07_14-32_orders-page.webp". */
  file_name?: string;
  /** Since v1.8 P4.2: what was said within 15 s of it, a "Speaker: words" line each; null when nothing was. */
  said?: string | null;
}

/** `live_translate_status`: whether Live Translate can run on this computer and plan, and why not. */
export interface LiveTranslateAvailability {
  available: boolean;
  reason: LiveTranslateUnavailable | null;
}

/** `GET /api/help/guides?q=` (2.0.0-d): a section of the user guide. */
export interface HelpGuideHit {
  id: string;
  title: string;
  excerpt: string;
}

/** `GET /api/help/guides/{id}`. */
export interface HelpGuide {
  id: string;
  title: string;
  markdown: string;
}

/** Why Live Translate cannot start here: this system has no capture of one app's sound for it yet (a Mac), or the plan
 * leaves it out. */
export type LiveTranslateUnavailable = "platform" | "plan";

/** What a message to support attaches when the person asks for the device report (`last_device_report`): the last
 * report this computer sent for this account with Send to my admin, and when the server took it; null when none yet. */
export interface LastDeviceReport {
  sentAt: string | null;
}

/** `GET /api/help/whats-new?platform=` (2.0.0-d): one release's notes. */
export interface WhatsNewRelease {
  version: string;
  platform: string;
  released_at: string | null;
  notes: string;
}

/** `GET /api/sessions/{id}/screens`. */
export interface SessionScreens {
  data: ScreenMoment[];
}

/** A screen of a project's Screens tab, with its recording. */
export interface ProjectScreen extends ScreenMoment {
  session_id: string;
  session_title: string | null;
  session_started_at: string | null;
}

/** One page of `GET /api/clients/{id}/screens` (60 a page, newest recording first). */
export interface ProjectScreensPage {
  data: ProjectScreen[];
  next_cursor: string | null;
}

/** Export → Meeting pack: the print page (Save as PDF in the browser) or a ZIP with the pictures. */
export type MeetingPackFormat = "pdf" | "zip";
/** Export ▸ For AI, with screens (since 2.1, AIX-01): a ZIP for agent tools, a PDF for chat apps. */
export type AiExportFormat = "ai_zip" | "ai_pdf";

/** "Transcribing…", "Saved as audio · Transcribe", "Deleted", each with Undo; `until` is when it goes and the choice is
 * applied. `offerAlways`: "Always do this?" [Yes] sets After each call to it (offered once). */
export interface CallDone {
  kind: CallChoice;
  id: string;
  title: string | null;
  callerName: string | null;
  sourceApp: string;
  mode: "call" | "voice_note" | "mic_note";
  durationMs: number;
  until: string;
  offerAlways: AfterEachCall | null;
  /** "Always transcribe calls with Ahmed?" [Yes] (2.0.0-x): the rule Yes makes for this contact or app, offered once;
   * ignored or No, never offered again on any device. Absent from an older core. */
  offerRule?: RuleOffer | null;
}

/** The offer of a rule on a confirmation: a contact by name, or an app (its Source). */
export interface RuleOffer {
  kind: "contact" | "source";
  name?: string;
  sourceApp?: string;
  action: "always_transcribe" | "always_audio";
}

/** "3 calls saved as audio · Review": back-to-back calls, never a stack of cards. Each call keeps what happens to it
 * and its Undo (the newest last); the choices are applied when the card goes (`until`). */
export interface CallGroup {
  count: number;
  until: string;
  calls: CallDone[];
}

/** What the after-call window shows, one at a time: the card (its item's `deadlineAt` is when it saves the audio only),
 * one confirmation, or the grouped card. `hint`: the card's first time ever. */
export interface AfterCallState {
  ask: PendingItem | null;
  hint: boolean;
  /** The rest of a grouped card under a reopened card (Undo on one of its rows), each with its own Undo. */
  held: CallDone[];
  done: CallDone | null;
  group: CallGroup | null;
  /** The small card (interface flag v21_aftercall_card, UX-12): the core sends it only when on. */
  compact?: boolean;
  /** A detected call not recorded ("Not recorded · storage full"): no recording; sent only when there is one. */
  refused?: CallRefused | null;
}

/** A detected call the core refused to record: the storage is full with the safety net off. `until`: when it goes. */
export interface CallRefused {
  reason: "storage_full";
  sourceApp: string;
  until: string;
}

/** A short or silent automatic call kept on this computer for 24 h (Activity's "Skipped 3 short calls"). Times are RFC 3339 UTC. */
export interface SkippedItem {
  id: string;
  sourceApp: string;
  title: string | null;
  callerName: string | null;
  startedAt: string;
  durationMs: number;
  reason: SkipReason;
  /** When it is deleted for good. */
  expiresAt: string;
}

/** The "Record?" chip: an app using the microphone that isn't recorded by itself. Names and a host only, never a page's
 * title or address (lib/micChip.ts words it). */
export interface AskPayload {
  id: string;
  /** The process (bundle id or file name): never shown. */
  name: string;
  /** The app as people know it ("Google Chrome", "Slack"); null when nothing names it. */
  app: string | null;
  /** A web browser: the chip names its tab's site, and the browser under it. */
  browser: boolean;
  /** The browser tab's site by its host ("claude.ai"); null when it can't be told. */
  site: string | null;
  /** A web calling site's product ("Google Meet"); null for any other site. */
  product: string | null;
  /** The `source_app` whose mark the prompt draws ("slack"); null draws a globe or a microphone. */
  mark: string | null;
  /** Whether a rule can be kept for it (Always record, Never for): a site that can be told, or an app of its own. */
  canRule: boolean;
  /** An AI chat or voice site: "Never for" comes first. */
  ai: boolean;
  /** A test or exam page (the assessment group): recording only, never the Assistant. */
  assessment: boolean;
  /** The second look (ca_mic_prompt_v2): at the top right, Record + Assistant, 12 s that count as Not now. */
  v2: boolean;
  /** Whether the Assistant can start with it (Live Assist on). */
  assist: boolean;
  /** A prep armed for now: "Your prep “<title>” is ready", Start with Assistant. */
  prep: { id: string; title: string } | null;
  /** How long it stays when nobody answers. */
  seconds: number;
}

export interface NavigatePayload {
  /** "coach": the assistant's page (the menus' Call Assistant and Practice an Interview…, section "practice"). "project": the page of the
   *  person or project `section`. */
  view: "library" | "record" | "settings" | "coach" | "project";
  pendingId: string | null;
  rename: boolean;
  /** A recording to open (an OS notification was clicked, B18). */
  recordingId?: string | null;
  /** A share, project or request link to open in place (an echoledger://open link, since v1.5). */
  link?: string | null;
  /** A Settings page or setting to open (since v1.8.1: the privacy badge opens "share_privacy.check"). */
  section?: string | null;
}

// ---- Screen-share privacy (since v1.8.1) -------------------------------------------------------------------------------

/** The privacy badge on every floating window: from the last real check. */
export type PrivacyBadge = "private" | "black_box" | "not_checked" | "visible";
export type CheckOutcome = "pass" | "fail" | "error";
/** Why a Share Check ran. */
export type CheckWhy = "asked" | "onboarding" | "first" | "app_update" | "system_update" | "weekly" | "before_call" | "retry";
export type MeetingApp = "zoom" | "teams" | "meet" | "slack" | "whatsapp";

/** How Send to WhatsApp → Text and voice ended (F6): the share took it (`toWhatsApp`: WhatsApp was the target), the
 *  share is open and its end not known (`opened`: nothing is claimed), the person closed the share, or wa.me opened with
 *  the text and the voice saved at `path` (on the clipboard, to paste with `pasteKeys`, when `fileOnClipboard`). */
export type WhatsAppVoiceOutcome =
  | { kind: "shared"; toWhatsApp: boolean }
  | { kind: "opened" }
  | { kind: "cancelled" }
  | { kind: "fallback"; path: string; fileOnClipboard: boolean; textCut: boolean; pasteKeys: string };
/** What the guided test says of a meeting app on this Mac. */
export type MeetingAppState = "hidden" | "visible" | "not_checked" | "share_tab";

export interface CheckMethod {
  method: string;
  result: CheckOutcome;
  /** `permission_missing` | `capture_failed` | `control_missing`. */
  reason: string | null;
}

/** One Share Check run, as the page shows it: the captured screen stays in this object only (never kept). */
export interface ShareCheckView {
  result: CheckOutcome;
  reason: string | null;
  methods: CheckMethod[];
  system: string;
  at: string;
  /** "What others see": the captured screen, scaled down (a data: URL). */
  picture: string | null;
  width: number;
  height: number;
  /** Fractions of the picture: [x, y, w, h]. */
  testArea: [number, number, number, number] | null;
  controlArea: [number, number, number, number] | null;
  /** The app whose window stood in front of the test window at every place the check tried (reason "covered"; a Mac
   *  names it); null otherwise. */
  coveredBy?: string | null;
}

export interface MeetingAppRow {
  app: MeetingApp;
  name: string;
  version: string | null;
  state: MeetingAppState;
  line: string;
  needsTest: boolean;
}

export interface PrivacyLine {
  warning: boolean;
  text: string;
  /** The one button that fixes it: the system's Screen Recording settings (Mac), or setting the flags again (Windows). */
  fix: "open_settings" | "hide_again" | null;
}

export interface LastCheck {
  at: string;
  result: CheckOutcome;
  reason: string | null;
  methods: CheckMethod[];
}

export interface ShareSeen {
  app: MeetingApp | null;
  mode: "screen" | "window" | "tab";
  hid: boolean;
}

/** Until when the main window is hidden from screen shares (v2.0). */
export type HideUntil = { kind: "call_ends" } | { kind: "at"; at_ms: number } | { kind: "until_off" } | { kind: "until_quit" };
export interface MainShareHide {
  until: HideUntil;
  sinceMs: number;
}
/** What the person picks under "Hide from screen shares". */
export type HideFor =
  | { kind: "call_ends" } | { kind: "minutes15" } | { kind: "hour1" } | { kind: "tomorrow" } | { kind: "until_off" } | { kind: "until_quit" }
  | { kind: "custom"; minutes: number };
/** The four windows with their own screen-share toggle (since 2.1, Rust `privacy::share::Pinned`). */
export type PinnedWindow = "main" | "pill" | "captions" | "card";
/** What the system reads back for that window: never only the saved choice. */
export type WindowShareState = "hidden" | "shown" | "black_box" | "could_not_hide" | "not_open";
/** The quiet line under the window (Rust `privacy::share::ShareLine`): green, amber or red, never more than is known. */
export type ShareLineKind = "private" | "not_checked" | "may_show" | "black_box" | "remote_desktop" | "could_not_hide" | "visible";
export interface WindowShareView {
  which: PinnedWindow;
  /** In screen shares now: the person's choice on its toggle, else the default (hidden during calls). */
  shown: boolean;
  /** A call, a recording or Live Assist is on. */
  inCall: boolean;
  /** The person made a choice on its toggle (until the window closes or a call starts or ends); false: its default. */
  chosen: boolean;
  /** The window offers its own toggle (the pill's and the main window's with `ca_privacy_v2`). */
  toggle: boolean;
  /** `ca_privacy_v2` is on: the line at the window's foot and its frame show (CA-A4); off, the windows look as before. */
  v2: boolean;
  state: WindowShareState;
  line: ShareLineKind;
  /** The line's English words (the window says them through t()). */
  lineWords: string;
  badge: string;
  switchLabel: string;
  /** Why it is private when the person didn't choose it there (V23-11): the account's switch, or a screen picture. */
  reason?: "account" | "shield" | null;
  /** The reason's English words ("Set for your account"); the window says them through t(). */
  reasonWords?: string | null;
  /** The account's "Private during calls" as set now (V23-11): the pages' honest lines follow it. */
  accountPrivate?: boolean;
}

/** One of the four windows in screen shares (V23-11): shown (ticked), open (a closed one greyed), its flag held. */
export interface ShareWindowNow { which: PinnedWindow; shown: boolean; open: boolean; held: boolean }
/** The four windows and the line under them ("Unticked windows are private"). */
export interface ShareWindows { windows: ShareWindowNow[]; line: string; /** ca_names: "Assistant card", else "Live Assist card". */ names?: boolean }

export interface PrivacyStatus {
  platform: string;
  badge: PrivacyBadge;
  badgeLabel: string;
  system: string;
  hiding: ShareHiding;
  oldWindows: boolean;
  lines: PrivacyLine[];
  demoSecondsLeft: number | null;
  hiddenByShortcut: boolean;
  hiddenForShare: boolean;
  /** The person opened the main window during a whole-screen share: it says it may be in the screen share. */
  mainInShare: boolean;
  /** The main window is hidden from screen shares (v2.0), and until when ("until 14:30"); null: shown. */
  mainHide?: MainShareHide | null;
  mainHiddenUntil?: string | null;
  /** A call is detected: "Until this call ends" is offered. */
  callDetected?: boolean;
  /** The four windows in screen shares now (their toggles, or the default: hidden during calls). */
  showMain?: boolean;
  showPill?: boolean;
  showCard?: boolean;
  showCaptions?: boolean;
  /** A call, a recording or Live Assist is on. */
  inCall?: boolean;
  /** Which whole-screen share that is, counted in this run: the notice closed in one share shows again in the next. */
  shareNumber: number;
  /** The share's sharing bar is on screen: "Show EchoLedger windows" is not offered (they come back when it ends). */
  barOnScreen: boolean;
  share: ShareSeen | null;
  lastCheck: LastCheck | null;
  checkRunning: boolean;
  checkDue: CheckWhy | null;
  apps: MeetingAppRow[];
  zoomInstalled: boolean;
  permission: boolean;
  /** One of the floating windows is open: "Move to the other display" has something to move. */
  floatingOpen: boolean;
  displays: number;
}

/** What the call window's page (`call`) and the small bar's (`call-bar`: ready, open) may ask the core for. */
export type CallWindowDoes = "ready" | "alive" | "close" | "open" | "enlarge" | "side" | "full" | "on_top" | "not_on_top";
/** How the call window stands, read back from the system (`call_facts`): never what was last clicked. */
export interface CallFacts {
  /** The narrow column beside the meeting. */
  side: boolean;
  onTop: boolean;
  /** The person shows the window and its small bar in screen shares. */
  shown: boolean;
  /** The one line for both windows: of the one of which more must be said. */
  line: ShareLineKind;
  lineWords: string;
  /** Private now, and nothing but a press in the window itself can change that. Missing is no. */
  staysPrivate?: boolean;
}

/** The small bar's words: the recording goes on or is paused, and why the window is not there. */
export interface CallBarNews {
  paused: boolean;
  /** "away": the window is asked for and its page is on its way, the first time or after it was lost. */
  why: "closed" | "failed" | "away";
}

/** "Read only, keep nothing" (read_only/shown.rs `Facts`). No word of the call and nothing about who it is with. */
export interface ReadOnlyFacts {
  /** off: not chosen, or over. before: chosen, and nobody was heard yet. */
  moment: "off" | "before" | "live" | "paused";
  /** The number of this start: "Everybody said yes" is said for one start alone. */
  run: number;
  says: ReadOnlySays | null;
  /** Somebody pressed Record: "Record this call instead?" stands there until it is answered. */
  asks: boolean;
  /** The captions connect again. */
  back: boolean;
  /** The captions that listen now have no translation. */
  untranslated: boolean;
  /** Somebody said no; it can be asked again. */
  refused: boolean;
  /** When the person pressed that everybody said yes (Unix time in ms). */
  yesAt: number | null;
  elapsedMs: number;
  /** It can be chosen: the switch is on for this person. */
  offered: boolean;
}

/** read_only/app.rs `Does`. */
export type ReadOnlyDoes = "look" | "choose" | "yes" | "no" | "ask_again" | "pause" | "go_on" | "end" | "keep_reading" | "stop_and_record";

/** "Everybody said yes" in the call window, as the core keeps it (said_yes/gate.rs): the step while a start waits for it, the
 *  sign while the recording it began runs, or neither. */
export interface CallYes {
  step: {
    kind: "recording" | "read_only";
    answers: { question: "record_and_translate" | "record" | "translate"; yes: boolean }[];
    refused: boolean;
    /** A recording ran and was deleted because of the no. */
    stopped: boolean;
    /** The start after the yes is under way: only "no" counts now. */
    starting: boolean;
    /** Why the start after the yes did not begin, in the core's English words. */
    why: string | null;
  } | null;
  /** `pressedAt`: Unix time in ms. */
  given: { kind: "recording" | "read_only"; pressedAt: number } | null;
}
/** What was pressed there. The last yes starts the call, "no" stops and deletes what runs. */
export type CallYesPress = { yes: "record_and_translate" | "record" | "translate" } | "no" | "again";

/** Events the core emits to the webviews and the payload each one carries (none = `null`). */
export interface EventPayloads {
  /** The call window, the small bar: draw, or draw nothing (the window lets clicks through then). */
  "call:show": boolean;
  "call:bar": CallBarNews;
  /** Asked four times a second while the call window shows; a page that does not answer for a second is loaded again. */
  "call:ask": null;
  /** Whether every finished line of the call can be heard again from now on (`madadHearsOlder`). */
  "madad:older": boolean;
  /** Something in CallFacts may have changed: read them again. */
  "call:changed": null;
  /** Only to the call window: "Read only, keep nothing" stands otherwise now. */
  "read-only:changed": ReadOnlyFacts;
  "call:yes": CallYes;
  "app:status": AppStatus;
  /** Small by default (ui_compact_floating): the captions' or the card's size changed (a shortcut, a dragged corner: null). */
  "floating:size": FloatingSizeNews;
  /** Small by default: the pointer came over the window's body or its tab, or left them (the windows never take focus). */
  "floating:pointer": { inside: boolean };
  "ui:flags": UiFlagsAnswer;
  "assist:message": AssistMessage;
  /** "Capture screen now" kept the screen (the pill's flash); `count`: the recording's screens so far. */
  "screens:captured": { count: number };
  /** A press of Capture screen now came to nothing after all: what the pill says. */
  "screens:missed": { text: string };
  /** The words, or (since v1.6.1) the words and where the notice goes (lib/notice.ts NoticePayload). */
  "app:error": string | { text: string; target?: unknown };
  "app:toast": string | { text: string; target?: unknown };
  "library:updated": number;
  "overlay:visibility": boolean;
  /** The core resizes the captions or the card from this edge (a press it saw itself), or let go (null). */
  "overlay:resize": ResizeEdge | null;
  "settings:changed": Settings;
  /** The person's sidebar (2.0.0-cg, crate::sidebar): another device changed it (its new version), or the flag went off (null). */
  "sidebar:changed": { version: number } | null;
  "recording:state": RecordingState;
  /** A voice note for Get ready's box (V23-22): the microphone's level (0–1) and its seconds so far. */
  "voice_note:level": { level: number; seconds: number };
  /** The voice note reached the plan's longest: the window sends it. */
  "voice_note:full": null;
  /** Check my setup's meters (V23-27): you and them, RMS 0–1, every 100 ms. */
  "assist:setup_level": [number, number];
  "pill:visibility": boolean;
  /** Said on the pill for a moment ("Voice note saved": a call that started during a voice note took its pill). */
  "pill:notice": string;
  /** Where the pill is drawn in its window and which way it opens (the core decides it where it places the window). */
  "pill:anchor": PillAnchor;
  /** Reduce transparency was turned on or off: the pill sends its material's shapes again (PILL-07). */
  "pill:material": null;
  /** Esc was pressed while the pill was open (read by the core: the pill's window never has the keyboard). */
  "pill:escape": null;
  /** The recording's writer stopped by itself: the pill says "Recording stopped · saved 0:12" before it closes. */
  "pill:stopped": { elapsedMs: number };
  /** Stop on a recording that heard nothing: the plain line the pill says as it closes. */
  "pill:nothing": string;
  "pending:changed": PendingItem[];
  "skipped:changed": SkippedItem[];
  /** Another recovered recording reached the server (`recovered_sessions` has it). */
  "recovered:changed": null;
  "aftercall:state": AfterCallState;
  "ask:show": AskPayload;
  /** The "Record?" prompt that is over, by its id: a page that shows another one by then keeps it. */
  "ask:hide": string;
  /** Whether anything holds that prompt now (the pointer over it, its menu, the Automation dialog): the core's. */
  "ask:held": { id: string; held: boolean };
  "uploads:changed": UploadItem[];
  "main:navigate": NavigatePayload;
  "recording:marked": MarkPayload;
  "capture:far_side": FarSidePayload;
  "mac_check:progress": CheckProgress;
  "capture:test_level": [number, number];
  /** `permission`: the one that kept dictation from starting (the box offers its settings), else null. */
  "dictation:state": { active: boolean; sounds: boolean; mode: DictationMode; permission?: PermissionKind | null; shortcut?: string | null };
  "dictation:level": number;
  "lock:changed": LockStatus;
  "activity:updated": number;
  /** The account's call rules kept for this sign-in changed (contract 2.0.0-w); null: none, the flag is off. */
  "call_rules:changed": CallRules | null;
  "signin:done": AppStatus;
  "signin:failed": string;
  /** A link of another browser sign-in (an earlier tab): what to say while this one keeps waiting. */
  "signin:other": string;
  "update:status": UpdateStatus;
  /** A native menu's pick (native_menu.rs): the action id to run. */
  "menu:action": string;
  "ready:changed": ReadyReport;
  "capture:one_sided": OneSided;
  /** A call long enough to tell where both sides were heard (its recording): an earlier "Only your voice" is over. */
  "capture:both_sides": string;
  /** Something about screen-share privacy changed: read `privacy_status` again (since v1.8.1). */
  "privacy:changed": null;
  /** EchoLedger's windows are off the screen (the shortcut or the Mac safety net): draw nothing. */
  "privacy:conceal": boolean;
}

export type AppEvent = keyof EventPayloads;

/** The server's public pages the app opens in the browser (since v1.5). */
/** The server's pages the apps open in the browser (v1.6: the console's admin panel, workspace and profile pages). */
export type ServerPage = "terms" | "privacy" | "account/delete" | "downloads" | "admin" | "app/workspace" | "app/profile" | "app/settings/security/passkeys" | "app/trial" | "admin/settings?tab=email";
/** The person's storage level (contract 2.0.0-al): the server decides it, from its own percents. */
export type StorageLevel = "ok" | "notice" | "warning" | "urgent" | "full";
/** `GET /api/v1/storage` (contract 2.0.0-al, STO-C), as the core keeps it. Sizes in bytes; `total_bytes` null is Unlimited. */
export interface StorageSpace {
  used_bytes: number;
  total_bytes: number | null;
  free_bytes: number | null;
  percent: number | null;
  level: StorageLevel | string;
  hours_left: number | null;
  bytes_per_hour: number;
  breakdown: { audio: number; screens: number; files: number; trash: number };
  plan: { key: string; name: string; storage_bytes: number | null };
  bonus_bytes: number;
  addon_bytes: number;
  addons_allowed: boolean;
  full_device_days: number;
  levels: { notice: number; warning: number; urgent: number; full: number };
  text: string;
  /** The storage add-ons counting now (since 2.0.0-an). */
  addons?: StorageAddon[];
  /** Where Get more storage opens on the website (since 2.0.0-an); opened only on the signed-in server. */
  get_more_url?: string | null;
  /**
   * The person's own Keep recordings for (since 2.0.0-ao): days, null when nothing is deleted; left out by an older
   * server (GET /api/storage's `retention_days` says the days then).
   */
  retention_days?: number | null;
}
/** A running storage add-on (2.0.0-an): its name ("+5 GB"), size, period and when it ends. */
export interface StorageAddon {
  id: number | null;
  name: string | null;
  bytes: number;
  period: string | null;
  starts_at: string | null;
  ends_at: string | null;
}
/** The person's storage add-ons (2.0.0-an): whether the plan takes them, those counting now and those still to start. */
export interface StorageAddons {
  allowed: boolean;
  active: StorageAddon[];
  upcoming: StorageAddon[];
}
/** Recordings waiting on this computer for room in the storage. */
export interface StorageHeld {
  count: number;
  bytes: number;
}
/** `POST /api/v1/storage/free-up`: what to free (`preview` asks without changing anything). */
export interface FreeUpRequest {
  preview: boolean;
  old_audio_days: number | null;
  large_imports: boolean;
  /** Left out: the server's own default size for "large" is used. */
  large_min_mb?: number | null;
  empty_trash: boolean;
}
/** One choice of Free up space: how many, how much, whether the space comes back now, and whether it can be undone. */
export interface FreeUpItem {
  count: number;
  bytes: number;
  frees_now: boolean;
  permanent: boolean;
}
export interface FreeUp {
  preview: boolean;
  items: { old_audio: FreeUpItem; large_imports: FreeUpItem; empty_trash: FreeUpItem };
  total: { count: number; bytes: number };
  storage: StorageSpace | null;
}
/** A recording whose audio Free up space sent to the Trash (contract 2.0.0-al): it doesn't play until it is restored. */
export interface LibraryItem {
  audio_deleted_at?: string | null;
}
/** The core's words for `409 audio_in_trash` and `409 audio_gone` (error.rs: AUDIO_IN_TRASH_TEXT, AUDIO_GONE_TEXT). */
export const AUDIO_IN_TRASH_TEXT = "Audio is in the Trash. The transcript stays.";
export const AUDIO_GONE_TEXT = "This audio was deleted for good. The transcript stays.";
/** The words the core uses while the server holds this computer's work (error.rs: MAINTENANCE_TEXT, UPDATE_REQUIRED_TEXT). */
export const MAINTENANCE_TEXT = "The server is in maintenance for a while. Your recordings wait on this computer and upload when it is back.";
export const UPDATE_REQUIRED_TEXT = "This version of EchoLedger is no longer accepted by the server. Update it: your recordings wait on this computer and upload after the update.";

/** What the pill page draws (PILL-07): "hud" over the Mac's HUD material, or "solid", its own dark surface. */
export type Material = "hud" | "solid";
/** A shape the pill page draws on the material, in its CSS pixels from the viewport's top-left corner. */
export interface MaterialShape { x: number; y: number; width: number; height: number; radius: number }

/** The page's size in CSS pixels, sent with a point the core turns into the window's points (native_menu_popup). */
const pageSize = () => ({ width: window.innerWidth, height: window.innerHeight });

export const api = {
  status: () => invoke<AppStatus>("app_status"),
  // Screen-share privacy (since v1.8.1).
  privacyStatus: () => invoke<PrivacyStatus>("privacy_status"),
  shareCheckRun: (why: CheckWhy | null = null) => invoke<ShareCheckView>("share_check_run", { why }),
  shareCheckDrawn: () => invoke<void>("share_check_drawn"),
  shareCheckCard: (open: boolean) => invoke<void>("share_check_card", { open }),
  shareCheckAnswer: (meetingApp: MeetingApp, visible: boolean) => invoke<PrivacyStatus>("share_check_answer", { meetingApp, visible }),
  privacyShowInShares: (minutes: number) => invoke<void>("privacy_show_in_shares", { minutes }),
  /** "Hide from screen shares" for the main window, until the time chosen (v2.0). */
  privacyMainHide: (choice: HideFor) => invoke<PrivacyStatus>("privacy_main_hide", { choice }),
  /** "Show now": the main window is in screen shares again. */
  privacyMainShow: () => invoke<PrivacyStatus>("privacy_main_show"),
  /** The card's or the captions' real state, read back from the system; the main window names the one it means. */
  privacyWindowShare: (which: PinnedWindow | null = null) => invoke<WindowShareView>("privacy_window_share", { which }),
  /** That window's own switch: shown in screen shares only from its own badge; the main window may only hide it. */
  privacyWindowShareSet: (shown: boolean, which: PinnedWindow | null = null) => invoke<WindowShareView>("privacy_window_share_set", { which, shown }),
  shareNoticeDismiss: () => invoke<void>("share_notice_dismiss"),
  privateCallsNoticeDismiss: () => invoke<void>("private_calls_notice_dismiss"),
  /** The latency probe (development only): word `id` is on screen. */
  captionProbePainted: (id: number) => invoke<void>("caption_probe_painted", { id }),
  privacyConcealed: () => invoke<boolean>("privacy_concealed"),
  privacyHideAll: () => invoke<void>("privacy_hide_all"),
  /** Windows: sets every capture flag again after something else on the computer changed one. */
  privacyHideAgain: () => invoke<void>("privacy_hide_again"),
  /** "Hide EchoLedger windows" (`hidden`) or "Show EchoLedger windows". */
  privacySetHidden: (hidden: boolean) => invoke<void>("privacy_set_hidden", { hidden }),
  privacyOpenCheck: () => invoke<void>("privacy_open_check"),
  /** Settings › Screen-share privacy at the account's switch (a window's "Set for your account · Change"). */
  privacyOpenShareSettings: () => invoke<void>("privacy_open_share_settings"),
  privacyShareWindows: () => invoke<ShareWindows | null>("privacy_share_windows"),
  /** The pill's Show in screen shares › one window: the menu bar's pick, run by the core. */
  pillShareWindow: (which: PinnedWindow) => invoke<void>("pill_share_window", { which }),
  /** CA-A5 (the Live Assist card only): whether this session's card shows the Mac tip, true once per session. */
  privacyShareTipOnce: (session: string) => invoke<boolean>("privacy_share_tip_once", { session }),
  privacyDiagnostics: () => invoke<string>("privacy_diagnostics"),
  /** The floating windows to the display that isn't the main one (so the main one can be shared). */
  privacyMoveToOtherDisplay: () => invoke<void>("privacy_move_to_other_display"),
  windowAppearance: () => invoke<WindowAppearance>("window_appearance"),
  /** Whether the main window draws its own title row (Windows with v21_win_titlebar, wintitle.rs). */
  windowTitlebar: () => invoke<boolean>("window_titlebar"),
  setWindowTheme: (theme: "light" | "dark" | "system") => invoke<void>("set_window_theme", { theme }),
  pair: (serverUrl: string, code: string, deviceName: string) => invoke<AppStatus>("pair_device", { serverUrl, code, deviceName }),
  unpair: () => invoke<AppStatus>("unpair"),
  // Signing in with an account and the account page (since v1.5).
  signInPassword: (serverUrl: string, email: string, password: string, otp: string | null, deviceName: string) =>
    invoke<SignInOutcome>("sign_in_password", { serverUrl, email, password, otp, deviceName }),
  /** Opens the server's sign-in page in the browser; false (and no browser) when the server only pairs. The answer
   * comes back as `signin:done` or `signin:failed` (`signin:other` for an earlier sign-in's link). */
  signInBrowser: (serverUrl: string, deviceName: string) => invoke<boolean>("sign_in_browser", { serverUrl, deviceName }),
  signInBrowserCancel: () => invoke<void>("sign_in_browser_cancel"),
  /** What the sign-in screen offers on this server (Phase 1C); null from an older server (the screen stays as before). */
  authOptions: (serverUrl: string) => invoke<AuthOptions | null>("auth_options", { serverUrl }),
  /** Create account or Forgot password: the server's own page in the browser. */
  openAuthPage: (serverUrl: string, url: string) => invoke<void>("auth_page_open", { serverUrl, url }),
  // Sign-up and sign-in with an email code (since v1.6). A new email's sign-up token stays in the core.
  authStart: (serverUrl: string, email: string) => invoke<AuthStart>("auth_start", { serverUrl, email }),
  sendCode: (serverUrl: string, email: string, purpose: "sign_in" | "sign_up") => invoke<CodeSent>("auth_code_send", { serverUrl, email, purpose }),
  verifyCode: (serverUrl: string, email: string, code: string, otp: string | null, deviceName: string) =>
    invoke<CodeOutcome>("auth_code_verify", { serverUrl, email, code, otp, deviceName }),
  signUp: (name: string, acceptTerms: boolean) => invoke<AppStatus>("auth_sign_up", { name, acceptTerms }),
  // What this person may use, their own key, upgrades (since v1.6); null entitlements from an older server.
  entitlements: () => invoke<Entitlements | null>("entitlements_get"),
  setTranscriptionKey: (key: string) => invoke<TranscriptionKeyState>("transcription_key_set", { key }),
  deleteTranscriptionKey: () => invoke<void>("transcription_key_delete"),
  /** console.groq.com's API keys page in the browser, where the free key is made. */
  openGroqConsole: () => invoke<void>("groq_console_open"),
  requestUpgrade: (plan: string, message: string | null, promoCode: string | null = null) => invoke<UpgradeRequest>("upgrade_request_create", { plan, message, promoCode }),
  checkPromoCode: (code: string, plan: string | null) => invoke<PromoAnswer>("promo_code_check", { code, plan }),
  /** Since 2.0.0-ap: what moving to `plan` would do (none from an older server), and asking for it. */
  planChangePreview: (plan: string) => invoke<PlanChangePreview | null>("plan_change_preview", { plan }),
  requestPlanChange: (plan: string, confirmRetention: boolean) => invoke<PlanChangeAnswer>("plan_change_request", { plan, confirmRetention }),
  cancelPlanChange: () => invoke<PlanCancelAnswer>("plan_change_cancel"),
  latestUpgradeRequest: () => invoke<UpgradeRequest | null>("upgrade_request_latest"),
  // Payment receipts (since v1.7): the core reads, checks and strips each file, and fetches their pictures.
  pickReceipts: () => invoke<string[]>("upgrade_receipt_pick"),
  sendReceiptFile: (id: string, path: string) => invoke<Proof>("upgrade_request_proof", { id, path }),
  sendReceiptData: (id: string, name: string | null, data: string) => invoke<Proof>("upgrade_request_proof_data", { id, name, data }),
  removeReceipt: (id: string, proof: string) => invoke<void>("upgrade_request_proof_delete", { id, proof }),
  receiptFile: (id: string, proof: string, variant: "thumb" | "full") => invoke<ProofFile>("upgrade_request_proof_file", { id, proof, variant }),
  markPaid: (id: string, reference: string | null, payerName: string | null) => invoke<UpgradeRequest>("upgrade_request_paid", { id, reference, payerName }),
  cancelUpgradeRequest: (id: string) => invoke<UpgradeRequest>("upgrade_request_cancel", { id }),
  /** Account → Devices → Rename (since v1.6); the new name. */
  renameDevice: (id: string, name: string) => invoke<string>("device_rename", { id, name }),
  /** null on a server without accounts. */
  account: () => invoke<Account | null>("account_get"),
  /** Every device and console session of the account, this computer too: the answer is the signed-out status. */
  signOutEverywhere: () => invoke<AppStatus>("account_sign_out_everywhere"),
  /** When the account will be deleted (in 7 days). */
  deleteAccount: (password: string | null, otp: string | null) => invoke<string | null>("account_delete", { password, otp }),
  /** One account change of 2.0.0-l, answered whole (lib/account.ts `call`). */
  accountCall: (action: string, body: Record<string, unknown> | null, id: string | null) => invoke<unknown>("account_call", { action, id, body }),
  /**
   * `PUT /api/settings/retention` (2.0.0-am): the days (1–3650, 0 for Never delete, null for the plan's) and/or What to
   * delete. Answered whole as an account action (lib/account.ts `AccountReply`), the `retention` object in its data.
   */
  setRetention: (change: { days?: number | null; scope?: RetentionScope }) => invoke<unknown>("account_call", { action: "retention", id: null, body: change }),
  /** `GET /api/settings/retention/preview` (2.0.0-am): how many recordings, and how much, a choice would move to Trash now. */
  retentionPreview: (days: number, scope: RetentionScope) => invoke<RetentionPreview>("retention_preview", { days, scope }),
  /** Change picture…: the picker, then the upload; null when the person cancels the picker. */
  chooseAvatar: () => invoke<unknown>("account_avatar_choose"),
  /** A person's picture as a data: URL, kept on this computer by its version; null shows the initials. */
  avatarImage: (url: string | null, version: number) => invoke<string | null>("account_avatar_image", { url, version }),
  /** Save the recovery codes as a text file; null when the person cancels. */
  saveRecoveryCodes: (codes: string[], email: string) => invoke<string | null>("account_recovery_codes_save", { codes, email }),
  /** Copy codes: on the clipboard, left out of clipboard history and managers, and taken off it after a minute. */
  copyRecoveryCodes: (codes: string[]) => invoke<void>("account_recovery_codes_copy", { codes }),
  exportStatus: (id: string) => invoke<AccountExport>("account_export_status", { id }),
  openExport: (url: string) => invoke<void>("account_export_open", { url }),
  /** The server's Terms, Privacy, account deletion or downloads page in the browser; `serverUrl` before signing in. */
  openServerPage: (page: ServerPage, serverUrl: string | null = null) => invoke<void>("server_page_open", { page, serverUrl }),
  // Updates (since v1.5): checked every 12 hours and on request; `update:status` follows the check and the download.
  updateStatus: () => invoke<UpdateStatus>("update_status"),
  checkForUpdates: () => invoke<UpdateStatus>("update_check"),
  /** "Restart": installs the ready update and starts the new version. */
  installUpdate: () => invoke<void>("update_install"),
  /** A double click on the title row (UX-20): zoom, minimize or nothing, as the Mac's setting says (lib/titleClick.ts). */
  titleDoubleClick: () => invoke<void>("title_double_click"),
  /** A menu drawn by the system (DES-02: Record's on a Mac) at x, y in the window; a pick comes back as `menu:action`. */
  /** `menu`: a right-click menu's number (UX-22), which each of its picks carries as `~<menu>`. */
  /** `first`: the menu opens with its first item highlighted, so Enter starts it (Record's menu, REC-01). */
  /** `end`: the menu ends at x (its right edge there), right to left, as the page's own menu does. */
  /** x, y are the page's CSS pixels; the page's size goes with them, so the core puts them in the window's points at any
   * zoom and keeps the menu inside the window (native_menu.rs window_point). */
  nativeMenuPopup: (items: NativeMenuItem[], x: number, y: number, menu?: number, first?: boolean, end?: boolean) =>
    invoke<void>("native_menu_popup", { items, x, y, menu: menu ?? null, first: first ?? false, end: end ?? false, page: pageSize() }),
  /**
   * The Mac menu bar (FIX-05, v2/actions/menuBar.ts), drawn by the system; a pick comes back as `menu:action`. Null puts
   * classic's own bar back (the new design's shell turned off).
   */
  /** The Dock icon's number (FIX-11): the page's Activity part; the core adds the calls waiting. */
  dockActivitySet: (count: number) => invoke<void>("dock_activity_set", { count }),
  appMenuSet: (bar: NativeMenuBar | null) => invoke<void>("app_menu_set", { bar }),
  settings: () => invoke<Settings>("get_settings"),
  updateSettings: (patch: SettingsPatch) => invoke<Settings>("update_settings", { patch }),
  setShortcut: (action: ShortcutAction, accelerator: string) => invoke<Settings>("set_shortcut", { action, accelerator }),
  resetShortcuts: () => invoke<Settings>("reset_shortcuts"),
  toggleCaptions: () => invoke<AppStatus>("toggle_captions"),
  // Live Translate (v1.3, lib/translate.ts holds its types).
  translateApps: () => invoke<import("./translate").TranslateApp[]>("translate_apps"),
  translateStatus: () => invoke<import("./translate").TranslateFeed | null>("translate_status"),
  /** Setup & health (both platforms): the diagnostic report as plain text (no secrets, audio or transcripts). */
  diagnosticReport: () => invoke<string>("diagnostic_report"),
  /** Setup & health › Copy the report. */
  diagnosticReportCopy: () => invoke<void>("diagnostic_report_copy"),
  translateStart: (request: import("./translate").TranslateStartRequest) => invoke<string[]>("translate_start", { request }),
  translateStop: () => invoke<void>("translate_stop"),
  translateToggleLock: () => invoke<void>("translate_toggle_lock"),
  /** What the user does in the call window. No answer: what changes comes to `followCall`. */
  madadCommand: (command: CallCommand) => invoke<void>("madad_command", { command }),
  /** Whether every finished line of this call can be heard again now, not only the last ones. `madad:older` says when that changes. */
  madadHearsOlder: () => invoke<boolean>("madad_hears_older"),
  /** "Hear it": makes a proof ready without a sound, asked when its card comes. An old recording is fetched now. */
  madadHearReady: (proof: HearProof) => invoke<HearReady>("madad_hear_ready", { proof }),
  /** The core plays it into the headphones. Answers when it is over: null when it was heard or stopped. */
  madadHear: (proof: HearProof) => invoke<HearCannot | null>("madad_hear", { proof }),
  madadHearStop: () => invoke<void>("madad_hear_stop"),
  /** "Is this a headset?" is answered: kept for this device on this computer. What plays stops. */
  madadHeadset: (device: string, headset: boolean) => invoke<void>("madad_headset", { device, headset }),
  /** Every device that was asked about, with its answer. Null: this app does not play yet, so nobody is asked. */
  madadHeadsets: () => invoke<HeadsetAnswer[] | null>("madad_headsets"),
  /** The saved agreement of a call and its client's page. Null: nothing is saved (yet). */
  madadCard: (call: string) => invoke<SavedCard | null>("madad_card", { call }),
  /** A new address for the client. `press`: one id for each press. */
  madadCardLink: (agreement: string, press: string) => invoke<string>("madad_card_link", { agreement, press }),
  /** No address of this agreement opens from now on. */
  madadCardTakeBack: (agreement: string) => invoke<void>("madad_card_take_back", { agreement }),
  /** Opens WhatsApp or the system's share with the card. `picture`: a PNG in base64. The person picks the chat and presses send there. */
  madadCardShare: ({ picture, day, text }: { picture: string | null; day: string | null; text: string }) =>
    invoke<CardWent>("madad_card_share", { picture, day, text }),
  startRecording: (sourceApp?: string) => invoke<AppStatus>("start_recording", { sourceApp: sourceApp ?? null }),
  stopRecording: () => invoke<AppStatus>("stop_recording"),
  toggleVoiceNote: () => invoke<AppStatus>("toggle_voice_note"),
  toggleMicNote: () => invoke<AppStatus>("toggle_mic_note"),
  /** Record now (Phase 1C): the meeting on screen with both sides, else the people in the room (REC-02); again to stop. */
  recordNow: () => invoke<AppStatus>("record_now"),
  /** "Record this call?" in the status line: the call whose question is over (AppStatus.callOffered), with both sides. */
  recordOffered: () => invoke<AppStatus>("record_offered"),
  /** Record here (a project's page, projects_v2): Record now, the recording filed into the project from its start. */
  recordInto: (clientId: string) => invoke<AppStatus>("record_into", { clientId }),
  // The Ready check (Phase 1C).
  readyCheck: () => invoke<ReadyReport>("ready_check"),
  readyLast: () => invoke<ReadyReport | null>("ready_last"),
  readyFix: (action: ReadyFixAction) => invoke<ReadyReport>("ready_fix", { action }),
  /** "Notify me when ready" (Phase 1C): a notification when this recording's transcript is ready, whatever the switches say. */
  notifyWhenReady: (sessionId: string) => invoke<void>("notify_when_ready", { sessionId }),
  // Notification categories (Phase 1C).
  /** What became of it: it shows now, it waits for the whole-screen share to end, or the system didn't take it. */
  notificationTest: (category: NotificationCategory) => invoke<"sent" | "after_share" | "refused">("notification_test", { category }),
  notificationSend: (category: NotificationCategory, title: string, body: string) => invoke<boolean>("notification_send", { category, title, body }),
  hideCaptions: () => invoke<AppStatus>("hide_captions"),
  /** The caption window's Retry: one more try to connect captions (the recording is never affected). */
  retryCaptions: () => invoke<AppStatus>("retry_captions"),
  /** See plans beside captions refused for the plan: the main window's upgrade sheet at `plan`. */
  seePlans: (plan: string | null) => invoke<void>("see_plans", { plan }),
  micUsers: () => invoke<MicUser[]>("mic_users"),
  /** The last app not recorded since EchoLedger started, and when; null when there was none. */
  micLastNotRecorded: () => invoke<NotRecordedMic | null>("mic_last_not_recorded"),
  /** One recording per file, with one client and language for the batch (null: no client / automatic). */
  importVoiceNotes: (pathsList: string[], clientId: string | null = null, language: TranscriptionLanguage | null = null) =>
    invoke<ImportSummary>("import_voice_notes", { pathsList, clientId, language }),
  /** The Import button's file picker (several files); empty when cancelled. */
  pickImportFiles: () => invoke<string[]>("import_pick"),
  copyLastMinutes: (minutes = 2) => invoke<string>("copy_last_minutes", { minutes }),
  library: () => invoke<LibraryItem[]>("library_list"),
  /** A recording in a window of its own (the row menu's Open in new window); an open one comes to the front. Up to 8 at
   * once: one more is refused with `recording_windows_full`. One kept off the screen (EchoLedger's windows hidden, or a
   * whole-screen share) stays off: `recording_window_away`, its `why` "hidden" or "share". */
  openRecordingWindow: (id: string) => invoke<void>("recording_window_open", { id }),
  /** `quiet`: an open page's check (every 10 s while the window is in front): library:updated only when something changed. */
  refreshLibrary: (quiet = false) => invoke<LibraryItem[]>("library_refresh", { quiet }),
  session: (id: string) => invoke<Record<string, unknown>>("session_detail", { id }),
  transcript: (id: string) => invoke<TranscriptDetail>("transcript_detail", { id }),
  deleteSession: (id: string) => invoke<void>("delete_session", { id }),
  /** `archived` (projects_v2): the archived projects too, each with its `archived_at` (since 2.0.0-ai). */
  clients: (archived = false) => (archived ? invoke<{ data: ClientFolder[] }>("list_clients", { archived: true }) : invoke<{ data: ClientFolder[] }>("list_clients")),
  /** Archive a project with its subprojects, or bring it back (since 2.0.0-ai). */
  archiveClient: (id: string, archived: boolean) => invoke<{ data: ClientFolder }>("client_archive", { id, archived }),
  organiseSession: (id: string, patch: SessionOrganisePatch) => invoke<{ data: LibraryItem }>("session_organise", { id, patch }),
  bulkSessions: (ids: string[], action: BulkAction, clientId: string | null = null, label: string | null = null) =>
    invoke<number>("sessions_bulk", { ids, action, clientId, label }),
  /** One zip file, saved where the person chooses; null when they cancel the save dialog. */
  /** The finished transcripts of the selected recordings in one zip; `view` (roman | english | urdu | arabic) exports each one
   * whose Show as view is ready in it. */
  exportSessions: (ids: string[], format: BulkExportFormat, view?: ExportView) => invoke<string | null>("sessions_export", { ids, format, view }),
  /** Transcribe on an audio-only recording (since v1.8): its transcript starts now. */
  sessionTranscribe: (id: string) => invoke<Record<string, unknown>>("session_transcribe", { id }),
  /** Transcribe selected (1-50): which started, which were skipped and why, and the minutes. Nothing starts when the
   * minutes left can't cover them all (`budget_exceeded`, said in minutes). */
  sessionsTranscribe: (ids: string[]) => invoke<TranscribeStarted>("sessions_transcribe", { ids }),
  /** What Transcribe selected would use and the minutes left this month (null = no limit), before it starts. */
  sessionsTranscribeEstimate: (ids: string[]) => invoke<TranscribeEstimate>("sessions_transcribe_estimate", { ids }),
  /** A new project; `parentId` makes it a subfolder (since v1.5). */
  /** `looks`: the redesigned Projects' icon, colour and line (contract 2.0.0-cd), sent only when given. */
  createClient: (name: string, color: string | null = null, avatar: string | null = null, parentId: string | null = null, looks?: Partial<Pick<ClientFolder, "icon" | "color_token" | "description">>) =>
    looks
      ? invoke<{ data: ClientFolder }>("client_create", { name, color, avatar, parentId, looks })
      : invoke<{ data: ClientFolder }>("client_create", { name, color, avatar, parentId }),
  /** `parent_id` moves a project into another one, null to the top level (since v1.5). */
  updateClient: (id: string, patch: Partial<Pick<ClientFolder, "name" | "color" | "avatar" | "pinned" | "language" | "ai_notes" | "parent_id" | "screens" | "keep_forever" | "icon" | "color_token" | "description" | "link_yes">>) => invoke<{ data: ClientFolder }>("client_update", { id, patch }),
  // Projects, smart folders, filing rules, sharing and links (since v1.5).
  /** Its recordings go to the Inbox and its subfolders up a level. */
  deleteClient: (id: string) => invoke<{ moved_sessions?: number; moved_projects?: number }>("client_delete", { id }),
  libraryViews: (tz: string | null = null) => invoke<LibraryViews>("library_views", { tz }),
  /** The person opened this recording (since v1.3): no longer unread, on every device. */
  markOpened: (id: string) => invoke<void>("session_opened", { id }),
  /** Mark as unread (`DELETE /api/sessions/{id}/opened`, contract 2.0.0-t). */
  markUnopened: (id: string) => invoke<void>("session_unopen", { id }),
  /**
   * Mark as read for many (`POST /api/sessions/opened`, contract 2.0.0-y), one request per 200 ids; null from an older
   * server (mark them one by one then).
   */
  markOpenedMany: (ids: string[]) => invoke<OpenedMany | null>("sessions_opened", { ids }),
  /** Mark as unread for many (`DELETE /api/sessions/opened`, contract 2.0.0-y), as markOpenedMany. */
  markUnopenedMany: (ids: string[]) => invoke<OpenedMany | null>("sessions_unopened", { ids }),
  /** The person's lists in their order (since 2.0.0-m); null on a server without lists. */
  lists: () => invoke<ListItem[] | null>("lists_get"),
  /**
   * "+": a new, empty list; without a colour the server picks the one fewest lists have. `icon` (labels_v2, contract
   * 2.0.0-ce): a name from the shared icon list, null for the dot; sent only when given.
   */
  createList: (name: string, color: string | null = null, icon?: string | null) =>
    icon !== undefined
      ? invoke<ListItem>("list_create", { name, color, icon })
      : invoke<ListItem>("list_create", { name, color }),
  /** Rename (every recording in it with it) and/or recolour; with labels_v2 also its icon (null: its dot). */
  updateList: (key: string, change: { name?: string; color?: string; icon?: string | null }) =>
    "icon" in change
      ? invoke<ListItem>("list_update", { key, name: change.name ?? null, color: change.color ?? null, icon: change.icon ?? "" })
      : invoke<ListItem>("list_update", { key, name: change.name ?? null, color: change.color ?? null }),
  /** The label comes off its recordings (they stay): how many changed and, from a 2.0.0-ce server, until when Undo works. */
  deleteList: (key: string) => invoke<ListDeleted>("list_delete", { key }),
  /** Undo a delete (labels_v2): the label back with its place, and on the recordings that lost it. */
  restoreList: (key: string) => invoke<{ data: ListItem; changed: number }>("list_restore", { key }),
  /** "Add suggested labels" / "Restore default labels" (labels_v2): the whole row, and the keys of those added. */
  addDefaultLists: () => invoke<{ data: ListItem[]; added: string[] }>("lists_defaults"),
  /** Every list's key once, in the new order. */
  orderLists: (keys: string[]) => invoke<ListItem[]>("lists_order", { keys }),
  /** My views (contract 2.0.0-p "Saved views"): null on a server without them. */
  views: () => invoke<{ data: ServerView[]; views_version: number; limit?: number } | null>("views_get"),
  createView: (view: Omit<ServerView, "id" | "position">) => invoke<ViewAnswer<{ data: ServerView; views_version: number }>>("view_create", { view }),
  updateView: (id: string, patch: Partial<Omit<ServerView, "id" | "position">>) => invoke<ViewAnswer<{ data: ServerView; views_version: number }>>("view_update", { id, patch }),
  deleteView: (id: string) => invoke<ViewAnswer<{ id: string; views_version: number }>>("view_delete", { id }),
  orderViews: (ids: string[]) => invoke<ViewAnswer<{ data: ServerView[]; views_version: number }>>("views_order", { ids }),
  /** The saved views' version the last library sync carried (null before one did, or from an older server). */
  viewsVersion: () => invoke<number | null>("library_views_version"),
  libraryFolder: (folder: SmartFolder) => invoke<LibraryItem[]>("library_folder", { folder }),
  /** null: the server has no filing rules yet. */
  clientRules: (id: string) => invoke<{ data: FilingRule[] } | null>("client_rules", { id }),
  addClientRule: (id: string, kind: RuleKind, value: string) => invoke<{ data: FilingRule }>("client_rule_add", { id, kind, value }),
  deleteClientRule: (id: string, rule: string) => invoke<void>("client_rule_delete", { id, rule }),
  /** A share link for a recording or a project; its `url` is shown once. */
  createShareLink: (kind: "session" | "project", id: string, options: ShareOptions) => invoke<ShareLink>("share_link_create", { kind, id, options }),
  /** The links of a recording or a project; null on a server older than v1.5 (then `listShares` and `createShare`). */
  sharesOf: (sessionId: string | null, clientId: string | null = null) => invoke<{ data: ShareLink[] } | null>("shares_of", { sessionId, clientId }),
  /** Who can open one of the person's projects, the projects it sits in counted; null on a server before 2.0.0-bp (then
   * `sharesOf` and `sentOf`). */
  projectMembers: (clientId: string) => invoke<ProjectMembers | null>("project_members", { clientId }),
  /** How many people it was sent to. */
  sentOf: (sessionId: string | null, clientId: string | null = null) => invoke<{ data: SentItem[] } | null>("sent_of", { sessionId, clientId }),
  stopSharing: (id: string) => invoke<void>("stop_sharing", { id }),
  sendToTeammate: (kind: "session" | "project", id: string, to: string[], note: string | null = null) => invoke<number>("send_to_teammate", { kind, id, to, note }),
  /** null: the server has no Shared with me yet. */
  sharedWithMe: () => invoke<{ data: SharedItem[] } | null>("shared_with_me"),
  /** `left_out` (since 2.0.0-dl): recordings of a project that are not in the copy, for they have no transcript yet. */
  saveShared: (id: string) => invoke<{ session_id?: string; client_id?: string; left_out?: number }>("shared_save", { id }),
  removeShared: (id: string) => invoke<void>("shared_remove", { id }),
  createRequestLink: (options: RequestLinkOptions) => invoke<{ data: RequestLink }>("request_link_create", { options }),
  /** null: the server has no request links yet. */
  requestLinks: () => invoke<{ data: RequestLink[] } | null>("request_links"),
  revokeRequestLink: (id: string) => invoke<void>("request_link_revoke", { id }),
  /** A page of submissions: a project's, "none" (the Library's Submissions) or all; null without them (the flag off). */
  requestSubmissions: (clientId: string | null, cursor: string | null = null, requestLinkId: string | null = null) =>
    invoke<{ data: RequestSubmission[]; next_cursor: string | null } | null>("request_submissions", { clientId, requestLinkId, cursor }),
  /** One submission by itself, its message always whole (the list cuts a very long one: `message_cut`). */
  requestSubmission: (id: string) => invoke<{ data: RequestSubmission }>("request_submission", { id }),
  /** The whole submission, or only `partIds`, into a project (null: back to the submission; a recording to the Inbox). */
  moveRequestSubmission: (id: string, clientId: string | null, partIds: string[] = []) => invoke<{ data: RequestSubmission }>("request_submission_move", { id, clientId, partIds }),
  removeSubmissionPart: (id: string, part: string) => invoke<{ data: RequestSubmission }>("request_submission_part_remove", { id, part }),
  restoreSubmissionPart: (id: string, part: string) => invoke<{ data: RequestSubmission }>("request_submission_part_restore", { id, part }),
  deleteRequestSubmission: (id: string) => invoke<void>("request_submission_delete", { id }),
  /** A link in a request message, in the browser or the mail app: only http, https and mailto (the core checks). */
  openMessageLink: (url: string) => invoke<void>("message_link_open", { url }),
  /** Download all: the ZIP saved where the person chooses; the path, or null when they cancel. */
  saveSubmissionZip: (id: string) => invoke<string | null>("request_submission_zip", { id }),
  /** Changes a request link's message settings (2.0.0-cc): only those given; the answer is the link. */
  updateRequestLink: (id: string, settings: RequestLinkSettings) => invoke<{ data: RequestLink }>("request_link_update", { id, settings }),
  /** null: the app cannot open it in place; `openLink` opens its page in the browser. */
  resolveLink: (url: string) => invoke<ResolvedLink | null>("links_resolve", { url }),
  openLink: (url: string) => invoke<void>("link_open", { url }),
  // Client workspaces (since v1.4): brief, memory, files, Ask, Copy for AI and call notes.
  clientWorkspace: (id: string) => invoke<{ data: ClientWorkspace }>("client_workspace", { id }),
  saveClientBrief: (id: string, sections: BriefSections) => invoke<{ data: ClientBrief }>("client_brief_save", { id, sections }),
  refreshClientBrief: (id: string) => invoke<{ data: ClientBrief }>("client_brief_refresh", { id }),
  addClientMemory: (id: string, kind: MemoryKind, text: string, happenedOn: string | null = null) =>
    invoke<{ data: MemoryLine }>("client_memory_add", { id, kind, text, happenedOn }),
  updateClientMemory: (id: string, item: string, patch: { text?: string; pinned?: boolean }) => invoke<{ data: MemoryLine }>("client_memory_update", { id, item, patch }),
  deleteClientMemory: (id: string, item: string) => invoke<void>("client_memory_delete", { id, item }),
  /** "Send a summary" beside one call in People & projects (md_page): its page opens in the browser. Nothing is sent by this. */
  personCallPage: (call: string, lang: string) => invoke<void>("person_call_page", { call, lang }),
  /** People & projects (md_people): the server's answers as they came (docs/MADAD_API.md); v2/people/answers.ts reads them. */
  peopleList: () => invoke<unknown>("people_list"),
  person: (id: string) => invoke<unknown>("person_get", { id }),
  personLabel: (id: string, kind: string | null) => invoke<unknown>("person_label", { id, kind }),
  personSpeak: (id: string) => invoke<unknown>("person_speak", { id }),
  /** `her`, `him`, or null: not said. */
  setPersonSpeak: (id: string, name: string, form: string | null) => invoke<unknown>("person_speak_set", { id, name, form }),
  personWhere: (id: string) => invoke<unknown>("person_where", { id }),
  setPersonWhere: (id: string, country: string | null, city: string | null) => invoke<unknown>("person_where_set", { id, country, city }),
  personRules: (id: string) => invoke<unknown>("person_rules", { id }),
  readPersonRule: (id: string, text: string) => invoke<unknown>("person_rule_read", { id, text }),
  savePersonRule: (id: string, rule: string | null, fields: Record<string, string>) => invoke<unknown>("person_rule_save", { id, rule, fields }),
  deletePersonRule: (id: string, rule: string) => invoke<unknown>("person_rule_delete", { id, rule }),
  /** What a call would show if they said this: a card, or that it stays quiet. */
  trySentence: (id: string, text: string) => invoke<unknown>("person_try", { id, text }),
  /** Whether that was good: `check` is the number of the check that spoke, 0 when none did. No word goes with it. */
  rateTry: (id: string, check: number, good: boolean) => invoke<unknown>("person_try_rate", { id, check, good }),
  /** One more text to learn from, read as a document is. */
  addPersonText: (id: string, text: string) => invoke<unknown>("person_text_add", { id, text }),
  /** One page of a paper of theirs as a picture (`data:image/png`), kept nowhere. */
  personPagePicture: (id: string, file: string, page: number) => invoke<string>("person_page_picture", { id, file, page }),
  oldCalls: (id: string) => invoke<unknown>("old_calls", { id }),
  readOldCalls: (id: string, calls: number, usd: number) => invoke<unknown>("old_calls_read", { id, calls, usd }),
  stopOldCalls: (id: string) => invoke<unknown>("old_calls_stop", { id }),
  /** `voice` null: not sure. `usd`: what stood beside the question. */
  myVoice: (id: string, recording: string, voice: string | null, usd: number) => invoke<unknown>("old_calls_voice", { id, recording, voice, usd }),
  answerFact: (fact: string, answer: "right" | "fix" | "not_important", text: string | null) => invoke<unknown>("fact_answer", { fact, answer, text }),
  answerTopic: (topic: string, fact: string | null) => invoke<unknown>("topic_answer", { topic, fact }),
  /** The native picker for PDF, Word, Excel, text and Markdown files and photos; empty when cancelled. */
  pickClientFiles: () => invoke<string[]>("client_files_pick"),
  uploadClientFile: (id: string, path: string) => invoke<{ data: ClientFile }>("client_file_upload", { id, path }),
  addClientInstructions: (id: string, text: string, name: string | null = null) => invoke<{ data: ClientFile }>("client_instructions_add", { id, name, text }),
  deleteClientFile: (id: string, file: string) => invoke<void>("client_file_delete", { id, file }),
  askClient: (id: string, question: string, language: AnswerLanguage = "en") => invoke<{ data: ClientAnswer }>("client_ask", { id, question, language }),
  /** Thumbs up or down, or "Report this answer", on an AI answer (POST /api/v1/ai-feedback); the server's id back. */
  aiFeedback: (feedback: AiFeedback) => invoke<{ id: string }>("ai_feedback", {
    surface: feedback.surface, rating: feedback.rating ?? null, reason: feedback.reason ?? null, note: feedback.note ?? null,
    answerExcerpt: feedback.answerExcerpt ?? null,
  }),
  /** "Copy for AI": the brief, memory and recent call notes as one text. */
  clientBundle: (id: string, notes: number | null = null) => invoke<string>("client_bundle", { id, notes }),
  /** The call notes of a recording, or null when none were written. */
  sessionNotes: (id: string) => invoke<{ data: CallNotes } | null>("session_notes", { id }),
  writeSessionNotes: (id: string, language: AnswerLanguage | null = null) => invoke<{ data: CallNotes }>("session_notes_write", { id, language }),
  /**
   * "Always write `from` as `to`" (for the client, or every recording when null). `remembered` comes while md_people is on:
   * the name is also among the person's own words, or those are full; null: it is no name.
   */
  addReplacement: (from: string, to: string, clientId: string | null) => invoke<{ replacements: unknown[]; remembered?: "listed" | "full" | null }>("vocabulary_replace_add", { from, to, clientId }),
  /** Accepts or dismisses a suggested fix; the answer is the transcript. */
  decideSuggestion: (id: string, suggestion: number, accept: boolean) => invoke<TranscriptDetail>("transcript_suggestion", { id, suggestion, accept }),
  /** The window's interactive parts in physical pixels, and the device pixel ratio they were measured at (the core
   * keeps them at the window's current scale, so a move to a monitor with another scale never leaves them stale). */
  setHitRegions: (regions: RectPx[], scale = 1) => invoke<void>("overlay_set_hit_regions", { regions, scale }),
  /** A press on the captions' header or the Live Assist card's bar: the core starts the system's drag while the press
   * is held; dropped, the window stays there and that place is kept. */
  overlayDrag: () => invoke<void>("overlay_drag"),
  /** A press on an edge or a corner of the captions or the card: the core resizes the window while the press is held. */
  overlayResize: (edge: ResizeEdge) => invoke<void>("overlay_resize", { edge }),
  /** Card v2's window follows its card: how tall the card needs to be (CSS px, of a view `view` tall), in `session`'s
   *  call or none (overlay/follow.rs). */
  assistCardFit: (needed: number, menu: number | null, view: number, session: string | null, screenAnswer: boolean) =>
    invoke<void>("assist_card_fit", { needed, menu, view, session, screenAnswer }),
  /** "Reset position": the captions or the card go back to their own place and size, the dictation capsule beside the pill. */
  resetOverlayPlace: () => invoke<void>("overlay_reset_place"),
  /** Small by default (ui_compact_floating): the window that asks at S, M or L in its language now (Urdu captions are
   *  taller at S and M), grown from its nearest corner and kept for its display; refused for a window that isn't
   *  (overlay/floating.rs). The page also hears the size as `floating:size`. */
  floatingSize: (size: "S" | "M" | "L", urdu: boolean) => invoke<FloatingSizeNews>("floating_size", { size, urdu }),
  /** Its size (null: a dragged size) and language; `urdu`, the page's language now, gives an S, M or L its height first. */
  floatingState: (urdu?: boolean) => invoke<FloatingSizeNews>("floating_state", { urdu }),
  /** Where the page draws the window's toolbar tab (CSS px in the window; no size: none), for `floating:pointer`. */
  floatingTabRect: (x: number, y: number, w: number, h: number) => invoke<void>("floating_tab_rect", { x, y, w, h }),
  pauseRecording: () => invoke<AppStatus>("pause_recording"),
  resumeRecording: () => invoke<AppStatus>("resume_recording"),
  cancelRecording: () => invoke<AppStatus>("cancel_recording"),
  setPillHidden: (hidden: boolean) => invoke<AppStatus>("set_pill_hidden", { hidden }),
  pillMoved: () => invoke<void>("pill_moved"),
  /** A press on the pill's body moved 4 px: the core starts the system's drag while the press is held, and glides the
   * dropped pill onto a near edge and keeps its place for that display. */
  pillDrag: () => invoke<void>("pill_drag"),
  recordingState: () => invoke<RecordingState>("recording_state"),
  /** The pill's watchdog: the recording as it stands; the core closes the pill when nothing records. */
  pillCheck: () => invoke<RecordingState>("pill_check"),
  pendingList: () => invoke<PendingItem[]>("pending_list"),
  pendingKeep: (id: string) => invoke<void>("pending_keep", { id }),
  /** The waiting list's Delete / Delete all: gone from the list now, the files only after "Deleted · Undo" (8 s). */
  pendingDelete: (ids: string[]) => invoke<number>("pending_delete", { ids }),
  /** Undo on the waiting list's "Deleted · Undo": the recordings are back in the list. */
  pendingDeleteUndo: (ids: string[]) => invoke<number>("pending_delete_undo", { ids }),
  /** "Save audio": kept and uploaded as audio only, not transcribed (contract 1.8.0-e); it lands in "Not transcribed". */
  pendingKeepAudio: (id: string) => invoke<void>("pending_keep_audio", { id }),
  pendingDiscard: (id: string) => invoke<void>("pending_discard", { id }),
  pendingRename: (id: string, title: string) => invoke<PendingItem>("pending_rename", { id, title }),
  pendingAssignClient: (id: string, clientId: string | null) => invoke<PendingItem>("pending_assign_client", { id, clientId }),
  pendingSetLanguage: (id: string, language: TranscriptionLanguage | null) => invoke<PendingItem>("pending_set_language", { id, language }),
  /** "Re-transcribe as <language>": the current transcript stays until the new one is ready (since v1.2). */
  retranscribe: (id: string, language: TranscriptionLanguage | null) => invoke<unknown>("session_retranscribe", { id, language }),
  /** Improve a transcript (contract 2.0.0-ab, RTX-01): `language` null is the recording's own, "auto" Auto, else the
   * language picked; `speakers` null is Auto, else 2 or 3 ("3 or more"). One job per recording: a second press gets it. */
  improve: (id: string, language: string | null, speakers: 2 | 3 | null) => invoke<{ job: ImproveJob }>("session_improve", { id, language, speakers }),
  /** The recording's Improve: the one waiting or running, else the newest, else null (read every 3 s while one runs),
   * with what the sheet offers (2.0.0-ac: estimate_minutes, speakers_supported). */
  improveJob: (id: string) => invoke<ImproveAnswer>("session_improve_job", { id }),
  /** Stops the Improve; the transcript stays as it was. */
  cancelImprove: (id: string) => invoke<{ job: ImproveJob }>("session_improve_cancel", { id }),
  /** ⋯ › Versions: the transcript first, then the earlier versions (kept 30 days after an Improve replaced them). */
  transcriptVersions: (id: string) => invoke<{ versions: TranscriptVersion[] }>("session_versions", { id }),
  /** "Use this version": an earlier version becomes the transcript again. */
  useTranscriptVersion: (id: string, transcriptId: string) => invoke<{ versions: TranscriptVersion[] }>("session_use_version", { id, transcriptId }),
  /** The pill's language chip: live captions reconnect in it; the recording keeps running. */
  setRecordingLanguage: (language: TranscriptionLanguage | null) => invoke<void>("set_recording_language", { language }),
  /** Opens a waiting recording in the main window (from the chip: with its title open); its chip stops counting. */
  pendingOpen: (id: string, rename: boolean) => invoke<void>("pending_open", { id, rename }),
  /** What the after-call window shows now (the card, a confirmation or the grouped card). */
  afterCallState: () => invoke<AfterCallState>("after_call_state"),
  /** The card's answer: Transcribe, Save audio only (its ×, Esc or a swipe) or Delete; applied after its 8 s Undo. */
  callCardAnswer: (id: string, choice: CallChoice) => invoke<void>("call_card_answer", { id, choice }),
  /** Undo on a confirmation: the call is back on its card. */
  callUndo: (id: string) => invoke<void>("call_undo", { id }),
  /** The mouse over the small after-call card (`over`) or off it: its 8 s stop while it is over it (UX-12). */
  callCardHover: (id: string, over: boolean) => invoke<void>("call_card_hover", { id, over }),
  /** The mouse over the Undo confirmation or the grouped card (`over`) or off it: its time held, then counting on. */
  callUndoHover: (over: boolean) => invoke<void>("call_undo_hover", { over }),
  /** The small after-call card drew `needed` CSS px in a view `view` tall (Urdu, a larger text size): its window grows
   * to hold it (UX-12). */
  callCardFit: (needed: number, view: number) => invoke<void>("call_card_fit", { needed, view }),
  /** Transcribe on "Saved as audio". */
  callDoneTranscribe: (id: string) => invoke<void>("call_done_transcribe", { id }),
  /** "Always do this?" › Yes. */
  callAlways: (id: string, value: AfterEachCall) => invoke<void>("call_always", { id, value }),
  /** The grouped card: Review (opens the Library) or its ×. */
  callGroupClose: (review: boolean) => invoke<void>("call_group_close", { review }),
  /** The pill's menu or the start banner opened or closed: its window grows for it and gives the screen back after. */
  /** The pill's Hide from screen shares ›: the main window hidden for one of the menus' times; null: Stop hiding. */
  pillHideFromShares: (choice: HideFor | null) => invoke<void>("pill_hide_from_shares", { choice }),
  pillExpanded: (expanded: boolean, warning = false) => invoke<PillAnchor | null>("pill_expanded", { expanded, warning }),
  /** The pill's controls show or hide, however they opened: the core reads Esc only while they show. */
  pillControls: (open: boolean) => invoke<void>("pill_controls", { open }),
  /** Where the pill opens towards (asked when the pointer comes onto it, before it opens). */
  pillAnchor: () => invoke<PillAnchor | null>("pill_anchor"),
  /** The shapes the pill page draws on the HUD material (PILL-07): "hud" when the Mac material is under them, else "solid". */
  pillMaterial: (shapes: MaterialShape[], viewport: [number, number]) => invoke<Material>("pill_material", { shapes, viewport }),
  /** The pill's menu during a call: Transcribe this call, Save audio only, or Stop and delete. */
  callChoice: (choice: CallChoice) => invoke<AppStatus>("call_choice", { choice }),
  /** Undo on the Saved toast: the recording goes (to Trash once it is uploaded). */
  savedUndo: (id: string) => invoke<void>("saved_undo", { id }),
  /** Delete on the after-call card (older windows): the files stay until its Undo time is over. */
  afterCallDiscard: (id: string) => invoke<void>("after_call_discard", { id }),
  /** Undo on "Deleted": the call is back on its card. */
  afterCallDiscardUndo: (id: string) => invoke<void>("after_call_discard_undo", { id }),
  /** Short or silent automatic calls skipped in the last 24 h, newest first. */
  skippedList: () => invoke<SkippedItem[]>("skipped_list"),
  /** The server sessions of recordings recovered after a restart (their "Recovered" chip). */
  recoveredSessions: () => invoke<string[]>("recovered_sessions"),
  /** Keeps a skipped call like any other (it uploads and is transcribed). */
  skippedRestore: (id: string) => invoke<void>("skipped_restore", { id }),
  uploadList: () => invoke<UploadItem[]>("upload_list"),
  uploadRetry: (id: string) => invoke<void>("upload_retry", { id }),
  uploadDiscard: (id: string) => invoke<void>("upload_discard", { id }),
  /** The claim row's state (null: no row). */
  uploadClaimState: () => invoke<ClaimState | null>("upload_claim_state"),
  /** Add to <account>: the recordings the row listed become the account's and upload with it, only in the sign-in the
   * row was drawn in (`account`, `ids`: as uploadClaimState gave them). How many it added. */
  uploadClaim: (account: string, ids: string[]) => invoke<number>("upload_claim", { account, ids }),
  /** Keep waiting: the claim row is hidden until the next sign-in. */
  uploadClaimKeepWaiting: () => invoke<void>("upload_claim_keep_waiting"),
  askAnswer: (id: string, answer: AskAnswer) => invoke<void>("ask_answer", { id, answer }),
  /** The pointer over the "Record?" chip or its menu (`over`), or gone from it: the chip stays while it is there. */
  askHold: (id: string, over: boolean) => invoke<void>("ask_hold", { id, over }),
  /** Undo on "… won't be asked about again": the rules as they were before Never for …. */
  askUndo: (id: string) => invoke<void>("ask_undo", { id }),
  markMoment: (tag: string | null = null, note: string | null = null) => invoke<MarkPayload>("mark_moment", { tag, note }),
  tagLastMark: (tag: string | null, note: string | null = null) => invoke<void>("tag_last_mark", { tag, note }),
  undoMark: () => invoke<void>("undo_mark"),
  markerTags: () => invoke<string[]>("marker_tags"),
  /** How unsure words appear in copied text (since v1.3). */
  unsureMarkers: () => invoke<import("./format").UnsureMarkers>("unsure_markers"),
  inputDevices: () => invoke<InputDevice[]>("input_devices"),
  testCapture: (seconds?: number) => invoke<TestResult>("test_capture", { seconds: seconds ?? null }),
  permissionsStatus: () => invoke<PermissionsStatus>("permissions_status"),
  openPrivacySettings: (kind: SettingsPane) => invoke<void>("open_privacy_settings", { kind }),
  /** "Try again" on "The other side isn't being recorded": opens the call's system side again; false when only quitting
   * and reopening EchoLedger would. */
  captureRetrySystem: () => invoke<boolean>("capture_retry_system"),
  permissionRequest: (kind: PermissionKind) => invoke<PermissionsStatus>("permission_request", { kind }),
  /** "Quit & reopen": Screen Recording allowed while EchoLedger ran works once it opens again (refused while recording). */
  quitAndReopen: () => invoke<void>("quit_and_reopen"),
  /** Windows' menu's Quit (PARITY 46): the tray's Quit, asked first while recording, the recording kept. */
  appQuit: () => invoke<void>("app_quit"),
  /** The interface flags from the last config read, no request (contract 2.0.0-a); desktop/src/v2/flags.ts reads them. */
  uiFlags: () => invoke<UiFlagsAnswer>("ui_flags"),
  /** How many hours a deleted recording can be restored (contract 2.0.0-b; the server's `trash.keep_hours`). */
  trashKeepHours: () => invoke<number>("trash_keep_hours"),
  /** "Switch back to classic" (`PUT /api/account/ui`): the server's new flags. */
  uiClassicSet: (classic: boolean) => invoke<UiFlagsAnswer>("ui_classic_set", { classic }),
  /** The design switch (contract 2.0.0-g): "v2" is Try the new design, "classic" is Switch back to classic, null the
   * default. The answer has the same shape as `ui_flags`, with `ui_design`. */
  uiDesignSet: (design: "v2" | "classic" | null) => invoke<UiFlagsAnswer>("ui_design_set", { design }),
  /** Help (docs/API.md 2.0.0-d, v1.8 P6.4): the user guide's sections, those matching `q` best first (at most 20). */
  helpGuides: (q: string | null = null) => invoke<{ data: HelpGuideHit[] }>("help_guides", { q }),
  /** One section of the guide, as Markdown. */
  helpGuide: (id: string) => invoke<HelpGuide>("help_guide", { id }),
  /** This platform's last releases with notes, newest first (the core names the platform: windows or mac). */
  helpWhatsNew: () => invoke<{ data: WhatsNewRelease[] }>("help_whats_new"),
  /** Whether Live Translate can run here: `platform` = not on this system yet (the Mac), `plan` = not in the plan. */
  liveTranslateStatus: () => invoke<LiveTranslateAvailability>("live_translate_status"),
  /** The device report a message to support would attach: when this computer last sent one, or null (never checks or sends). */
  lastDeviceReport: () => invoke<LastDeviceReport>("last_device_report"),
  /** Contact support (5 an hour): the device's last report goes with it only when `includeDeviceReport`. */
  supportSend: (subject: string, message: string, includeDeviceReport: boolean) =>
    invoke<void>("support_send", { subject, message, includeDeviceReport }),
  /** Send feedback (POST /api/v1/feedback, with this app's version): the server's id back. Too many at once rejects with
   * `{ code: "too_many_attempts", retry_after }`, no connection with `{ code: "offline" }`. */
  appFeedback: (message: string, kind: FeedbackKind) => invoke<{ id: string }>("app_feedback", { message, kind }),
  /** The support contact from the last config read (`config.support`), no request; null without a WhatsApp link. */
  supportContact: () => invoke<SupportContact | null>("support_contact"),
  /** WhatsApp support: the config's own WhatsApp link in the browser (the window passes no address). */
  supportWhatsappOpen: () => invoke<void>("support_whatsapp_open"),
  /** Live Assist (API_ASSIST.md 1.10.2): the person's preps; with no status, what is coming up. */
  assistPrepsList: (status: AssistPrepStatus | null = null) => invoke<AssistPrep[]>("assist_preps_list", { status }),
  assistPrepSave: (prep: AssistPrepDraft) => invoke<AssistPrep>("assist_prep_save", { prep }),
  assistPrepDelete: (id: string) => invoke<void>("assist_prep_delete", { id }),
  assistPrepDocumentsAdd: (id: string, fileIds: string[]) => invoke<AssistPrep>("assist_prep_documents_add", { id, fileIds }),
  assistPrepDocumentRemove: (id: string, fileId: string) => invoke<AssistPrep>("assist_prep_document_remove", { id, fileId }),
  /** Get ready (V23-22): a prep with its bubbles, Get ready's result and the plan's limits. */
  assistPrepGet: (prepId: string) => invoke<AssistPrepV2>("assist_prep_get", { prepId }),
  assistPrepAddText: (prepId: string, section: PrepSection, text: string) => invoke<PrepItem>("assist_prep_add_text", { prepId, section, text }),
  /** A picked or dropped file, refused before it is read when over the plan's size for its type. */
  assistPrepAddFile: (prepId: string, section: PrepSection, path: string, sizes: PrepSizes | null = null) => invoke<PrepItem>("assist_prep_add_file", { prepId, section, path, sizes }),
  /** A pasted picture as base64. */
  assistPrepAddData: (prepId: string, section: PrepSection, name: string, data: string, sizes: PrepSizes | null = null) =>
    invoke<PrepItem>("assist_prep_add_data", { prepId, section, name, data, sizes }),
  assistPrepAddSaved: (prepId: string, section: PrepSection, libraryFileId: string) => invoke<PrepItem>("assist_prep_add_saved", { prepId, section, libraryFileId }),
  /** A bubble's ⋯: Edit (its words), Move (its box) or its place. */
  assistPrepItemChange: (prepId: string, item: string, change: { text?: string; section?: PrepSection; position?: number }) =>
    invoke<PrepItem>("assist_prep_item_change", { prepId, item, text: change.text ?? null, section: change.section ?? null, position: change.position ?? null }),
  assistPrepItemDelete: (prepId: string, item: string) => invoke<void>("assist_prep_item_delete", { prepId, item }),
  /** Get ready at a tier within the plan (the server's default without one). */
  assistPrepPrepare: (prepId: string, tier: string | null = null) => invoke<AssistPrepV2>("assist_prep_prepare", { prepId, tier }),
  /** "Something wrong? Tell me", and the quick questions' answers. */
  assistPrepCorrect: (prepId: string, text: string) => invoke<AssistPrepV2>("assist_prep_correct", { prepId, text }),
  /** A prepared answer in the person's own words (`n` from 0). */
  assistPrepOwnAnswer: (prepId: string, n: number, text: string) => invoke<AssistPrepV2>("assist_prep_own_answer", { prepId, n, text }),
  assistPrepSetFields: (prepId: string, fields: { myName?: string; useProject?: boolean; keep?: boolean }) =>
    invoke<AssistPrepV2>("assist_prep_set_fields", { prepId, myName: fields.myName ?? null, useProject: fields.useProject ?? null, keep: fields.keep ?? null }),
  /** The composer's 📎: the paths chosen, none when cancelled. */
  assistPrepPickFiles: () => invoke<string[]>("assist_prep_pick_files"),
  assistLibraryList: () => invoke<LibraryFile[]>("assist_library_list"),
  assistLibrarySave: (path: string, sizes: PrepSizes | null = null) => invoke<LibraryFile>("assist_library_save", { path, sizes }),
  assistLibraryDelete: (id: string) => invoke<void>("assist_library_delete", { id }),
  /** The answer language chosen under the boxes (`english` | `roman_urdu` | `urdu` | `arabic`); none: English. */
  assistAnswerLanguage: (prepId: string) => invoke<string | null>("assist_answer_language", { prepId }),
  assistAnswerLanguageSet: (prepId: string, language: string | null) => invoke<string | null>("assist_answer_language_set", { prepId, language }),
  /** A voice note for a box: the microphone until Send or Cancel (`voice_note:level`, `voice_note:full`). */
  voiceNoteStart: (longestSecs: number | null = null) => invoke<void>("voice_note_start", { longestSecs }),
  voiceNoteSend: (prepId: string, section: PrepSection) => invoke<PrepItem>("voice_note_send", { prepId, section }),
  /** The note's words for a quick question's answer (`voice-words`, 1.10.2): nothing is added to the prep; "" when
   * nothing was heard. Refused as a voice note is (`voice_not_set_up` …). */
  voiceNoteWords: (prepId: string) => invoke<string>("voice_note_words", { prepId }),
  voiceNoteCancel: () => invoke<void>("voice_note_cancel"),
  /** Check my setup (V23-27): about 20 s of both sides' levels (`assist:setup_level`), then what was heard; refused
   * with code `setup_check_busy` during a call, a recording, a dictation or a voice note. `run` names the check (a
   * number never used before), so its Stop stops only it. */
  /** A new "Check my setup" run's number, from the core's own counter (V23-27). */
  assistSetupCheckStart: () => invoke<number>("assist_setup_check_start"),
  assistSetupCheck: (run: number) => invoke<SetupResult>("assist_setup_check", { run }),
  assistSetupCheckStop: (run: number) => invoke<void>("assist_setup_check_stop", { run }),
  /** The card drew "Headphones stop that" (V23-27): never suggested again on this computer. */
  assistHeadphonesShown: () => invoke<void>("assist_headphones_shown"),
  /** Schedules a prep for `at` (RFC 3339): armed 2 minutes before, it waits up to 10 minutes for the meeting. */
  assistSchedule: (prepId: string, at: string) => invoke<AssistPrep>("assist_schedule", { prepId, at }),
  /** Starts the recording, the session and the relay while `live_assist` is on; the card hears `assist:message`. */
  assistStart: (prepId: string | null, mode: AssistMode | null = null, practice = false, clientRef: string | null = null, practiceFrom: PracticeFrom | null = null) =>
    invoke<AssistStarted>("assist_start", { prepId, mode, practice, clientRef, practiceFrom: practiceFrom ?? undefined }),
  /** "End it and start this one" after `session_active`: that session ends, then this start is tried once more. */
  assistStartReplacing: (sessionId: string, prepId: string | null, mode: AssistMode | null = null, practice = false, clientRef: string | null = null, practiceFrom: PracticeFrom | null = null) =>
    invoke<AssistStarted>("assist_start_replacing", { sessionId, prepId, mode, practice, clientRef, practiceFrom: practiceFrom ?? undefined }),
  /** "Keep running" after `session_active`: the other session goes on; what this start turned on is undone. */
  assistKeepRunning: () => invoke<void>("assist_keep_running"),
  /** Ends the running session and stops the recording (nothing runs: nothing happens). */
  assistEnd: () => invoke<void>("assist_end"),
  assistSend: (kind: AssistSendKind) => invoke<void>("assist_send", { kind }),
  /** A practice card's action (V23-23): `begin` with its `level`, `answered`, `retry` or `in_english` for `questionId`. */
  assistPractice: (kind: "begin" | "answered" | "retry" | "in_english", questionId: string | null = null, level: string | null = null) =>
    invoke<void>("assist_practice", { kind, questionId, level }),
  /** The practice card reads its question aloud (`on`) or stopped: the practice's microphone is held back meanwhile. */
  assistPracticeVoice: (on: boolean) => invoke<void>("assist_practice_voice", { on }),
  /** Say it in Urdu first is on or over (V23-23): practice's run listens in Urdu with English meanwhile. */
  assistPracticeLanguage: (urdu: boolean) => invoke<void>("assist_practice_language", { urdu }),
  /** Show on my phone (V23-33, behind ca_phone_view): the running session offered to the person's phone (`on`), or no
   *  longer; the relay's `companion` answers. */
  assistPhoneView: (on: boolean) => invoke<void>("assist_phone_view", { on }),
  assistSet: (settings: AssistCardSettings) => invoke<AssistSnapshot>("assist_set", { settings }),
  assistFeedback: (suggestionId: string, action: "used" | "dismissed") => invoke<void>("assist_feedback", { suggestionId, action }),
  /** The card drew a suggestion's first text `renderMs` after its `suggestion_start` (contract 1.9.0-n "shown"). */
  /** `paintedAtMs`: the first word painted, on the wall clock (V23-25's e2e_ms). */
  assistShown: (suggestionId: string, renderMs: number, paintedAtMs?: number) => invoke<void>("assist_shown", { suggestionId, renderMs, paintedAtMs: paintedAtMs ?? null }),
  /** Hides the card; the session goes on. */
  assistCardHide: () => invoke<void>("assist_card_hide"),
  /** The card's Ask field is in use (`on`: a press on it) or done with: the card takes the keyboard only meanwhile. */
  assistKeyboard: (on: boolean) => invoke<void>("assist_keyboard", { on }),
  /** The pill's More › Show Live Assist card: the running session's card comes back (PILL-06). */
  assistCardShow: () => invoke<void>("assist_card_show"),
  /** The Live Assist button on a call's pill and on the captions: the running session's card comes on the screen (opened
   * up), or Live Assist starts on this call and its card opens. Refused by the plan: `assist_plan`, with its sentence. */
  assistOpen: () => invoke<void>("assist_open"),
  assistState: () => invoke<AssistSnapshot | null>("assist_state"),
  /** Screen help (services/assist-relay/PROTOCOL.md "Screen help"): the card's panel; types in v2/assist/screenHelp. */
  screenHelpState: () => invoke<unknown>("screen_help_state"),
  screenHelpSet: (on: boolean) => invoke<unknown>("screen_help_set", { on }),
  screenHelpWindows: () => invoke<unknown>("screen_help_windows"),
  screenHelpPick: (id: number) => invoke<unknown>("screen_help_pick", { id }),
  screenHelpPickSystem: () => invoke<unknown>("screen_help_pick_system"),
  /** `closer`: Look closer (a larger picture, one more look); `sendAnyway`: after the secrets question. */
  screenHelpLook: (question: string, trigger: "button" | "hotkey", closer = false, sendAnyway = false) => invoke<unknown>("screen_help_look", { question, trigger, closer, sendAnyway }),
  screenHelpDropLook: () => invoke<unknown>("screen_help_drop_look"),
  /** Go deeper on the last look, or a chip on its answer (`of`): the same picture again. */
  screenHelpAgain: (kind: "deeper" | "shorter" | "detailed" | "urdu", of: string) => invoke<unknown>("screen_help_again", { kind, of }),
  /** Keep: the last look's picture as a screen moment of the running recording. */
  screenHelpKeep: () => invoke<unknown>("screen_help_keep"),
  screenHelpDefault: () => invoke<boolean>("screen_help_default"),
  screenHelpDefaultSet: (on: boolean) => invoke<boolean>("screen_help_default_set", { on }),
  screenHelpFolderConnect: () => invoke<unknown>("screen_help_folder_connect"),
  screenHelpFolderForget: () => invoke<unknown>("screen_help_folder_forget"),
  screenHelpSearch: (query: string) => invoke<unknown>("screen_help_search", { query }),
  screenHelpPin: (path: string, pinned: boolean) => invoke<unknown>("screen_help_pin", { path, pinned }),
  /** Why an answer's edits can't be applied now; null when they can. */
  /** What Apply would write for an answer, as a diff of each file now and after, with the hash Apply names (writes nothing). */
  screenHelpPreview: (requestId: string) => invoke<unknown>("screen_help_preview", { requestId }),
  /** `confirmed`: the second click for a file other tools can run on their own. */
  screenHelpApply: (requestId: string, shown: string, confirmed = false) => invoke<string[]>("screen_help_apply", { requestId, shown, confirmed }),
  screenHelpUndo: (requestId: string) => invoke<void>("screen_help_undo", { requestId }),
  screenHelpPlans: () => invoke<void>("screen_help_plans"),
  permissionNoticeDismiss: () => invoke<void>("permission_notice_dismiss"),
  /** The After a call notice: Always transcribe (true) or closed (false); said once either way. */
  afterCallNoticeAnswer: (alwaysTranscribe: boolean) => invoke<AppStatus>("after_call_notice_answer", { alwaysTranscribe }),
  macCheckRun: () => invoke<CheckReport>("mac_check_run"),
  macCheckLast: () => invoke<CheckReport | null>("mac_check_last"),
  macCheckCopy: () => invoke<void>("mac_check_copy"),
  /** A window's uncaught error, without its text (lib/errorReports.ts); the core sends it only while reports are on. */
  errorReport: (kind: "error" | "rejection" | "render", name: string, stack: string) => invoke<void>("error_report", { kind, name, stack }),
  macCheckSend: () => invoke<string>("mac_check_send"),
  searchLibrary: (query: SearchQuery) => invoke<SearchResult>("search_library", { query }),
  /** The edited transcript; for a client's recording `learn` lists words to offer "Always write X as Y" for (v1.4). */
  /** Saves line `index`; `was` is the text it had before the person. Refused when it has another one by now (`newerTranscript`). */
  editTranscript: (id: string, index: number, text: string, was: string) => invoke<TranscriptDetail & { learn?: LearnOffer[] }>("transcript_edit", { id, index, text, was }),
  replaceInTranscript: (id: string, find: string, replace: string, matchCase: boolean, wholeWord: boolean) =>
    invoke<{ replaced: number; transcript: TranscriptDetail }>("transcript_replace", { id, find, replace, matchCase, wholeWord }),
  restoreTranscript: (id: string) => invoke<TranscriptDetail>("transcript_restore", { id }),
  transcriptRevisions: (id: string) => invoke<{ data: TranscriptRevision[] }>("transcript_revisions", { id }),
  /**
   * Names the voices of `transcriptId`, the version in front of the person; refused when the recording shows another one by now
   * (`newerTranscript`). `names`: only the speakers to change; "" takes a name away, a speaker left out keeps the name. Never empty.
   */
  renameSpeakers: (sessionId: string, transcriptId: string, names: Record<string, string>, rememberForClient: boolean) =>
    invoke<{ speaker_names: Record<string, string> }>("speakers_rename", { sessionId, transcriptId, names, rememberForClient }),
  /** Saved where the person chooses (null when they cancel); `html` opens the print page in the browser instead. */
  exportTranscript: (id: string, format: ExportFormat, timestamps = true, speakers = true, view: TranscriptView | null = null) =>
    invoke<string | null>("export_transcript", { id, format, timestamps, speakers, view }),
  /** Export ▸ For AI, with screens (since 2.1): the server's package of the transcript and its screens, saved where the
   *  person chooses (null when they cancel). A large recording is made on the server's queue first; the core waits. */
  exportForAi: (id: string, format: AiExportFormat) => invoke<string | null>("export_for_ai", { id, format }),
  /** The recording's audio file, saved where the person chooses; null when they cancel. */
  saveAudio: (id: string) => invoke<string | null>("save_audio", { id }),
  /** STO-E: the path of the app's FLAC copy of a recording's Ogg Opus audio, where the web view cannot play Ogg (lib/playable.ts). */
  playableAudio: (session: string, id: string, url: string, fresh = false) => invoke<string>("playable_audio", { session, id, url, fresh }),
  /** Send to WhatsApp → Text and voice (v1.6): the audio saved in Downloads without a dialog; its path. */
  saveAudioToDownloads: (id: string) => invoke<string>("save_audio_downloads", { id }),
  /** Send to WhatsApp (v1.6): opens wa.me with the text; true when it was too long and was cut (the core builds the address). */
  whatsappOpen: (text: string) => invoke<boolean>("whatsapp_open", { text }),
  /** Send to WhatsApp → Text and voice (F6): the audio handed with the text to the system's share (WhatsApp's); without
   *  it, or with `share` false, the audio in Downloads, wa.me with the text and the file on the clipboard. */
  whatsappShareVoice: (id: string, text: string, share = true) => invoke<WhatsAppVoiceOutcome>("whatsapp_share_voice", { id, text, share }),
  /** Show as (since v1.2): the Roman Urdu and English views and their state; `makeTranscriptViews` starts them. */
  transcriptViews: (id: string) => invoke<TranscriptViewsState>("transcript_views", { id }),
  makeTranscriptViews: (id: string) => invoke<TranscriptViewsState>("transcript_views_make", { id }),
  createShare: (sessionId: string, expiresIn: number, password: string | null, includeAudio: boolean) =>
    invoke<ShareLink>("share_create", { sessionId, expiresIn, password, includeAudio }),
  listShares: (sessionId: string) => invoke<{ data: ShareLink[] }>("share_list", { sessionId }),
  revokeShare: (id: string) => invoke<void>("share_revoke", { id }),
  addToVocabulary: (term: string, clientId: string | null) => invoke<{ keyterms: string[] }>("vocabulary_add", { term, clientId }),
  dictationHistory: () => invoke<DictationHistoryEntry[]>("dictation_history"),
  /** The dictation box's × and Esc: the dictation ends without typing anything (or the refused box closes). */
  dictationCancel: () => invoke<void>("dictation_cancel"),
  lockStatus: () => invoke<LockStatus>("lock_status"),
  lockNow: () => invoke<LockStatus>("lock_now"),
  lockTouch: () => invoke<void>("lock_touch"),
  unlockWithSystem: () => invoke<LockStatus>("lock_unlock_os"),
  unlockWithPin: (pin: string) => invoke<LockStatus>("lock_unlock_pin", { pin }),
  /** Before the lock goes off or its PIN changes: the PIN, or null for the computer's own check. True: one change may follow. */
  proveLock: (pin: string | null) => invoke<boolean>("lock_prove", { pin }),
  setLockPin: (pin: string) => invoke<LockStatus>("lock_set_pin", { pin }),
  /** The PIN is forgotten: signs this computer out, and the lock goes with the sign-in. */
  forgetLock: () => invoke<AppStatus>("lock_forgotten"),
  securityOverview: () => invoke<{ devices: SecurityDevice[]; events: SecurityEvent[] }>("security_overview"),
  revokeDevice: (id: string) => invoke<void>("device_revoke", { id }),
  bin: () => invoke<{ data: BinItem[] }>("bin_list"),
  restoreSession: (id: string) => invoke<{ data: LibraryItem }>("session_restore", { id }),
  eraseFromBin: (id: string) => invoke<void>("bin_erase", { id }),
  storage: () => invoke<StorageInfo>("storage_info"),
  /** The account's storage, read again now (STO-C); null from a server without it. */
  storageSpace: () => invoke<StorageSpace | null>("storage_space"),
  /** Shows the main window with the Free up space sheet (the pill's "Free up space"). */
  storageOpenFreeUp: () => invoke<void>("storage_open_free_up"),
  /** Get more storage's page on the website (`get_more_url`), refused when it isn't on the signed-in server. */
  storageGetMoreOpen: (url: string) => invoke<void>("storage_get_more_open", { url }),
  /** `GET /api/v1/storage/addons` (since 2.0.0-an): the running and upcoming add-ons; null from an older server. */
  storageAddons: () => invoke<StorageAddons | null>("storage_addons"),
  /** The after-call card of a call not recorded: Free up space (`freeUp`, the main window on the sheet) or Not now. */
  afterCallRefused: (freeUp: boolean) => invoke<void>("after_call_refused", { freeUp }),
  /** Free up space: a preview first, then the same choices with `preview: false`. */
  freeUp: (request: FreeUpRequest) => invoke<FreeUp>("storage_free_up", { request }),
  /** Brings a recording's audio back from the Trash; fails with AUDIO_GONE_TEXT once the Trash let go of it. */
  restoreAudio: (id: string) => invoke<LibraryItem>("session_audio_restore", { id }),
  activity: (limit = 30) => invoke<{ data: ActivityItem[]; unread_count: number; retry_requested_at?: string | null }>("activity_list", { limit }),
  /** "Auto-record calls & meetings" (every control of it): the account's After each call while its call rules are
   * kept (Don't record, or back to its last choice that records), this computer's own switch otherwise. */
  autoRecordSet: (on: boolean) => invoke<AppStatus>("auto_record_set", { on }),
  /** The account's call settings and rules (contract 2.0.0-w), kept for this sign-in; null while the flag is off. */
  callRules: () => invoke<CallRules | null>("call_rules_get"),
  /** After each call, When to ask and Short calls for the account (`PUT /api/call-rules/settings`). */
  callRulesSettingsSet: (settings: Partial<Pick<CallRules, "after_call" | "ask_when" | "short_calls">>) => invoke<CallRules>("call_rules_settings_set", { settings }),
  /** One rule for a contact (by name) or a Source; a second one for the same replaces it (`POST /api/call-rules`). */
  callRuleSave: (rule: CallRuleInput) => invoke<CallRules>("call_rule_save", { rule }),
  /** A rule's choice or name (`PATCH /api/call-rules/{id}`). */
  callRuleUpdate: (id: string, patch: { action?: CallAction; name?: string }) => invoke<CallRules>("call_rule_update", { id, patch }),
  /** Removes a rule (`DELETE /api/call-rules/{id}`); one already gone counts as removed. */
  callRuleDelete: (id: string) => invoke<CallRules>("call_rule_delete", { id }),
  /** The offer of a rule on a confirmation: Yes makes it, No turns it down for every device (2.0.0-x). */
  callRuleOffer: (id: string, yes: boolean) => invoke<void>("call_rule_offer", { id, yes }),
  /** The core's own words (the tray, the Dock, the Jump List, its notifications) in the window's language (D-252). */
  coreWordsSet: (language: string, lines: Record<string, string>) => invoke<void>("core_words_set", { language, lines }),
  /** "Show these offers again" (2.0.0-x): the account's answer, with nothing turned down. */
  callOffersReset: () => invoke<CallRules>("call_offers_reset"),
  /** One group's items (2.0.0-r: "upload_failed"), newest first. */
  activityGroupItems: (group: string, limit = 50) => invoke<{ data: ActivityItem[] }>("activity_group_list", { group, limit }),
  activityGroups: () => invoke<{ data: ActivityGroup[] }>("activity_groups"),
  /** Retry all (BE-03): this computer's failed uploads at once, and the person's other devices through the server. */
  activityRetryAll: (group: string) => invoke<RetryAllAnswer>("activity_retry_all", { group }),
  /** The one Activity number (2.0.0-r); null from a server older than it. */
  badge: () => invoke<ActivityBadge | null>("badge_get"),
  exportSettings: () => invoke<string>("settings_export"),
  importSettings: (text: string) => invoke<Settings>("settings_import", { text }),
  markActivityRead: (ids: string[] | null = null) => invoke<{ unread_count: number }>("activity_read", { ids }),
  clearDictationHistory: () => invoke<void>("dictation_history_clear"),
  windowReady: () => invoke<void>("window_ready"),
  /**
   * The call window and its small bar: what their own buttons do. The core decides what shows; the recording goes on.
   * `zoom` (percent, `zoomNow()`) goes with "side": larger text gets a wider column, up to half of the screen.
   */
  callWindow: (does: CallWindowDoes, zoom?: number) => invoke<void>("call_window", { does, zoom }),
  callFacts: () => invoke<CallFacts>("call_facts"),
  /** "Read only, keep nothing": the call window's buttons for it, and how it stands after one. `run` goes with "yes". */
  readOnly: (does: ReadOnlyDoes, run?: number) => invoke<ReadOnlyFacts>("read_only", { does, run }),
  /** The call window and its small bar in screen shares, or left out; the facts after it. */
  callShare: (shown: boolean) => invoke<CallFacts>("call_share", { shown }),
  /** How "Everybody said yes" stands, after `press` when something was pressed. The call window alone may ask. */
  callYes: (press: CallYesPress | null = null) => invoke<CallYes>("call_yes", { press }),
  /** "What do you want from this call?": the person's own words, on this computer only, with the call's recording.
   *  `call`: the call it is for, null on the page before one. */
  callGoal: (call: string | null) => invoke<string>("call_goal", { call }),
  /** At most 300 letters are kept; typed before Start it goes with the call that starts next. Empty takes it back. Fails for a call that is
   *  over when another one is here. */
  callGoalSet: (call: string | null, text: string) => invoke<void>("call_goal_set", { call, text }),
  /** The pages before and after a call (docs/MADAD_API.md, MM-04a, MM-05, MM-16b), for the call window only: an answer comes as the server
   *  gave it, a refusal with its `code` and `status`. `not_yet`: the recording is still on this computer. */
  madadAfter: (call: string) => invoke<unknown>("madad_after", { call }),
  madadAnswer: (fact: string, answer: { answer: "right" | "not_important" } | { answer: "fix"; text: string }) => invoke<unknown>("madad_answer", { fact, answer }),
  /** Who the call is with, null for nobody. `call`: the call on the page, null on the page before one; then it waits for the start. */
  madadPick: (call: string | null, file: string | null) => invoke<void>("madad_pick", { call, file }),
  /** The file that waits for the next call. */
  madadPicked: () => invoke<string | null>("madad_picked"),
  /** What the picked file knows, and where its person is: refused (`not_picked`) for any other file. */
  madadBefore: (file: string) => invoke<unknown>("madad_before", { file }),
  madadWhere: (file: string) => invoke<unknown>("madad_where", { file }),
  /** `country: null` is Skip. */
  madadWhereSet: (file: string, country: string | null, city: string | null) => invoke<unknown>("madad_where_set", { file, country, city }),
  /** Who may be on the call that runs: at most two files, a question and never an answer. */
  madadWho: () => invoke<unknown>("madad_who"),
  /** Which of two values for one topic is right; null: later. */
  madadWhich: (topic: string, fact: string | null) => invoke<unknown>("madad_which", { topic, fact }),
  /** The question of the page after a call: other people can see the file that was picked, so the call is not in it yet. Null: nothing to
   *  ask. `was`: where it is now. `people` null: the server cannot say how many. */
  madadFiling: (call: string) => invoke<{ id: number; file: string; was: string | null; people: number | null; link: boolean } | null>("madad_filing", { call }),
  /** Its one button; `ask` is the id of the question that stood there. False: the person filed it by hand meanwhile, and it stays there. `seen_changed`: other people can see that file than the
   *  page said, so it asks again. */
  madadFileNow: (call: string, ask: number) => invoke<boolean>("madad_file_now", { call, ask }),
  /** "What now?" (md_page): how today's question about the recording of this call stands. Nothing is asked beside it. */
  madadWhatNow: (call: string) => invoke<"closing" | "asked" | "transcribe" | "audio" | "delete" | "gone">("madad_what_now", { call }),
  /** The page of this call for the other person, in the browser; `copy`: they are asked for no answer. `not_yet`: the server does not have the call yet. Nothing is sent by this. */
  madadPageOpen: (call: string, lang: string, copy: boolean) => invoke<"window" | "browser">("madad_page_open", { call, lang, copy }),
  /** "Open recording" on the page after a call: the main window comes to the front with it, also while it still waits on this computer. */
  madadOpenRecording: (call: string) => invoke<void>("madad_open_recording", { call }),
  /** The two languages of the call that runs. Null: another call runs, or none, so nothing can be changed. */
  madadLanguages: (call: string) => invoke<CallLanguages | null>("madad_languages", { call }),
  /** Other languages for it, while it goes on. Answers once the captions go on in them; refused, the ones before go on. */
  madadLanguagesSet: (call: string, me: string, them: string | null) => invoke<void>("madad_languages_set", { call, me, them }),
  /** "Open the full file": the main window comes to the front with that person or project. */
  madadOpenFile: (file: string) => invoke<void>("madad_open_file", { file }),
  /** Which voices of the call that runs are switched off: recorded, and neither written nor checked. With a `voice` that one goes off or on first. */
  madadVoice: (voice: "me" | "them" | null, off: boolean) => invoke<{ me: boolean; them: boolean }>("madad_voice", { voice, off }),
  /** The captions of the call that runs, on or off. The recording goes on either way. */
  madadCaptions: (on: boolean) => invoke<void>("madad_captions", { on }),
  /** The person's own files, by name only. */
  madadPeople: () => invoke<{ id: string; name: string; kind: string | null }[]>("madad_people"),
  /** "Add new" in that list. `validation_failed`: there is one with this name already. */
  madadPersonNew: (name: string) => invoke<{ id: string; name: string; kind: string | null }>("madad_person_new", { name }),
  /** "Add this name": it goes among the words of the project the call is with. Gives the name as the list has it. */
  madadNameAdd: (call: string, file: string, name: string) => invoke<AddedName>("madad_name_add", { call, file, name }),
  mainView: () => invoke<string | null>("main_view_get"),
  saveMainView: (view: string) => invoke<void>("main_view_set", { view }),
  // Screen moments and the meeting pack (since v1.5).
  /** Settings → Screen moments: capture support, the border, the macOS permission, the plan and the server. */
  screensStatus: () => invoke<ScreensStatus>("screens_status"),
  /** The pill's Screens chip: pause or resume screens of the running recording (the recording goes on). */
  screensPause: (paused: boolean) => invoke<RecordingState>("screens_pause", { paused }),
  /** "Capture screen now": the recording keeps the screen at its next sample; `recording:state` then has the count. */
  screensCaptureNow: () => invoke<RecordingState>("screens_capture_now"),
  /** The pill's "Capture slides automatically" for the running meeting's app, remembered for its next calls. */
  screensSetAutomatic: (on: boolean) => invoke<RecordingState>("screens_set_automatic", { on }),
  /** macOS: asks for Screen Recording, or opens System Settings once it was refused; true when allowed. */
  screensPermission: () => invoke<boolean>("screens_permission"),
  /** A recording's screens in time order; null on a server without screen moments. */
  sessionScreens: (id: string) => invoke<SessionScreens | null>("session_screens", { id }),
  /** A page of a project's screens; null on a server without screen moments. */
  clientScreens: (id: string, includeSubfolders: boolean, cursor: string | null = null) =>
    invoke<ProjectScreensPage | null>("client_screens", { id, includeSubfolders, cursor }),
  deleteScreen: (sessionId: string, screen: string) => invoke<void>("screen_delete", { sessionId, screen }),
  /** A screen's picture from its signed link, as a data: URL (fetched by the core, pinned to the server). */
  screenImage: (url: string) => invoke<string>("screen_image", { url }),
  /** Export → Meeting pack in the view on screen: `pdf` opens the print page in the browser, `zip` is saved where
   * the person chooses (null when they cancel). */
  meetingPack: (id: string, format: MeetingPackFormat, view: TranscriptView | null, includeAudio = false) =>
    invoke<string | null>("meeting_pack", { id, format, view, includeAudio }),
};

/**
 * C9: windows are built on demand, so the core keeps the events meant for a window until its page listens. Call
 * once the listeners are attached; `alive` is false after the effect was cleaned up (React's strict mode runs effects
 * twice in development).
 */
export function announceReady(subscriptions: Promise<unknown>[], alive: () => boolean): void {
  Promise.allSettled(subscriptions)
    .then(() => (alive() ? api.windowReady() : undefined))
    .catch(() => undefined);
}

/**
 * Listens to a core event and hands the callback only its payload. Resolves to the unlisten function.
 * With a known event name the payload type is inferred; `listenTo<T>(name, cb)` works for any event.
 */
export function listenTo<E extends AppEvent>(event: E, cb: (payload: EventPayloads[E]) => void): Promise<UnlistenFn>;
export function listenTo<T>(event: string, cb: (payload: T) => void): Promise<UnlistenFn>;
export function listenTo(event: string, cb: (payload: unknown) => void): Promise<UnlistenFn> {
  return listen<unknown>(event, (e) => cb(e.payload));
}

/** Files dragged over this window and dropped on it. The core hands the page the drop (Tauri's drag-drop events). */
export interface FileDropHandlers {
  onEnter?: () => void;
  onLeave?: () => void;
  /** Where the files are over the page now (CSS px), for a page with more than one place to drop (Get ready's boxes). */
  onOver?: (at: DropPoint | null) => void;
  onDrop: (paths: string[], at: DropPoint | null) => void;
}
/** A point in the page in CSS px. */
export type DropPoint = { x: number; y: number };

/** The page's point for a drag event's window position (physical px), when it has one. */
function dropPoint(payload: { position?: { x?: unknown; y?: unknown } } | null | undefined): DropPoint | null {
  const x = payload?.position?.x;
  const y = payload?.position?.y;
  if (typeof x !== "number" || typeof y !== "number") return null;
  const scale = typeof window !== "undefined" && window.devicePixelRatio > 0 ? window.devicePixelRatio : 1;
  return { x: x / scale, y: y / scale };
}

export async function listenForFileDrops(handlers: FileDropHandlers): Promise<UnlistenFn> {
  type Drag = { paths?: string[]; position?: { x?: unknown; y?: unknown } };
  const unlisten = await Promise.all([
    listen("tauri://drag-enter", () => handlers.onEnter?.()),
    listen("tauri://drag-leave", () => handlers.onLeave?.()),
    listen<Drag>("tauri://drag-over", (e) => handlers.onOver?.(dropPoint(e.payload))),
    listen<Drag>("tauri://drag-drop", (e) => handlers.onDrop(e.payload?.paths ?? [], dropPoint(e.payload))),
  ]);
  return () => unlisten.forEach((f) => f());
}

/** Subscribes this window to caption events (replaces any previous subscription of the same window). */
export async function subscribeCaptions(onEvent: (e: CaptionEvent) => void): Promise<void> {
  const channel = new Channel<CaptionEvent>(onEvent);
  await invoke("subscribe_captions", { onEvent: channel });
}

/** One message of the record of a call (docs/MADAD_CONTRACT.md, section 3). `type` and `data` are the contract's. */
export interface CallMessage {
  v: number;
  /** Grows by one with every message of a call; a snapshot carries the number of the newest message in it. */
  seq: number;
  type: string;
  call: string;
  at_ms: number;
  data: unknown;
}

/** What the user does in a window of the call (section 7). A new `command_id` for each tap: a double tap counts once. */
export interface CallCommand {
  v: 1;
  command: string;
  command_id: string;
  call: string;
  data: Record<string, unknown>;
}

/** Where a proof was said. Its words are not sent. */
export type HearProof =
  | { kind: "this_call"; call: string; said_by: "me" | "them" | "both"; start_ms: number; end_ms: number }
  | { kind: "call" | "voice_note"; recording_id: string; start_ms: number; end_ms: number; playable: boolean };

/** The saved agreement of a call (madad/share_card.rs) and what came back from the client's page. No word of the agreement is in it. */
export interface SavedCard {
  agreement: string;
  version: number;
  langs: string[];
  /** The moment of the yes, in UTC. */
  agreed_at: string | null;
  /** Nothing of the call is agreed any more. */
  taken_back: boolean;
  page: {
    /** Null: no address was ever made. */
    state: "open" | "taken_back" | "ended" | null;
    /** The newest version that went out. */
    sent: { version: number; at: string | null } | null;
    first_yes: { version: number; at: string | null } | null;
    /** The newest first. `words` are a stranger's: text and nothing else. */
    answers: { version: number; answer: string; words: string | null; at: string }[];
  };
}
/** Where the card went. `open`: the system's share is open, and nobody says how it ends. `paste`: WhatsApp is open with the text, and the
 *  picture waits for these keys. */
export type CardWent = { kind: "shared" | "open" | "text" | "cancelled" } | { kind: "paste"; keys: string };

/** Why a proof can only be read (madad/hear.rs). `off`: this app does not play yet. `ask`: only the person can say whether the device is
 *  a headset. `later`: it may come when it is asked again. */
export type HearCannot = "off" | "headphones" | "ask" | "computer" | "no_sound" | "later";

/** A name that was added in a call, as the list has it. `in_call`: the call that runs reads that list, so it is known from the next line on. */
export interface AddedName {
  name: string;
  in_call: boolean;
}
export interface HearReady {
  cannot: HearCannot | null;
  /** How loud each part of it is, from 0 to 1. */
  levels: number[];
  /** With `ask`: the device's name, as the system gives it. */
  device?: string;
}

/** The languages of a call: what our user speaks and reads, what the other side speaks (null: nobody has said it), and what each can be
 * changed to. `heard`: nobody has said what they speak, it was heard. */
export interface CallLanguages { me: string; them: string | null; choices: string[]; heard?: boolean }
export interface HeadsetAnswer {
  device: string;
  headset: boolean;
}

/**
 * This window follows the call this computer records (section 8): first every message from number `from` on or, without it,
 * the call as it is now with its newest `lines` lines, then every message that comes, in order. Called again, it takes the
 * place of the last time. It comes to life with the next call when there is none.
 */
export async function followCall(onMessage: (message: CallMessage) => void, from?: number, lines?: number): Promise<void> {
  const channel = new Channel<CallMessage>(onMessage);
  await invoke("madad_follow", { from, lines, channel });
}

/**
 * The transcript as it is now, when a line wasn't saved because another device had changed it, or when nothing was changed (a line,
 * a suggested fix, Find and replace, Restore original, the speakers' names) because the recording has another version.
 */
export function newerTranscript(e: unknown): TranscriptDetail | null {
  const refused = e as { code?: unknown; transcript?: TranscriptDetail | null } | null;
  return refused?.code === "line_changed" || refused?.code === "transcript_replaced" ? refused.transcript ?? null : null;
}

export function errorMessage(e: unknown): string {
  // A rejection with an empty text (or an Error without a message) used to show an empty error, or none at all.
  const text = typeof e === "string" ? e
    : e instanceof Error ? e.message
      : typeof (e as { message?: unknown } | null)?.message === "string" ? (e as { message: string }).message
        : "";
  return text.trim() || "Something went wrong";
}
