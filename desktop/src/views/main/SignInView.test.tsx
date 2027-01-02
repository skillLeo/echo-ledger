import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { OPTIONS_AFTER_MS, SignInView } from "./SignInView";
import { callsOf, emitEvent, fail, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeStatus, anyTarget } from "../../test/fixtures";
import { PairingView } from "./PairingView";
import { resetLanguageForTests, setLanguage } from "../../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

/** A built-in server as a build would have it (never the production address in the sources). */
const BUILT_IN = "https://ledger.example.com";
const OPTIONS = {
  password: true, google: true, signUp: true, signUpUrl: "https://ledger.example.com/admin/register",
  resetUrl: "https://ledger.example.com/admin/password-reset/request", browserSignIn: true, code: true,
};

const email = () => screen.getByLabelText(/^Email/) as HTMLInputElement;
const button = (name: string | RegExp) => screen.getByRole("button", { name });

function setup({ builtIn = BUILT_IN, serverUrl = null as string | null } = {}) {
  const onSignedIn = vi.fn();
  const notify = vi.fn();
  render(<SignInView onSignedIn={onSignedIn} notify={notify} serverUrl={serverUrl} defaultServer={builtIn} />);
  return { onSignedIn, notify };
}

/** On the fake clock (a test's own `vi.useFakeTimers`): moves on by `ms` instead of waiting them out. */
const pass = (ms: number) => act(async () => void vi.advanceTimersByTime(ms));

async function continueWith(address: string) {
  fireEvent.change(email(), { target: { value: ` ${address} ` } });
  fireEvent.click(button("Continue"));
}

describe("SignInView in an Urdu window (signed out, the window keeps the language it had)", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("auth_options", OPTIONS);
    respond("server_page_open", undefined);
  });
  const urdu = async () => setLanguage("ur", { root: false });
  /** The screen's words with no English left but names: EchoLedger, Google, QR, Free, the address typed. */
  const noEnglish = () => {
    const text = (document.body.textContent ?? "").replace(/EchoLedger|Google|QR|Free|[\w.+-]+@[\w.-]+/g, "");
    expect(text).not.toMatch(/[A-Za-z]{3,}/);
  };

  it("every step in Urdu: email, a new account's code, name and Terms, the address in its own place", async () => {
    await urdu();
    try {
      respond("auth_start", { account: "new", methods: ["code", "google"], signUp: true });
      respond("auth_code_send", { resendAfter: 60, expiresIn: 600, sent: true });
      respond("auth_code_verify", { result: "profile", status: null });
      setup();
      expect(screen.getByRole("heading", { name: "EchoLedger میں سائن اِن کریں" })).toBeInTheDocument();
      fireEvent.click(button("مزید اختیارات"));
      expect(await screen.findByRole("button", { name: "\u200FGoogle کے ساتھ جاری رکھیں" })).toBeInTheDocument();
      noEnglish();
      fireEvent.change(screen.getByLabelText(/^ای میل/), { target: { value: "new@example.test" } });
      fireEvent.click(button("جاری رکھیں"));
      expect(await screen.findByRole("heading", { name: "اپنی ای میل دیکھیں" })).toBeInTheDocument();
      expect(screen.getByText(/6 ہندسوں کا کوڈ/)).toHaveTextContent("new@example.test");
      noEnglish();
      fireEvent.change(screen.getByLabelText(/ای میل والا کوڈ/), { target: { value: "123456" } });
      fireEvent.click(button("جاری رکھیں"));
      expect(await screen.findByRole("heading", { name: "اپنا اکاؤنٹ بنائیں" })).toBeInTheDocument();
      // "مجھے شرائط اور رازداری منظور ہیں": Terms and Privacy where Urdu puts them, the words toggling the box.
      const accept = document.querySelector(".sign-in-accept-words") as HTMLElement;
      expect(accept.textContent).toBe("مجھے شرائط اور رازداری منظور ہیں");
      expect(within(accept).getAllByRole("button").map((el) => el.textContent)).toEqual(["شرائط", "رازداری"]);
      fireEvent.click(within(accept).getByText("مجھے"));
      expect(screen.getByRole("checkbox", { name: "مجھے شرائط اور رازداری منظور ہیں" })).toBeChecked();
      expect(document.querySelector(".sign-in-email")).toHaveTextContent("new@example.test کے لیے نیا اکاؤنٹ");
      noEnglish();
    } finally {
      resetLanguageForTests();
    }
  });

  it("a password, two-step sign-in and the sign-in with a code in Urdu", async () => {
    await urdu();
    try {
      respond("auth_start", { account: "existing", methods: ["password", "code", "google"], signUp: true });
      respond("sign_in_password", { result: "otp_required", status: null });
      setup();
      fireEvent.change(screen.getByLabelText(/^ای میل/), { target: { value: "sam@example.test" } });
      fireEvent.click(button("جاری رکھیں"));
      expect(await screen.findByRole("heading", { name: "خوش آمدید" })).toBeInTheDocument();
      expect(await screen.findByRole("button", { name: "پاس ورڈ بھول گئے؟" })).toBeInTheDocument();
      noEnglish();
      fireEvent.change(screen.getByLabelText(/^پاس ورڈ/), { target: { value: "pass" } });
      fireEvent.click(button("سائن اِن"));
      expect(await screen.findByRole("heading", { name: "دو مرحلوں والا سائن اِن" })).toBeInTheDocument();
      noEnglish();
      cleanup();
      render(<PairingView onPaired={vi.fn()} notify={vi.fn()} onUseAccount={() => undefined} serverUrl={BUILT_IN} defaultServer={BUILT_IN} />);
      expect(screen.getByRole("heading", { name: "کوڈ سے سائن اِن کریں" })).toBeInTheDocument();
      expect(document.body.textContent).toContain("پروفائل › ڈیوائسز › ڈیوائس سائن اِن کریں");
      expect((document.body.textContent ?? "").replace(/EchoLedger|QR|ledger\.example\.com/g, "")).not.toMatch(/[A-Za-z]{3,}/);
    } finally {
      resetLanguageForTests();
    }
  });
});

