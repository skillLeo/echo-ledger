// The upgrade sheet in an Urdu window: each of its four steps (choose a plan, pay, send the receipt, the request's
// status), its dialogs and its problems say and show nothing in English but what is a name everywhere: a plan's, a
// payment app's, a file format's, the person's and the bank's own data. English itself is UpgradeFlow.test.tsx's.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, fireEvent, render, screen, waitFor, within } from "@testing-library/react";
import { UpgradeSheet } from "./UpgradeFlow";
import { PlanUsagePage } from "./Upgrade";
import { ConfirmHost } from "./ConfirmHost";
import { fail, flushAsync, resetTauriMock, respond, respondWith } from "../../test/tauri";
import { makeUpgradeRequest, sampleEntitlements } from "../../test/fixtures";
import { closeUpgradeSheet, openUpgradeSheet, resetEntitlementsForTests } from "../../lib/entitlements";
import type { Entitlements, PaymentAccount, Proof, UpgradeRequest } from "../../lib/ipc";
import { FSI, PDI, resetLanguageForTests, setLanguage, stripIsolates } from "../../i18n";
import ur from "../../i18n/ur.json";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const iso = (value: string | number) => `${FSI}${value}${PDI}`;

/** Names in every language: the plans, the payment apps, the file formats, rupees and what a receipt has printed on it. */
const NAMES = [
  "Free", "Pro", "Business", "EchoLedger", "JazzCash", "Easypaisa", "NayaPay", "SadaPay", "JPEG", "PNG", "WebP", "PDF", "MB", "Rs", "IBAN",
  "Transaction ID", "TID", "Reference no.", "ID",
];
/** The fixture's own data: accounts, codes and file names. */
const DATA = [
  "AYESHA KHAN", "EXAMPLE PRIVATE LIMITED", "Example Bank", "Main Branch (0001)", "PK36 SCBL 0000 0011 2345 6702", "EL-DZJRSB", "EL-PNKCVM", "EL-RQ5ATA", "EL-M7CCQG",
  "FT2611097781", "SAVE50", "receipt.png", "statement.pdf", "notes.docx",
];

/** Every word a part shows or says: its text, and its labels, titles, placeholders and pictures' names. */
function wordsOf(root: Element): string[] {
  const out: string[] = [];
  const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  for (let node = walker.nextNode(); node; node = walker.nextNode()) if (node.textContent?.trim()) out.push(node.textContent.trim());
  for (const element of [root, ...root.querySelectorAll("*")]) {
    for (const name of ["aria-label", "aria-description", "aria-valuetext", "title", "placeholder", "alt"]) {
      const value = element.getAttribute(name)?.trim();
      if (value) out.push(value);
    }
  }
  return out;
}
/** The words of `root` that still have Latin letters once the names, the data and `also` are taken out. */
function englishIn(root: Element, also: readonly string[] = []): string[] {
  const kept = [...NAMES, ...DATA, ...also].sort((a, b) => b.length - a.length);
  // A name only where it stands as a word of its own ("Pro", never the start of "Promo code").
  const whole = kept.map((name) => new RegExp(`(?<![A-Za-z])${name.replace(/[.*+?^${}()|[\]\\]/g, "\\$&")}(?![A-Za-z])`, "g"));
  return wordsOf(root).filter((words) => /[A-Za-z]/.test(whole.reduce((rest, name) => rest.replace(name, ""), stripIsolates(words))));
}
/** Nothing English, and Urdu there (an empty sheet would pass the first alone). */
function expectUrdu(root: Element, also: readonly string[] = []) {
  expect(englishIn(root, also)).toEqual([]);
  expect(wordsOf(root).filter((words) => /[\u0600-\u06FF]/.test(words)).length).toBeGreaterThan(3);
}

