import { beforeEach, describe, expect, it, vi } from "vitest";
import { act, renderHook } from "@testing-library/react";
import { PAID_FEATURES, allFeatures, badgeText, featureWords, featuresSummary, forgetEntitlements, freeLine, isLocked, lowestPlan, needsOwnKey, offeredFreeLine, pendingRequest, planName, refreshEntitlements, refreshUpgradeRequest, resetEntitlementsForTests, useEntitlements } from "./entitlements";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { FEATURE_REGISTRY, makeEntitlements, sampleEntitlements } from "../test/fixtures";
import { callsOf, fail, resetTauriMock, respond, respondWith } from "../test/tauri";
import { resetLanguageForTests, setLanguage } from "../i18n";

vi.mock("@tauri-apps/api/core", async () => (await import("../test/tauri")).coreModule);
vi.mock("@tauri-apps/api/event", async () => (await import("../test/tauri")).eventModule);

describe("what the plan allows (v1.6)", () => {
  it("locks only what the answer names as off; an older server locks nothing", () => {
    const e = makeEntitlements();
    expect(isLocked(e, "views")).toBe(true);
    expect(isLocked(e, "record")).toBe(false);
    expect(isLocked(e, "something_new")).toBe(false);
    expect(isLocked(null, "views")).toBe(false);
    expect(isLocked(undefined, "views")).toBe(false);
    expect(needsOwnKey(e)).toBe(true);
    expect(needsOwnKey({ ...e, features: { ...e.features, platform_transcription: { ...e.features.platform_transcription, enabled: true } } })).toBe(false);
  });

  it("finds the lowest plan with the feature and writes its one badge", () => {
    const e = makeEntitlements();
    expect(lowestPlan(e, "views")?.name).toBe("Pro");
    expect(lowestPlan(e, "live_translate")?.color).toBe("#0f766e");
    expect(badgeText(lowestPlan(e, "views")!)).toBe("Pro");
    expect(badgeText(lowestPlan(e, "views")!)).not.toMatch(/✦|[A-Z]{3}/);
    expect(badgeText(lowestPlan(e, "ai_notes")!)).toBe("Business");
    // A lowest plan that is not on offer still gets a badge from its key; its stand-in has no name of its own, so
    // planName decides how the key reads.
    const offerless = makeEntitlements({ plans: [] });
    expect(badgeText(lowestPlan(offerless, "views")!)).toBe("Pro");
    expect(lowestPlan(offerless, "views")?.name).toBe("");
    expect(planName(lowestPlan(offerless, "live_translate"))).toBe("Business");
    expect(lowestPlan(offerless, "record")).toBeNull();
  });

  it("uses the server's words for a feature, else the app's", () => {
    const e = makeEntitlements();
    expect(featureWords(e, "views")).toEqual({ name: "Transcript views", description: "Read any transcript in Roman Urdu, English or Urdu script." });
    expect(featureWords(e, "screen_moments").name).toBe("Screen moments");
    expect(featureWords(e, "screen_moments").description).toMatch(/meeting's screen/);
    expect(featureWords(e, "brand_new_thing").name).toBe("Brand new thing");
  });

  it("knows a pending request from a decided one", () => {
    const request = { id: "01JF", plan: "pro", status: "pending", message: null, payment_instructions: null, created_at: null, decided_at: null, reply: null };
    expect(pendingRequest(makeEntitlements({ upgrade_request: request }))).toEqual(request);
    expect(pendingRequest(makeEntitlements({ upgrade_request: { ...request, status: "declined" } }))).toBeNull();
    expect(pendingRequest(null)).toBeNull();
  });
});

describe("a free plan's line, as the web says it (UpgradeFlow::freeLine)", () => {
  it("says its minutes when EchoLedger makes the transcripts, else the person's own Groq key, in Urdu too", async () => {
    expect(freeLine(true, 120, "en")).toBe("120 transcription minutes a month, free.");
    expect(freeLine(true, 1200, "en")).toBe("1,200 transcription minutes a month, free.");
    await setLanguage("ur", { root: false });
    try {
      expect(freeLine(true, 120)).toContain("ٹرانسکرپشن منٹ ہر مہینے، مفت");
      expect(freeLine(true, 120, "en")).toBe("120 transcription minutes a month, free.");
    } finally {
      resetLanguageForTests();
    }
    for (const [platform, minutes] of [[false, 120], [true, 0], [true, null], [true, undefined]] as const) {
      expect(freeLine(platform, minutes, "en")).toBe("Transcripts use your own free Groq key.");
    }
    expect(offeredFreeLine({ features: ["platform_transcription"], limits: { monthly_minutes: 120 } }, "en")).toBe("120 transcription minutes a month, free.");
    expect(offeredFreeLine({ features: [], limits: { monthly_minutes: 120 } }, "en")).toBe("Transcripts use your own free Groq key.");
  });
});

describe("reading the entitlements", () => {
  beforeEach(() => {
    resetTauriMock();
    resetEntitlementsForTests();
  });

  it("reads once at a time, keeps the last answer when offline, and reads none from an older server", async () => {
    const { result } = renderHook(() => useEntitlements());
    expect(result.current).toBeUndefined();
    respond("entitlements_get", makeEntitlements());
    await act(async () => {
      await Promise.all([refreshEntitlements(), refreshEntitlements()]);
    });
    expect(callsOf("entitlements_get")).toHaveLength(1);
    expect(result.current?.plan?.key).toBe("free");

    fail("entitlements_get", "Network error");
    await act(() => refreshEntitlements());
    expect(result.current?.plan?.key).toBe("free");

    respond("entitlements_get", null);
    await act(() => refreshEntitlements());
    expect(result.current).toBeNull();
    act(() => forgetEntitlements());
    expect(result.current).toBeUndefined();
  });

  it("a plan asked for before another sign-in is not the next one's, and the next one's is asked for at once", async () => {
    const answers: ((e: unknown) => void)[] = [];
    respondWith("entitlements_get", () => new Promise((resolve) => answers.push(resolve)));
    const { result } = renderHook(() => useEntitlements());
    void refreshEntitlements();
    act(() => forgetEntitlements());
    void refreshEntitlements();
    expect(answers).toHaveLength(2);
    await act(async () => answers[0]!(makeEntitlements({ plans: [] })));
    expect(result.current).toBeUndefined();
    const own = makeEntitlements();
    await act(async () => answers[1]!(own));
    expect(result.current?.plans).toHaveLength(own.plans.length);
  });

  it("nor is an upgrade request that was read before it", async () => {
    let answer: (r: unknown) => void = () => undefined;
    respondWith("upgrade_request_latest", () => new Promise((resolve) => { answer = resolve; }));
    respond("entitlements_get", makeEntitlements());
    const { result } = renderHook(() => useEntitlements());
    await act(() => refreshEntitlements());
    void refreshUpgradeRequest();
    await act(async () => { forgetEntitlements(); await refreshEntitlements(); });
    await act(async () => answer({ id: "r-before", status: "pending", plan: "business" }));
    expect(result.current?.upgrade_request ?? null).toBeNull();
  });
});

describe("All features (v1.6.2)", () => {
  // The real answer (docs/api-samples, kept true by the server's own test), read from disk.
  const real = JSON.parse(readFileSync(join(dirname(fileURLToPath(import.meta.url)), "../../../docs/api-samples/entitlements.json"), "utf8")) as {
    features: Record<string, { name: string; description: string; lowest_plan: string | null }>;
  };

  it("the fixtures' registry is the real sample's: the same fourteen features, names, words and order", () => {
    expect(FEATURE_REGISTRY.map(([key, name, description, lowest]) => [key, name, description, lowest]))
      .toEqual(Object.entries(real.features).map(([key, f]) => [key, f.name, f.description, f.lowest_plan]));
  });

  it("keeps the server's order and counts what the plan has", () => {
    expect(allFeatures(sampleEntitlements("free")).keys).toEqual(Object.keys(real.features));
    expect(featuresSummary(sampleEntitlements("free"))).toBe("Your plan has 6 of 14 features");
    expect(featuresSummary(sampleEntitlements("pro"))).toBe("Your plan has 11 of 14 features");
    expect(featuresSummary(sampleEntitlements("business"))).toBe("Your plan has 14 of 14 features");
    expect(featuresSummary(makeEntitlements({ features: { record: { enabled: true, name: null, description: null, cost: "free", lowest_plan: null } } })))
      .toBe("Your plan has 1 of 1 feature");
  });
});

describe("the app's own feature words name no vendor (D-128)", () => {
  const VENDORS = /Claude|ChatGPT|OpenAI|Anthropic|ElevenLabs|Gemini|AssemblyAI|Soniox|Deepgram/;

  it("when the server sends no names, a feature is named by what it does", async () => {
    for (const [key, name, description] of PAID_FEATURES) {
      expect(`${name} ${description}`, key).not.toMatch(VENDORS);
    }
    const { planFeatures } = await import("./plan");
    const names = planFeatures({ liveTranslate: true, screenMoments: true, aiNotes: true, connector: true } as Parameters<typeof planFeatures>[0]).map(([name]) => name);
    expect(names.join(" ")).not.toMatch(VENDORS);
    expect(names).toContain("Ask an AI assistant");
  });
});
