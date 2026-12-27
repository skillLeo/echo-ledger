import { describe, expect, it } from "vitest";
import { PRIVACY, type PrivacyKind } from "./frame/privacy";
import { beforeLive } from "./pages/live";
import type { Agreed, Proof } from "./store/events";
import type { CallView } from "./store/lineStore";
import { callState } from "./store/testCall";
import { callFor, tileOf } from "./strip";

const KINDS = Object.keys(PRIVACY) as PrivacyKind[];
const rule = { kind: "rule", rule_id: "r-1", text: "Never below 4,000" } as Proof;
const said = { kind: "call", recording_id: "r-1", start_ms: 0, end_ms: 1, quote: "Yes", quote_lang: "en", said_by: "them", at: "2026-12-01T10:00:00+03:00", playable: true } as Proof;
const names = { en: "Website", ar: "الموقع", ur: "ویب سائٹ" };
const deal = (proof: Proof[]): CallView => ({
  state: { ...callState, state: "before" },
  agreed: { state: "none", items: [{ id: "a-1", topic: { id: "website", kind: "price", names }, deal: { value: { kind: "amount", value: 4000, unit: "SAR" }, proof } }] } as unknown as Agreed,
});

describe("a value that rests on a rule of our user", () => {
  it("stands nowhere in a window that others may see: not on the page before a call, not in the tiles", () => {
    for (const privacy of KINDS) {
      const call = callFor(deal([rule]), privacy);
      const isPrivate = privacy === "private";
      expect(call.agreed!.items.length, privacy).toBe(isPrivate ? 1 : 0);
      expect(JSON.stringify(beforeLive(call, "en")).includes("4,000"), privacy).toBe(isPrivate);
      expect(call.agreed!.items.some((item) => JSON.stringify(tileOf(item, "en", "James")).includes("4,000")), privacy).toBe(isPrivate);
    }
  });

  it("keeps what somebody said as well, without the rule, and changes nothing where there is none", () => {
    for (const privacy of KINDS.filter((kind) => kind !== "private")) {
      expect(callFor(deal([rule, said]), privacy).agreed!.items[0].deal!.proof, privacy).toEqual([said]);
      const plain = deal([said]);
      expect(callFor(plain, privacy), privacy).toBe(plain);
    }
  });
});