const JAZZCASH: PaymentAccount = { method: "jazzcash", bank: null, branch: null, title: "AYESHA KHAN", account_number: "03001234567", iban: null };
type Stage = Parameters<typeof makeUpgradeRequest>[0];
/** Free (or Pro) with a request at `stage`; the plans' lines are the app's own (the server sends no highlights). */
function account(plan: "free" | "pro" | "business" = "free", request: UpgradeRequest | null = null): Entitlements {
  const e = sampleEntitlements(plan);
  return { ...e, plans: e.plans.map((p) => ({ ...p, highlights: [] })), upgrade_request: request };
}
const at = (stage: Stage, payment: Partial<NonNullable<UpgradeRequest["payment"]>> = {}, overrides: Partial<UpgradeRequest> = {}) => {
  const r = makeUpgradeRequest(stage, overrides);
  return account("free", { ...r, payment: { ...r.payment!, ...payment } });
};
const proof = (id: string, overrides: Partial<Proof> = {}): Proof =>
  ({ id, kind: "image", mime: "image/webp", name: "receipt.png", bytes: 1834000, width: 600, height: 300, created_at: "2026-11-09T16:40:00Z", locked: false, ...overrides });

/** The sheet, opened in Urdu; the answer finds it as it is now. */
async function open(e: Entitlements, options: Parameters<typeof openUpgradeSheet>[1] = {}, feature: string | null = null) {
  respond("upgrade_request_latest", e.upgrade_request);
  resetEntitlementsForTests(e);
  await act(() => setLanguage("ur", { root: false }));
  render(<><UpgradeSheet /><ConfirmHost /></>);
  act(() => openUpgradeSheet(feature, options));
  await act(flushAsync);
  return () => screen.getByRole("dialog");
}
const button = (root: HTMLElement, name: string | RegExp) => within(root).getByRole("button", { name });

beforeEach(() => {
  resetTauriMock();
  resetLanguageForTests();
  respond("entitlements_get", null);
  respond("upgrade_request_proof_file", { mime: "image/png", data: "iVBORw0KGgo=" });
  URL.createObjectURL = vi.fn(() => "blob:receipt");
  URL.revokeObjectURL = vi.fn();
});
afterEach(() => {
  act(() => {
    closeUpgradeSheet();
    resetEntitlementsForTests();
  });
  cleanup();
  resetLanguageForTests();
});

describe("the finder", () => {
  it("finds English in a text, a name and a placeholder, and lets the names and the data through", () => {
    const { container } = render(<div>
      <p>Pro کی ادائیگی</p><p>Promo code</p><button type="button" aria-label="Copy amount">رقم</button><input placeholder="For example" readOnly value="" /><b>Example Bank, Main Branch (0001)</b>
    </div>);
    expect(englishIn(container)).toEqual(["Promo code", "Copy amount", "For example"]);
  });
});

