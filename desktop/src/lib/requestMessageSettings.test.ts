// A request link's message settings (contract 2.0.0-cc): the form's starting values, the ranges, what a change sends,
// and the words a link's row uses. Pure.
import { describe, expect, it } from "vitest";
import { changedSettings, messageDraft, messageDraftErrors, messageRulesText, messageSettings, submissionsText } from "./sharing";

const link = { message_max_chars: 20000, voice_note_max_minutes: 30, name_required: true, email_required: false };

describe("request link message settings", () => {
  it("start at the link's own values, or the server's defaults for a new link", () => {
    expect(messageDraft()).toEqual({ chars: "20000", minutes: "30", nameRequired: false, emailRequired: false });
    expect(messageDraft({ ...link, message_max_chars: 5000 })).toEqual({ chars: "5000", minutes: "30", nameRequired: true, emailRequired: false });
  });

  it("take only whole numbers in range, the ends included", () => {
    const ok = messageDraft();
    expect(messageSettings(ok)).toEqual({ messageMaxChars: 20000, voiceNoteMaxMinutes: 30, nameRequired: false, emailRequired: false });
    expect(messageSettings({ ...ok, chars: "1000", minutes: "1" })).toMatchObject({ messageMaxChars: 1000, voiceNoteMaxMinutes: 1 });
    expect(messageSettings({ ...ok, chars: " 50000 ", minutes: "60" })).toMatchObject({ messageMaxChars: 50000, voiceNoteMaxMinutes: 60 });
    for (const chars of ["999", "50001", "", "2e4", "1500.5", "-2000", "abc"]) {
      expect(messageSettings({ ...ok, chars }), chars).toBeNull();
      expect(messageDraftErrors({ ...ok, chars }), chars).toEqual({ chars: true, minutes: false });
    }
    for (const minutes of ["0", "61", "", "1.5"]) expect(messageDraftErrors({ ...ok, minutes }), minutes).toEqual({ chars: false, minutes: true });
  });

  it("a change sends only what differs from the link", () => {
    const same = messageSettings(messageDraft(link))!;
    expect(changedSettings(link, same)).toEqual({});
    expect(changedSettings(link, { ...same, emailRequired: true, messageMaxChars: 3000 })).toEqual({ emailRequired: true, messageMaxChars: 3000 });
    expect(changedSettings(link, { ...same, nameRequired: false, voiceNoteMaxMinutes: 5 })).toEqual({ nameRequired: false, voiceNoteMaxMinutes: 5 });
  });

  it("a row's words: the submissions, and what the page asks (nothing from a server without them)", () => {
    expect(submissionsText(undefined, "en")).toBe("");
    expect(submissionsText(0, "en")).toBe("No submissions yet");
    expect(submissionsText(1, "en")).toBe("1 submission");
    expect(submissionsText(12, "en")).toBe("12 submissions");
    expect(messageRulesText({ ...link }, "en")).toBe("Name required · Voice notes up to 30 min");
    expect(messageRulesText({ ...link, name_required: false, email_required: true }, "en")).toBe("Email required · Voice notes up to 30 min");
    expect(messageRulesText({ ...link, email_required: true }, "en")).toBe("Name and email required · Voice notes up to 30 min");
    expect(messageRulesText({ ...link, name_required: false }, "en")).toBe("Voice notes up to 30 min");
    expect(messageRulesText({ name_required: true, email_required: true } as typeof link, "en")).toBe("");
  });
});