describe("SignInView: one flow, the email first (v1.6)", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("auth_options", OPTIONS);
    respond("server_page_open", undefined);
    respond("sign_in_browser", true);
    respond("sign_in_browser_cancel", undefined);
  });
  afterEach(() => vi.useRealTimers());

  it("asks only for the email: the built-in server is not a field, it is under Advanced", async () => {
    setup();
    expect(screen.getByRole("heading", { name: "Sign in to EchoLedger" })).toBeInTheDocument();
    expect(email()).toHaveFocus();
    expect(screen.queryByLabelText(/Server address/)).not.toBeInTheDocument();
    expect(screen.queryByLabelText(/Use a different server/)).not.toBeInTheDocument();
    expect(button("Continue")).toBeDisabled();
    fireEvent.click(button("Advanced"));
    expect((screen.getByLabelText(/Use a different server/) as HTMLInputElement).value).toBe(BUILT_IN);
    expect(screen.getByLabelText(/Name for this computer/)).toBeInTheDocument();
    expect(await screen.findByRole("button", { name: "Continue with Google" })).toBeInTheDocument();
    expect(button("Sign in with a code")).toBeInTheDocument();
  });

  it("speaks plainly and promises only what is true: the sign-in is encrypted, no tokens or keychains", () => {
    setup();
    expect(screen.getByText("Your sign-in is kept encrypted on this computer.")).toBeInTheDocument();
    expect(document.body.textContent).not.toMatch(/token|keychain/i);
  });

  it("asks for the server address under Advanced, open, when the build has none built in", () => {
    setup({ builtIn: "" });
    const advanced = button("Advanced");
    expect(advanced).toHaveAttribute("aria-expanded", "true");
    const server = screen.getByLabelText(/Server address/) as HTMLInputElement;
    expect(document.getElementById(advanced.getAttribute("aria-controls")!)).toContainElement(server);
    // The email comes first, the server address after it.
    expect(email().compareDocumentPosition(server) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(server.value).toBe("https://");
    fireEvent.change(email(), { target: { value: "sam@example.test" } });
    expect(button("Continue")).toBeDisabled();
    fireEvent.change(server, { target: { value: "https://ledger.example.test" } });
    expect(button("Continue")).toBeEnabled();
  });

  it("shows the other server a signed-out computer used, under Advanced, and can go back to the built-in one", () => {
    setup({ serverUrl: "https://other.example.test" });
    const server = screen.getByLabelText(/Use a different server/) as HTMLInputElement;
    expect(server.value).toBe("https://other.example.test");
    fireEvent.click(button("Use ledger.example.com again"));
    expect(server.value).toBe(BUILT_IN);
  });

  it("an address emptied under Advanced and out of sight again is the built-in server, for the email and for the code", async () => {
    respond("auth_options", OPTIONS);
    respond("auth_start", { account: "existing", methods: ["password", "code", "google"], signUp: true });
    respond("pair_device", makeStatus());
    setup();
    fireEvent.click(button("Advanced"));
    fireEvent.change(screen.getByLabelText(/Use a different server/), { target: { value: "" } });
    // While the field is in sight it can be filled again with one press.
    expect(button("Use ledger.example.com again")).toBeInTheDocument();
    fireEvent.click(button("Advanced"));
    fireEvent.click(button("Sign in with a code"));
    expect(document.body.textContent).not.toMatch(/server/i);
    fireEvent.click(button("Sign in with an account instead"));
    await continueWith("sam@example.test");
    await waitFor(() => expect(callsOf("auth_start")).toHaveLength(1));
    expect(callsOf("auth_start")[0].serverUrl).toBe(BUILT_IN);
  });

  it("signs a new email up: code, name, Terms, then the account on the Free plan", async () => {
    respond("auth_start", { account: "new", methods: ["code", "google"], signUp: true });
    respond("auth_code_send", { resendAfter: 60, expiresIn: 600, sent: true });
    respond("auth_code_verify", { result: "profile", status: null });
    const signedIn = makeStatus({ deviceName: "MacBook Pro" });
    respond("auth_sign_up", signedIn);
    const { onSignedIn, notify } = setup();

    await continueWith("New@Example.test");
    expect(await screen.findByRole("heading", { name: "Check your email" })).toBeInTheDocument();
    expect(callsOf("auth_start")).toEqual([{ serverUrl: BUILT_IN, email: "New@Example.test" }]);
    expect(callsOf("auth_code_send")).toEqual([{ serverUrl: BUILT_IN, email: "New@Example.test", purpose: "sign_up" }]);
    expect(screen.getByText(/We sent a 6-digit code to/)).toHaveTextContent("New@Example.test");
    expect(button(/^Send a new code in (60|59) s$/)).toBeDisabled();
    expect(screen.queryByRole("button", { name: "Continue with Google" })).not.toBeInTheDocument();

    const code = screen.getByLabelText(/Code from the email/) as HTMLInputElement;
    expect(code).toHaveFocus();
    expect(code).toHaveAttribute("autocomplete", "one-time-code");
    expect(button("Continue")).toBeDisabled();
    fireEvent.change(code, { target: { value: "123 456" } });
    fireEvent.click(button("Continue"));

    expect(await screen.findByRole("heading", { name: "Create your account" })).toBeInTheDocument();
    expect(callsOf("auth_code_verify")).toEqual([{ serverUrl: BUILT_IN, email: "New@Example.test", code: "123 456", otp: null, deviceName: "" }]);
    const create = button("Create account");
    expect(create).toBeDisabled();
    fireEvent.change(screen.getByLabelText(/Your name/), { target: { value: " Sam Khan " } });
    expect(create).toBeDisabled();
    fireEvent.click(button("Terms"));
    fireEvent.click(button("Privacy"));
    expect(callsOf("server_page_open")).toEqual([{ page: "terms", serverUrl: BUILT_IN }, { page: "privacy", serverUrl: BUILT_IN }]);
    expect(screen.getByText("Your account starts on the Free plan. You can ask for more any time in Settings → Account & plan.")).toBeInTheDocument();
    // One sentence with its own spaces: the two pages are links in it.
    expect(document.querySelector(".sign-in-accept-words")!.textContent).toBe("I accept the Terms and Privacy");
    fireEvent.click(screen.getByRole("checkbox", { name: "I accept the Terms and Privacy" }));
    // The Terms alone are not enough, nor the age alone: both ticks.
    expect(create).toBeDisabled();
    fireEvent.click(screen.getByRole("checkbox", { name: "I am 18 or older" }));
    expect(create).toBeEnabled();
    fireEvent.click(screen.getByRole("checkbox", { name: "I accept the Terms and Privacy" }));
    expect(create).toBeDisabled();
    fireEvent.click(screen.getByRole("checkbox", { name: "I accept the Terms and Privacy" }));
    fireEvent.click(create);

    await waitFor(() => expect(onSignedIn).toHaveBeenCalledWith(signedIn));
    expect(callsOf("auth_sign_up")).toEqual([{ name: "Sam Khan", acceptTerms: true }]);
    expect(notify).toHaveBeenCalledWith("Welcome to EchoLedger. Your account is ready.", false, anyTarget);
  });

  it("goes back to the email when a sign-up waited too long", async () => {
    respond("auth_start", { account: "new", methods: ["code"], signUp: true });
    respond("auth_code_send", { resendAfter: 60, expiresIn: 600, sent: true });
    respond("auth_code_verify", { result: "profile", status: null });
    fail("auth_sign_up", "This sign-up took too long. Start again with your email: a new code is sent.");
    setup();
    await continueWith("new@example.test");
    fireEvent.change(await screen.findByLabelText(/Code from the email/), { target: { value: "123456" } });
    fireEvent.click(button("Continue"));
    fireEvent.change(await screen.findByLabelText(/Your name/), { target: { value: "Sam" } });
    fireEvent.click(screen.getByRole("checkbox", { name: "I accept the Terms and Privacy" }));
    fireEvent.click(screen.getByRole("checkbox", { name: "I am 18 or older" }));
    fireEvent.click(button("Create account"));
    expect(await screen.findByRole("alert")).toHaveTextContent("This sign-up took too long.");
    // The server's own words, often English: in an Urdu window they still read from their own side.
    expect(screen.getByRole("alert")).toHaveAttribute("dir", "auto");
    expect(screen.getByRole("heading", { name: "Sign in to EchoLedger" })).toBeInTheDocument();
    expect(email().value).toBe("new@example.test");
  });

  it("signs an existing account in with its password, then the two-factor code", async () => {
    respond("auth_start", { account: "existing", methods: ["password", "code", "google"], signUp: true });
    respondWith("sign_in_password", ({ otp }) => (otp ? { result: "signed_in", status: makeStatus() } : { result: "otp_required", status: null }));
    const { onSignedIn, notify } = setup();
    await continueWith("sam@example.test");

    expect(await screen.findByRole("heading", { name: "Welcome back" })).toBeInTheDocument();
    expect(screen.getByText("sam@example.test")).toBeInTheDocument();
    const password = screen.getByLabelText(/^Password/) as HTMLInputElement;
    expect(password).toHaveFocus();
    expect(await screen.findByRole("button", { name: "Forgot password?" })).toBeInTheDocument();
    expect(button("Continue with Google")).toBeInTheDocument();
    fireEvent.change(password, { target: { value: " pass word " } });
    fireEvent.click(button("Sign in"));

    const otp = (await screen.findByLabelText(/Two-factor code/)) as HTMLInputElement;
    expect(screen.getByRole("heading", { name: "Two-factor sign-in" })).toBeInTheDocument();
    expect(otp).toHaveFocus();
    fireEvent.change(otp, { target: { value: " 123 456 " } });
    fireEvent.click(button("Sign in"));
    await waitFor(() => expect(onSignedIn).toHaveBeenCalled());
    expect(callsOf("sign_in_password")).toEqual([
      { serverUrl: BUILT_IN, email: "sam@example.test", password: " pass word ", otp: null, deviceName: "" },
      { serverUrl: BUILT_IN, email: "sam@example.test", password: " pass word ", otp: "123 456", deviceName: "" },
    ]);
    expect(notify).toHaveBeenCalledWith("Signed in. Your library will sync now.", false, anyTarget);
  });

  it("emails an existing account a code instead of the password, with the two-factor code after it", async () => {
    respond("auth_start", { account: "existing", methods: ["password", "code"], signUp: true });
    respond("auth_code_send", { resendAfter: 60, expiresIn: 600, sent: true });
    respondWith("auth_code_verify", ({ otp }) => (otp ? { result: "signed_in", status: makeStatus() } : { result: "otp_required", status: null }));
    const { onSignedIn } = setup();
    await continueWith("sam@example.test");
    fireEvent.click(await screen.findByRole("button", { name: "Email me a code instead" }));

    expect(await screen.findByRole("heading", { name: "Check your email" })).toBeInTheDocument();
    expect(callsOf("auth_code_send")).toEqual([{ serverUrl: BUILT_IN, email: "sam@example.test", purpose: "sign_in" }]);
    fireEvent.change(screen.getByLabelText(/Code from the email/), { target: { value: "654321" } });
    fireEvent.click(button("Continue"));
    fireEvent.change(await screen.findByLabelText(/Two-factor code/), { target: { value: "111222" } });
    fireEvent.click(button("Sign in"));
    await waitFor(() => expect(onSignedIn).toHaveBeenCalled());
    expect(callsOf("auth_code_verify")[1]).toEqual({ serverUrl: BUILT_IN, email: "sam@example.test", code: "654321", otp: "111222", deviceName: "" });
  });

  it("sends a code straight away to an account without a password", async () => {
    respond("auth_start", { account: "existing", methods: ["code", "google"], signUp: true });
    respond("auth_code_send", { resendAfter: 60, expiresIn: 600, sent: true });
    setup();
    await continueWith("google-only@example.test");
    expect(await screen.findByRole("heading", { name: "Check your email" })).toBeInTheDocument();
    expect(callsOf("auth_code_send")[0].purpose).toBe("sign_in");
    expect(await screen.findByRole("button", { name: "Continue with Google" })).toBeInTheDocument();
  });

  it("keeps the code and says how many tries are left when it is wrong", async () => {
    respond("auth_start", { account: "existing", methods: ["code"], signUp: true });
    respond("auth_code_send", { resendAfter: 60, expiresIn: 600, sent: true });
    fail("auth_code_verify", "That code is not right. You can try 3 more times, or choose “Send a new code”.");
    setup();
    await continueWith("sam@example.test");
    const code = (await screen.findByLabelText(/Code from the email/)) as HTMLInputElement;
    fireEvent.change(code, { target: { value: "000000" } });
    fireEvent.click(button("Continue"));
    expect(await screen.findByRole("alert")).toHaveTextContent("You can try 3 more times");
    expect(code.value).toBe("000000");
    expect(button("Continue")).toBeEnabled();
  });

  it("says when a code went out a moment ago and counts down to the next one", async () => {
    respond("auth_start", { account: "new", methods: ["code"], signUp: true });
    respond("auth_code_send", { resendAfter: 41, expiresIn: null, sent: false });
    setup();
    await continueWith("new@example.test");
    expect(await screen.findByRole("alert")).toHaveTextContent("A code was sent a moment ago. Check your email, or ask for a new one in 41 s.");
    expect(button(/^Send a new code in (41|40) s$/)).toBeDisabled();
  });

  it("offers a new code once the wait is over, and sends it", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    respond("auth_start", { account: "existing", methods: ["code"], signUp: true });
    respond("auth_code_send", { resendAfter: 60, expiresIn: 600, sent: true });
    setup();
    await continueWith("sam@example.test");
    expect(await screen.findByRole("button", { name: /^Send a new code in \d+ s$/ })).toBeDisabled();
    await pass(60_000);
    const again = await screen.findByRole("button", { name: "Send a new code" });
    expect(again).toBeEnabled();
    fireEvent.click(again);
    await waitFor(() => expect(callsOf("auth_code_send")).toHaveLength(2));
    expect(callsOf("auth_code_send")[1]).toEqual({ serverUrl: BUILT_IN, email: "sam@example.test", purpose: "sign_in" });
  });

  it.each([
    ["sign-up is closed", "New accounts are not open on this server. Ask its owner for an invitation."],
    ["the address is not allowed", "This email address can't be used for an account here. Use another address."],
  ])("shows %s beside the email and keeps it", async (_what, text) => {
    fail("auth_start", text);
    setup();
    await continueWith("someone@example.test");
    expect(await screen.findByRole("alert")).toHaveTextContent(text);
    expect(email().value).toBe("someone@example.test");
    expect(button("Continue")).toBeEnabled();
  });

  it("goes back to the email from any step", async () => {
    respond("auth_start", { account: "existing", methods: ["password"], signUp: true });
    setup();
    await continueWith("sam@example.test");
    fireEvent.click(await screen.findByRole("button", { name: "Use another email" }));
    expect(screen.getByRole("heading", { name: "Sign in to EchoLedger" })).toBeInTheDocument();
    expect(screen.queryByLabelText(/^Password/)).not.toBeInTheDocument();
  });
});