describe("step 1, choosing a plan, in Urdu", () => {
  it("from Free: the plans with the app's lines and prices, the note and what comes next", async () => {
    const sheet = await open(account());
    expect(sheet()).toHaveAccessibleName("اپ گریڈ");
    expect(sheet()).toHaveTextContent(`آپ ${iso("Free")} پر ہیں۔`);
    expect(button(sheet(), `${iso("Pro")} کی درخواست کریں`)).toHaveClass("primary");
    expect(within(sheet()).getByLabelText("ہماری ٹیم کے لیے نوٹ (اختیاری)")).toHaveAttribute("dir", "rtl");
    expect(within(sheet()).getByRole("radio", { name: /^\u2068Business/ })).toHaveTextContent(`زیادہ سے زیادہ ${iso(10)} افراد کی ٹیم`);
    expectUrdu(sheet());
  });

  it("for a locked feature, from Pro with its days left, and with no plan above", async () => {
    const feature = await open(account(), {}, "live_translate");
    expect(feature()).toHaveTextContent(`${iso("لائیو ترجمہ")}، ${iso("Business")} میں ہے۔ آپ ${iso("Free")} پر ہیں۔`);
    expectUrdu(feature());
    cleanup();
    const pro = await open(account("pro"));
    expect(pro()).toHaveTextContent(`${iso("Business")} ہماری طرف سے ادائیگی منظور ہونے پر شروع ہو گا۔ ${iso("Pro")} کے بچے ہوئے دن واپس نہیں ہوتے۔`);
    expectUrdu(pro());
    cleanup();
    const top = await open(account("business"));
    expect(top()).toHaveTextContent("چننے کے لیے آپ کے پلان سے بڑا کوئی پلان نہیں۔");
    expectUrdu(top());
    cleanup();
    const unknown = account();
    const none = await open({ ...unknown, plan: null, plans: unknown.plans.map((p) => ({ ...p, price: null, price_pkr: null, price_text: null })) });
    expect(none()).toHaveTextContent("آپ اپنے پلان پر ہیں۔");
    expect(within(none()).getByRole("radio", { checked: true })).toHaveAccessibleName(`${iso("Pro")}، ${iso("قیمت مقرر نہیں")}، منتخب`);
    expectUrdu(none());
  });

  it("a promo code: the field, a code for another plan, one we don't know, one that fits, and one that is free", async () => {
    let answer: unknown = { result: "invalid", message: "x" };
    respondWith("promo_code_check", () => answer);
    const sheet = await open(account());
    fireEvent.click(button(sheet(), /^پرومو کوڈ/));
    const apply = async () => {
      fireEvent.change(within(sheet()).getByLabelText("کوڈ"), { target: { value: "SAVE50" } });
      expectUrdu(sheet());
      fireEvent.click(button(sheet(), "لگائیں"));
      await act(flushAsync);
      expectUrdu(sheet());
    };
    await apply();
    expect(within(sheet()).getByRole("alert")).toHaveTextContent("ہم یہ کوڈ نہیں پہچانتے، یا یہ اب استعمال نہیں ہو سکتا۔ ہجے چیک کریں۔");
    answer = { result: "other_plan", plan: "business", message: "This code is for Business." };
    await apply();
    expect(within(sheet()).getByRole("alert")).toHaveTextContent(`یہ کوڈ ${iso("Business")} کے لیے ہے۔`);
    const check = { code: "SAVE50", plan: "pro", plan_name: "Pro", percent: 50, price: "Rs 2,999 a month", final_price: "Rs 1,500 a month", free: false, months: 3 };
    answer = { result: "valid", check };
    await apply();
    expect(within(sheet()).getByText(`${iso("SAVE50")}: ${iso("Pro")} پر ${iso(3)} مہینوں کے لیے ${iso(50)}% رعایت`)).toBeInTheDocument();
    expect(sheet()).toHaveTextContent("پہلے مہینے کے لیے");
    // Its code is a value on the row, left to right.
    expect(within(sheet()).getByText("SAVE50")).toHaveAttribute("dir", "ltr");
    fireEvent.click(button(sheet(), /^پرومو کوڈ/));
    answer = { result: "valid", check: { ...check, percent: 100, final_price: "Rs 0", free: true, months: 1 } };
    await apply();
    expect(button(sheet(), `${iso("Pro")} آن کریں`)).toBeEnabled();
    expect(within(sheet()).getByText(`${iso("SAVE50")}: ${iso("Pro")} پر ${iso(1)} مہینے کے لیے ${iso(100)}% رعایت`)).toBeInTheDocument();
  });

  it("a refusal the core says is said in Urdu; one only the server wrote stays its own, left to right", async () => {
    fail("upgrade_request_create", "This plan isn't available right now. Please choose another.");
    const sheet = await open(account());
    const send = async () => {
      fireEvent.click(button(sheet(), `${iso("Pro")} کی درخواست کریں`));
      await act(flushAsync);
      return within(sheet()).getByRole("alert");
    };
    const known = await send();
    expect(known).toHaveTextContent("یہ پلان ابھی دستیاب نہیں۔ براہِ کرم کوئی اور چنیں۔");
    expect(known).toHaveAttribute("dir", "rtl");
    fail("upgrade_request_create", "Our card partner is closed today.");
    const own = await send();
    expect(own).toHaveTextContent("Our card partner is closed today.");
    expect(own).toHaveAttribute("dir", "ltr");
    expectUrdu(sheet(), ["Our card partner is closed today."]);
  });

  it("asks before closing with something typed", async () => {
    const sheet = await open(account());
    fireEvent.change(within(sheet()).getByLabelText("ہماری ٹیم کے لیے نوٹ (اختیاری)"), { target: { value: "عائشہ کے نام" } });
    fireEvent.click(button(sheet(), "بند کریں"));
    const question = await screen.findByRole("alertdialog", { name: "بھیجے بغیر بند کریں؟" });
    expect(question).toHaveTextContent("آپ نے یہاں جو لکھا ہے وہ محفوظ نہیں رہے گا۔");
    expectUrdu(question);
  });

  it("shows the lines the server wrote for a plan as they came, each in its own direction", async () => {
    const sheet = await open(sampleEntitlements("free"));
    expect(within(sheet()).getByText("A team of up to 10 people")).toHaveAttribute("dir", "ltr");
  });
});

