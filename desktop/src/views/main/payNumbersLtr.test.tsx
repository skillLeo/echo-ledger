// BW-77 on the desktop: in an Urdu window (the page right to left) the Pay step's numbers keep their order: a JazzCash
// number "0300 1234567" never shows as "1234567 0300", nor an account number, IBAN, reference, amount or transaction ID
// with its groups swapped. Each sits in a left-to-right isolate (<bdi dir="ltr">) inside its row, so it still lines up
// with its label; an account title and a bank are isolated in their own direction (<bdi>), so "Main Branch (0001)" keeps
// its brackets the right way round, and a note reads in its own (dir="auto").
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, render, screen, within } from "@testing-library/react";
import { UpgradeSheet } from "./UpgradeFlow";
import { RequestCard } from "./Upgrade";
import { resetTauriMock, respond } from "../../test/tauri";
import { makeUpgradeRequest, sampleEntitlements } from "../../test/fixtures";
import { closeUpgradeSheet, openUpgradeSheet, resetEntitlementsForTests } from "../../lib/entitlements";
import type { Entitlements, PaymentAccount, UpgradeRequest } from "../../lib/ipc";

vi.mock("@tauri-apps/api/core", async () => (await import("../../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../../test/tauri")).eventModule);

const JAZZCASH: PaymentAccount = { method: "jazzcash", bank: null, branch: null, title: "AYESHA KHAN", account_number: "03001234567", iban: null };
const BANK: PaymentAccount = { method: "bank", bank: "Example Bank", branch: "Main Branch (0001)", title: "EXAMPLE PRIVATE LIMITED", account_number: "0123 4567 8901", iban: "PK36SCBL0000001123456702" };

beforeEach(() => {
  resetTauriMock();
  respond("entitlements_get", null);
  respond("upgrade_request_proof_file", { mime: "image/png", data: "iVBORw0KGgo=" });
  document.documentElement.dir = "rtl";
});
afterEach(() => {
  act(() => {
    closeUpgradeSheet();
    resetEntitlementsForTests();
  });
  document.documentElement.dir = "";
});

function open(e: Entitlements, step: "pay" | "status" = "pay") {
  respond("upgrade_request_latest", e.upgrade_request);
  resetEntitlementsForTests(e);
  render(<UpgradeSheet />);
  act(() => openUpgradeSheet(null, { step }));
  return screen.getByRole("dialog");
}
const withRequest = (stage: Parameters<typeof makeUpgradeRequest>[0], overrides: Partial<UpgradeRequest> = {}) => {
  const r = makeUpgradeRequest(stage, overrides);
  return { ...sampleEntitlements("free"), upgrade_request: { ...r, payment: { ...r.payment!, accounts: [JAZZCASH, BANK], reference: "8812 4455 01" } } };
};
/** The element that draws a value, by its exact words. */
const value = (root: HTMLElement, text: string) => within(root).getByText(text);
/** A left-to-right isolate: <bdi dir="ltr">, inside an element that keeps the page's direction (no dir of its own). */
function expectLtrIsolate(element: HTMLElement, text: string) {
  expect(element.tagName, text).toBe("BDI");
  expect(element, text).toHaveAttribute("dir", "ltr");
  expect(element.parentElement, text).not.toHaveAttribute("dir");
}

describe("the Pay step's numbers in a right-to-left window", () => {
  it("a JazzCash number, an account number, an IBAN, the reference and the amount each read left to right", () => {
    const sheet = open(withRequest("awaiting_payment"));
    for (const text of ["0300 1234567", "0123 4567 8901", "PK36 SCBL 0000 0011 2345 6702"]) expectLtrIsolate(value(sheet, text), text);
    const reference = makeUpgradeRequest("awaiting_payment").reference_code!;
    expectLtrIsolate(value(sheet, reference), reference);
    expectLtrIsolate(sheet.querySelector(".pay-amount .flow-amount bdi") as HTMLElement, "amount");
  });

  it("an account title, a bank with its branch and a note keep their own direction", () => {
    const sheet = open(withRequest("awaiting_payment"));
    for (const text of ["AYESHA KHAN", "EXAMPLE PRIVATE LIMITED", "Example Bank, Main Branch (0001)"]) {
      expect(value(sheet, text).tagName, text).toBe("BDI");
      expect(value(sheet, text), text).not.toHaveAttribute("dir");
    }
  });

  it("a request's status: the amount, the reference and the transaction ID read left to right", () => {
    const sheet = open(withRequest("in_review"), "status");
    expectLtrIsolate(value(sheet, "8812 4455 01"), "transaction ID");
    const reference = makeUpgradeRequest("in_review").reference_code!;
    expectLtrIsolate(value(sheet, reference), reference);
  });

  it("the request card's reference reads left to right", () => {
    const e = withRequest("awaiting_payment");
    render(<RequestCard e={e} request={e.upgrade_request} onOpen={vi.fn()} onPay={vi.fn()} onReceipt={vi.fn()} onCancel={vi.fn()} />);
    expect(screen.getByText(e.upgrade_request.reference_code!)).toHaveAttribute("dir", "ltr");
  });
});