describe("SignInView: an older server (no email codes)", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("auth_options", null);
    respond("auth_start", { account: "older", methods: ["password"], signUp: false });
    respond("sign_in_browser", true);
    respond("sign_in_browser_cancel", undefined);
  });

  it("shows the v1.5 sign-in: password and the browser for Google and passkeys", async () => {
    respond("sign_in_password", { result: "signed_in", status: makeStatus() });
    const { onSignedIn } = setup({ builtIn: "", serverUrl: "https://old.example.test" });
    await continueWith("sam@example.test");
    expect(await screen.findByLabelText(/^Password/)).toBeInTheDocument();
    expect(button("Continue with Google")).toBeInTheDocument();
    expect(button("Sign in with a passkey")).toBeInTheDocument();
    expect(screen.queryByRole("button", { name: "Email me a code instead" })).not.toBeInTheDocument();
    fireEvent.change(screen.getByLabelText(/^Password/), { target: { value: "pw" } });
    fireEvent.click(button("Sign in"));
    await waitFor(() => expect(onSignedIn).toHaveBeenCalled());
    expect(callsOf("sign_in_password")[0].serverUrl).toBe("https://old.example.test");
  });

  it("moves to the pairing code when the server has no account sign-in at all", async () => {
    respond("sign_in_password", { result: "pairing_only", status: null });
    setup({ builtIn: "", serverUrl: "https://old.example.test" });
    await continueWith("sam@example.test");
    fireEvent.change(await screen.findByLabelText(/^Password/), { target: { value: "pw" } });
    fireEvent.click(button("Sign in"));
    expect(await screen.findByRole("heading", { name: "Sign in with a code" })).toBeInTheDocument();
    expect(screen.getByRole("status")).toHaveTextContent("This server does not sign in with accounts yet.");
    expect((screen.getByLabelText(/Server address/) as HTMLInputElement).value).toBe("https://old.example.test");
  });
});