describe("step 2, paying, in Urdu", () => {
  it("by bank and by JazzCash: the amount, every row and its copy button, the lines and the server's own note", async () => {
    const accounts = makeUpgradeRequest("awaiting_payment").payment!.accounts;
    const sheet = await open(at("awaiting_payment", { accounts: [...accounts, JAZZCASH] }), { step: "pay" });
    expect(sheet()).toHaveAccessibleName(`${iso("Pro")} کی ادائیگی`);
    expect(within(sheet()).getAllByRole("heading", { level: 3 }).map((h) => h.textContent)).toEqual(["بینک ٹرانسفر سے ادائیگی", "\u200FJazzCash سے ادائیگی", "حوالہ"]);
    for (const name of ["رقم کاپی کریں", "اکاؤنٹ ٹائٹل کاپی کریں", "اکاؤنٹ نمبر کاپی کریں", "IBAN کاپی کریں", "بینک کاپی کریں", "اکاؤنٹ کا نام کاپی کریں", "JazzCash نمبر کاپی کریں", "حوالہ کاپی کریں"]) {
      expect(button(sheet(), name), name).toBeInTheDocument();
    }
    expect(within(sheet()).getByTestId("payment-note")).toHaveTextContent(`ٹرانسفر کے نوٹ میں ${iso("EL-DZJRSB")} لکھیں۔`);
    expect(sheet()).toHaveTextContent(`اس پر ${iso("EXAMPLE PRIVATE LIMITED")} لکھا ہونا چاہیے۔`);
    expectUrdu(sheet());
    Object.defineProperty(navigator, "clipboard", { configurable: true, value: { writeText: () => Promise.resolve() } });
    fireEvent.click(button(sheet(), "بینک کاپی کریں"));
    await waitFor(() => expect(within(sheet()).getByText("کاپی ہو گیا")).toBeInTheDocument());
    expectUrdu(sheet());
  });

  it("by JazzCash alone, by the bank alone, and with no account yet; staff's note stays as written", async () => {
    const jazz = await open(at("awaiting_payment", { accounts: [JAZZCASH], note: "Call Sara before you pay." }), { step: "pay" });
    expect(within(jazz()).getByRole("region", { name: "ادائیگی کریں" })).toHaveTextContent("JazzCash نمبر");
    expect(within(jazz()).getByTestId("payment-note")).toHaveTextContent("Call Sara before you pay.");
    expect(within(jazz()).getByTestId("payment-note")).toHaveAttribute("dir", "auto");
    expectUrdu(jazz(), ["Call Sara before you pay."]);
    cleanup();
    expectUrdu((await open(at("awaiting_payment"), { step: "pay" }))());
    cleanup();
    const none = await open(at("awaiting_payment", { accounts: [], note: null }, { payment_instructions: null }), { step: "pay" });
    expect(within(none()).getByTestId("payment-note")).toHaveTextContent("ہم آپ کو اپنے بینک کی تفصیلات ای میل کریں گے۔");
    expectUrdu(none());
    cleanup();
    // The receipt is being checked: the details to read again, and Back.
    const later = await open(at("in_review"), { step: "pay" });
    expect(button(later(), "پیچھے")).toBeInTheDocument();
    expectUrdu(later());
  });
});

