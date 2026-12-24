// A toast's words in an Urdu window: the core's own English sentences (an "app:error", as the sign-in screen's "signed
// out on the server") are said in Urdu when the catalogue has them, and every line reads in its own direction, so an
// English one keeps its full stop at its end. Both toasts: the sign-in screen's (Notice) and the new design's.
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { act, cleanup, render, screen } from "@testing-library/react";
import { Notice } from "./Notice";
import { AppToastV2 } from "../v2/shell/AppToast";
import { resetLanguageForTests, setLanguage } from "../i18n";

const SIGNED_OUT = "This computer was signed out on the server. Sign in again to upload.";
const SIGNED_OUT_UR = "یہ کمپیوٹر سرور پر سائن آؤٹ ہو گیا۔ اپ لوڈ کے لیے دوبارہ سائن اِن کریں۔";
const UNKNOWN = "Network error: could not connect to the server";
const urdu = () => act(() => setLanguage("ur", { root: false }));

beforeEach(() => resetLanguageForTests());
afterEach(() => {
  cleanup();
  resetLanguageForTests();
});

const notice = (text: string) => render(<Notice kind="toast" role="alert" onDismiss={vi.fn()}>{text}</Notice>);
const appToast = (text: string) => render(<AppToastV2 message={{ id: 1, text, error: true }} onClose={() => undefined} duration={() => 0} />);

describe("the sign-in screen's toast (Notice)", () => {
  it("in Urdu: the core's sentence in Urdu, right to left, and its close button named in Urdu", async () => {
    await urdu();
    notice(SIGNED_OUT);
    const words = screen.getByText(SIGNED_OUT_UR);
    expect(words).toHaveAttribute("dir", "rtl");
    expect(screen.getByRole("button", { name: "ہٹا دیں" })).toHaveAttribute("title", "ہٹا دیں (Esc)");
  });

  it("in Urdu, a line the catalogue lacks stays as written and reads left to right by its own letters", async () => {
    await urdu();
    notice(UNKNOWN);
    expect(screen.getByText(UNKNOWN)).toHaveAttribute("dir", "ltr");
  });

  it("in English: the words as written", () => {
    notice(SIGNED_OUT);
    expect(screen.getByText(SIGNED_OUT)).toHaveAttribute("dir", "auto");
    expect(screen.getByRole("button", { name: "Dismiss" })).toBeInTheDocument();
  });
});

describe("the new design's toast (AppToastV2)", () => {
  it("in Urdu: the core's sentence in Urdu, right to left", async () => {
    await urdu();
    appToast(SIGNED_OUT);
    expect(screen.getByText(SIGNED_OUT_UR)).toHaveAttribute("dir", "rtl");
  });

  it("in Urdu, a line the catalogue lacks stays as written, by its own letters", async () => {
    await urdu();
    appToast(UNKNOWN);
    expect(screen.getByText(UNKNOWN)).toHaveAttribute("dir", "ltr");
  });
});
