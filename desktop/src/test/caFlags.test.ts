// oldNameNow: a line pinned with the old name says the name the app says now (src/test/caFlags.ts).
import { afterEach, expect, it } from "vitest";
import { setNewNames } from "../i18n/names";
import { oldNameNow } from "./caFlags";

afterEach(() => setNewNames(false));

it("while the names are off, the line as it is", () => {
  setNewNames(false);
  for (const line of ["Live Assist", "Coach", "Start with Live Assist", "لائیو اسسٹ", "240 minutes of assist left this month"]) expect(oldNameNow(line)).toBe(line);
});

it("while on: a renamed line is its new line, the old name in a longer one the new name, in English and Urdu", () => {
  setNewNames(true);
  expect(oldNameNow("Coach")).toBe("Assistant");
  expect(oldNameNow("Live Assist, interview and meeting coach")).toBe("Call Assistant: help in interviews and client meetings");
  expect(oldNameNow("Start Live Assist for Weekly sync?")).toBe("Start Call Assistant for Weekly sync?");
  expect(oldNameNow("لائیو اسسٹ شروع کریں…")).toBe("کال اسسٹنٹ شروع کریں…");
  expect(oldNameNow("240 minutes of assist left this month")).toBe("240 minutes of Call Assistant left this month");
  expect(oldNameNow("اس مہینے اسسٹ کے 240 منٹ باقی ہیں")).toBe("اس مہینے کال اسسٹنٹ کے 240 منٹ باقی ہیں");
  expect([oldNameNow("Live"), oldNameNow("لائیو"), oldNameNow("کوچ")]).toEqual(["Tools", "ٹولز", "اسسٹنٹ"]);
  expect(oldNameNow("Live captions")).toBe("Live captions");
  expect(oldNameNow("Coaching notes")).toBe("Coaching notes");
});