describe("step 3, sending the receipt, in Urdu", () => {
  it("empty, then with a picture, a PDF, a file that can't be sent and one the server refused", async () => {
    respond("upgrade_receipt_pick", ["/a/notes.docx", "/a/receipt.png", "/a/statement.pdf"]);
    respondWith("upgrade_request_proof", ({ path }) => (String(path).endsWith(".pdf") ? Promise.reject("This PDF has a password. Please add a screenshot of the receipt instead.") : proof("P1")));
    const sheet = await open(at("awaiting_payment", { proofs: [proof("P0", { kind: "pdf", name: "statement.pdf" })] }), { step: "receipt" });
    expect(sheet()).toHaveAccessibleName("رسید بھیجیں");
    expect(within(sheet()).getByLabelText(/^کس اکاؤنٹ سے ادا کیا \(اختیاری\)/)).toHaveAttribute("dir", "rtl");
    expectUrdu(sheet());
    fireEvent.click(button(sheet(), "فائل چنیں…"));
    await waitFor(() => expect(within(sheet()).getAllByTestId("receipt-tile")).toHaveLength(4));
    await act(flushAsync);
    const tiles = within(sheet()).getAllByTestId("receipt-tile");
    expect(tiles.map((tile) => stripIsolates(tile.getAttribute("aria-label")!)).sort()).toEqual([
      "4 میں سے رسید 1، PDF، ہٹائیں", "4 میں سے رسید 2، تصویر، ہٹائیں", "4 میں سے رسید 3، تصویر، ہٹائیں", "4 میں سے رسید 4، PDF، ہٹائیں",
    ]);
    expect(sheet()).toHaveTextContent("اسکرین شاٹ یا تصویر (JPEG، PNG یا WebP) یا PDF بھیجیں۔");
    expect(sheet()).toHaveTextContent("اس PDF پر پاس ورڈ ہے۔ براہِ کرم اس کی جگہ رسید کا اسکرین شاٹ شامل کریں۔");
    // Only what may work a second time offers it.
    expect(within(sheet()).getAllByRole("button", { name: "دوبارہ کوشش کریں" })).toHaveLength(1);
    // A size and a file's name read left to right.
    expect(within(sheet()).getByText("1.7 MB")).toHaveAttribute("dir", "ltr");
    expect(within(sheet()).getAllByText("statement.pdf")[0]).toHaveAttribute("dir", "auto");
    expectUrdu(sheet());
  });

  it("too many files, a file being sent and a picture pasted without a name", async () => {
    respond("upgrade_receipt_pick", ["/a/receipt.png", "/a/receipt.png"]);
    respondWith("upgrade_request_proof", () => new Promise(() => undefined));
    respondWith("upgrade_request_proof_data", () => new Promise(() => undefined));
    const sheet = await open(at("awaiting_payment", { proofs: [proof("A")] }), { step: "receipt" });
    const paste = new Event("paste", { bubbles: true, cancelable: true }) as Event & { clipboardData: unknown };
    paste.clipboardData = { files: [new File([new Uint8Array([37, 80, 68, 70])], "", { type: "application/pdf" })] };
    await act(async () => { document.dispatchEvent(paste); });
    expect(within(sheet()).getByText("پیسٹ کی گئی رسید.png")).toBeInTheDocument();
    fireEvent.click(button(sheet(), "فائل چنیں…"));
    expect(await within(sheet()).findByRole("alert")).toHaveTextContent("ایک وقت میں زیادہ سے زیادہ 3 فائلیں۔ نئی کے لیے ایک ہٹائیں۔");
    expect(within(sheet()).getAllByText("بھیجا جا رہا ہے…").length).toBeGreaterThan(0);
    // The pasted file's name ends in its format, as a file's does.
    expectUrdu(sheet(), ["png"]);
  });

  it("a new round: staff's words as written, the receipts already sent with their day, and a refusal", async () => {
    fail("upgrade_request_paid", "A transaction ID is 4 to 64 letters or numbers. Spaces and . _ / # - are fine too.");
    const note = makeUpgradeRequest("needs_receipt").payment!.proof_request!.note!;
    const sheet = await open(at("needs_receipt"), { step: "receipt" });
    expect(within(sheet()).getByText(note)).toHaveAttribute("dir", "auto");
    expect(within(sheet()).getAllByTestId("receipt-tile")[0]).toHaveTextContent(/کو بھیجی$/);
    fireEvent.change(within(sheet()).getByLabelText(/^ٹرانزیکشن ID \(اختیاری\)/), { target: { value: "TID 12345" } });
    fireEvent.click(button(sheet(), "رسید بھیجیں"));
    await act(flushAsync);
    expect(within(sheet()).getByRole("alert")).toHaveTextContent("ٹرانزیکشن ID میں 4 سے 64 حروف یا نمبر ہوتے ہیں۔");
    expectUrdu(sheet(), [note]);
  });
});

