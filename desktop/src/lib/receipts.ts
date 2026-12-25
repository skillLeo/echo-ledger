// The receipts of a payment (docs/API.md "Payment receipts") as the upgrade sheet checks them before anything is sent;
// the core checks the bytes again (src-tauri/src/receipts.rs, the authority) and refuses in the same sentences. Each
// sentence is its English here, the catalogue's key: the sheet says it with t() where it shows it, whether it came from
// here or from the core, and tells which one it is by the English (no "Try again" for a file that can't be sent).
// runtimeKeys.test.ts keeps these the core's own and every one of them in Urdu.

/** The most files one round sends (a round is the first send, then each new receipt staff ask for). */
export const ROUND_MAX = 3;
export const MAX_BYTES = 5 * 1024 * 1024;
const ACCEPTS = ["image/jpeg", "image/png", "image/webp", "application/pdf"];
const EXTENSIONS = /\.(jpe?g|png|webp|pdf)$/i;

export const TOO_LARGE = "This file is over 5 MB. Try a screenshot instead.";
export const WRONG_TYPE = "Send a screenshot or photo (JPEG, PNG or WebP) or a PDF.";
export const ROUND_FULL = "You can add up to 3 files at a time. Remove one to add another.";
export const NO_PROOF = "Add a screenshot, or type the transaction ID.";
export const REFERENCE_SHAPE = "A transaction ID is 4 to 64 letters or numbers. Spaces and . _ / # - are fine too.";

const REFERENCE = /^[A-Za-z0-9 ._/#-]{4,64}$/;
/** Whether a typed transaction ID can be one (none typed is fine). */
export const referenceFine = (reference: string): boolean => reference === "" || REFERENCE.test(reference);

/** Whether a picked or pasted file can be a receipt; the reason when it can't (the core checks the bytes again). */
export function receiptProblem(file: { name: string; type?: string; size?: number }): string | null {
  if (typeof file.size === "number" && file.size > MAX_BYTES) return TOO_LARGE;
  if (file.type ? !ACCEPTS.includes(file.type) : !EXTENSIONS.test(file.name)) return WRONG_TYPE;
  return null;
}