describe("SignInView: Google in the browser, and QR / code", () => {
  beforeEach(() => {
    resetTauriMock();
    respond("auth_options", OPTIONS);
    respond("sign_in_browser", true);
    respond("sign_in_browser_cancel", undefined);
  });
  afterEach(() => vi.useRealTimers());

  it("opens the browser for the built-in server, waits, and enters the app when it comes back", async () => {
    const { onSignedIn, notify } = setup();
    fireEvent.click(button("Advanced"));
    fireEvent.change(screen.getByLabelText(/Name for this computer/), { target: { value: " Studio Mac " } });
    fireEvent.click(await screen.findByRole("button", { name: "Continue with Google" }));
    expect(await screen.findByText(/Finish signing in in your browser/)).toBeInTheDocument();
    expect(callsOf("sign_in_browser")).toEqual([{ serverUrl: BUILT_IN, deviceName: "Studio Mac" }]);

    const status = makeStatus({ deviceName: "Studio Mac" });
    await emitEvent("signin:done", status);
    expect(onSignedIn).toHaveBeenCalledWith(status);
    expect(notify).toHaveBeenCalledWith("Signed in. Your library will sync now.", false, anyTarget);
  });

  it("puts an or line under Continue, then Google with its own G and Passkey side by side in one row (v1.6.2)", async () => {
    setup();
    const google = await screen.findByRole("button", { name: "Continue with Google" });
    const passkey = button("Sign in with a passkey");
    const row = screen.getByTestId("sign-in-alt");
    expect(row).toHaveClass("sign-in-alt");
    expect([...row.children]).toEqual([google, passkey]);
    // The "or" line sits between the email's Continue and the row.
    const or = row.previousElementSibling!;
    expect(or).toHaveClass("sign-in-or");
    expect(or).toHaveTextContent("or");
    expect(button("Continue").compareDocumentPosition(or) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    // Google's mark, unchanged: its four colours, beside the words.
    const mark = within(google).getByTestId("google-mark");
    expect([...mark.querySelectorAll("path")].map((p) => p.getAttribute("fill"))).toEqual(["#EA4335", "#4285F4", "#FBBC05", "#34A853"]);
    expect(mark).toHaveAttribute("aria-hidden", "true");
    expect(google).toHaveTextContent("Continue with Google");
    expect(passkey).toHaveTextContent("Passkey");
    expect(passkey.querySelector("svg")).not.toBeNull();
    expect(document.querySelector("[data-icon=fingerprint], .fingerprint")).toBeNull();
  });

  it("lays the row out as one line of equal buttons, the height of the others, neutral in light and dark (the stylesheet; jsdom lays nothing out)", () => {
    const css = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../styles.css"), "utf8");
    const rule = (selector: string) => css.match(new RegExp(`^${selector.replace(/[.[\]="]/g, (c) => `\\${c}`)} \\{([^}]*)\\}`, "m"))?.[1] ?? "";
    expect(rule(".sign-in-alt")).toMatch(/display: flex; flex-wrap: wrap;/);
    const buttons = rule(".sign-in-alt .btn");
    expect(buttons).toMatch(/flex: 1 1 0;/);
    expect(buttons).toMatch(/min-width: 168px;/); // two fit the 440 px card; they stack only below about 350 px
    expect(buttons).not.toMatch(/height:/); // the .btn height, like Continue
    expect(buttons).toMatch(/background: var\(--google-bg\); border-color: var\(--google-border\); color: var\(--google-text\);/);
    expect(css).toContain(":root { --google-bg: #131314; --google-border: #8e918f; --google-text: #e3e3e3; }");
    expect(css).toContain(':root[data-theme="light"] { --google-bg: #ffffff; --google-border: #747775; --google-text: #1f1f1f; }');
  });

  it("starts the browser sign-in from Passkey too", async () => {
    setup();
    fireEvent.click(await screen.findByRole("button", { name: "Sign in with a passkey" }));
    expect(await screen.findByText(/Finish signing in in your browser/)).toBeInTheDocument();
    expect(callsOf("sign_in_browser")).toEqual([{ serverUrl: BUILT_IN, deviceName: "" }]);
  });

  it("shows only what the server offers: Google alone fills the row, and neither leaves no or line", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    respond("auth_options", { ...OPTIONS, browserSignIn: false });
    setup();
    await pass(OPTIONS_AFTER_MS);
    await waitFor(() => expect(screen.queryByRole("button", { name: "Sign in with a passkey" })).not.toBeInTheDocument());
    expect(button("Continue with Google")).toBeInTheDocument();
    cleanup();
    respond("auth_options", { ...OPTIONS, google: false, browserSignIn: false });
    setup();
    await pass(OPTIONS_AFTER_MS);
    await waitFor(() => expect(screen.queryByTestId("sign-in-alt")).not.toBeInTheDocument());
    expect(document.querySelector(".sign-in-or")).toBeNull();
  });

  it("keeps waiting for an earlier sign-in's link, says why a link failed, and stops on Cancel", async () => {
    setup();
    fireEvent.click(await screen.findByRole("button", { name: "Continue with Google" }));
    await screen.findByText(/Finish signing in in your browser/);
    await emitEvent("signin:other", "This sign-in link belongs to another sign-in, so it was not used.");
    expect(screen.getByRole("alert")).toHaveTextContent("belongs to another sign-in");
    expect(screen.getByText(/Finish signing in in your browser/)).toBeInTheDocument();
    fireEvent.click(button("Cancel"));
    expect(callsOf("sign_in_browser_cancel")).toHaveLength(1);
    fireEvent.click(await screen.findByRole("button", { name: "Continue with Google" }));
    await emitEvent("signin:failed", "The browser sign-in did not finish.");
    expect(screen.getByRole("alert")).toHaveTextContent("The browser sign-in did not finish.");
  });

  it("offers a code as a small link with the built-in server, and the way back", async () => {
    respond("pair_device", makeStatus());
    const { onSignedIn } = setup();
    fireEvent.click(button("Sign in with a code"));
    expect(screen.getByRole("heading", { name: "Sign in with a code" })).toBeInTheDocument();
    // A customer reads nothing about servers; the field is under Advanced (PairingView.test.tsx).
    expect(document.body.textContent).not.toMatch(/server|ledger\.example/i);
    fireEvent.change(screen.getByLabelText(/Sign-in code/), { target: { value: "ABCD-1234" } });
    fireEvent.click(button("Sign in with code"));
    await waitFor(() => expect(onSignedIn).toHaveBeenCalled());
    expect(callsOf("pair_device")[0]).toEqual({ serverUrl: BUILT_IN, code: "ABCD-1234", deviceName: "" });
    expect(document.body.textContent).not.toMatch(/token|keychain/i);

    fireEvent.click(button("Sign in with an account instead"));
    expect(screen.getByRole("heading", { name: "Sign in to EchoLedger" })).toBeInTheDocument();
  });

  it("asks the server what it offers once its address rests, and leaves out what it does not", async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    respondWith("auth_options", ({ serverUrl }) => (serverUrl === "https://other.example.test" ? { ...OPTIONS, google: false } : OPTIONS));
    setup();
    await pass(OPTIONS_AFTER_MS);
    await waitFor(() => expect(callsOf("auth_options")).toHaveLength(1));
    expect(await screen.findByRole("button", { name: "Continue with Google" })).toBeInTheDocument();
    fireEvent.click(button("Advanced"));
    fireEvent.change(screen.getByLabelText(/Use a different server/), { target: { value: "https://other.example.test" } });
    await pass(OPTIONS_AFTER_MS);
    await waitFor(() => expect(screen.queryByRole("button", { name: "Continue with Google" })).not.toBeInTheDocument());
    expect(button("Sign in with a passkey")).toBeInTheDocument();
    expect(callsOf("auth_options").map((c) => c.serverUrl)).toEqual([BUILT_IN, "https://other.example.test"]);
  });
});