describe("step 4, the request's status, in Urdu", () => {
  const STAGES: readonly (readonly [Stage, string, number])[] = [
    ["awaiting_payment", "ادائیگی کا انتظار", 4], ["in_review", "جانچ میں", 4], ["needs_receipt", "کارروائی درکار", 5], ["declined", "منظور نہیں", 3], ["cancelled", "آپ نے منسوخ کی", 3], ["approved", "منظور", 4],
  ];
  it.each(STAGES)("%s: the card, the progress and the details", async (stage, words, steps) => {
    const request = makeUpgradeRequest(stage, { promo_code: "SAVE50" });
    const sheet = await open(account("free", request), { step: "status" });
    expect(sheet()).toHaveAccessibleName(`${iso("Pro")} کی درخواست`);
    expect(sheet()).toHaveTextContent(words);
    expect(within(within(sheet()).getByRole("list", { name: "پیش رفت" })).getAllByRole("listitem")).toHaveLength(steps);
    expect(within(sheet()).getByRole("region", { name: "تفصیلات" })).toHaveTextContent(`پلان${iso("Pro")}، 1 مہینہ`);
    const staff = [request.payment?.proof_request?.note, request.reply].filter((s): s is string => !!s);
    expectUrdu(sheet(), staff);
  });

  it("reads its steps with their state and day, and staff's note in its own direction beside the day", async () => {
    const sheet = await open(at("needs_receipt"), { step: "status" });
    const steps = within(within(sheet()).getByRole("list", { name: "پیش رفت" })).getAllByRole("listitem");
    expect(steps.map((s) => stripIsolates(s.getAttribute("aria-label")!).split("، ").slice(0, 2).join("، "))).toEqual([
      "درخواست کی، مکمل", "رسید بھیجی، مکمل", "نئی رسید مانگی گئی، جاری", "ہماری ٹیم نے دیکھا، ابھی نہیں", "Pro آن، ابھی نہیں",
    ]);
    expect(steps[2].querySelector(".muted")!.textContent).toContain(iso(makeUpgradeRequest("needs_receipt").payment!.proof_request!.note!));
  });

  it("asks before it cancels, and says in Urdu why it couldn't", async () => {
    fail("upgrade_request_cancel", "This request has already been decided.");
    const sheet = await open(at("awaiting_payment"), { step: "status" });
    fireEvent.click(button(sheet(), "درخواست منسوخ کریں"));
    const question = screen.getByRole("alertdialog", { name: "یہ درخواست منسوخ کریں؟" });
    fireEvent.click(button(question, "درخواست منسوخ کریں"));
    expect(await within(question).findByRole("alert")).toHaveTextContent("اس درخواست کا فیصلہ ہو چکا ہے۔");
    expectUrdu(question);
  });

  it("a plan switched on at once by a code: until when", async () => {
    respond("upgrade_request_create", { ...makeUpgradeRequest("approved"), approved_plan: "pro", approved_until: "2026-12-09T10:00:00Z" });
    respond("entitlements_get", account("pro"));
    const sheet = await open(account());
    fireEvent.click(button(sheet(), `${iso("Pro")} کی درخواست کریں`));
    expect(await screen.findByRole("dialog", { name: `آپ ${iso("Pro")} پر ہیں` })).toHaveTextContent(/^.*شکریہ۔/);
    expect(englishIn(sheet())).toEqual([]);
  });
});

describe("what the person says", () => {
  it("fits a woman and a man: no button or tick box speaks as a man", () => {
    // "I do", "I have done" and "I will" as only a man says them. The sample call's line is one person's own words.
    const asAMan = /(?:تا|گیا|چکا|رہا) ہوں|وں گا(?![\u0621-\u064A\u0671-\u06D3])/;
    const lines = Object.entries(ur as Record<string, string>).filter(([, urdu]) => asAMan.test(urdu)).map(([english]) => english);
    expect(lines).toEqual(["I'll send them by Friday, no problem."]);
    expect((ur as Record<string, string>)["I'll pay later"]).toBe("بعد میں ادائیگی کریں");
  });
});

describe("beside the sheet", () => {
  it("classic's Plan & usage, still English, keeps its request's card in English in an Urdu window", async () => {
    await act(() => setLanguage("ur", { root: false }));
    const e = at("awaiting_payment");
    resetEntitlementsForTests(e);
    respond("upgrade_request_latest", e.upgrade_request);
    render(<PlanUsagePage e={e} role="owner" workspace="Acme" onKey={vi.fn()} />);
    await act(flushAsync);
    const card = screen.getByTestId("upgrade-request");
    expect(card).toHaveTextContent("Pro requestedWaiting for paymentSend Rs 2,999 to the account shown in Payment details (bank transfer or JazzCash), then add a screenshot of the receipt. Reference EL-DZJRSB.");
    expect(wordsOf(card).filter((words) => /[\u0600-\u06FF]/.test(words))).toEqual([]);
  });
});
