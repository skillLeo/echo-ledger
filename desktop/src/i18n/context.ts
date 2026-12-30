// Words whose meaning depends on where they stand (desktop Urdu): ur.json is one list for the whole app, keyed by the
// English, so a word that means something else in one place gets a key of its own, "<area>_context.<name>", as the
// web's lang/{en,ur}/<area>_context.php (decision 22). This is the English of each such key (what t() shows in
// English, as before); ur.json has its Urdu under the same key. i18n.test.tsx checks the two match.
export const CONTEXT_EN: Readonly<Record<string, string>> = {
  // A saved view's name while My views are still being read (ur.json's "View" is the layout: انداز).
  "library_context.saved_view": "View",
  // The filter panel's Custom dates, the first day and the last (ur.json's "From" is a sender's, ماخذ): سے and تک.
  "library_context.date_start": "From",
  "library_context.date_end": "To",
  // The filter panel's own dates (Custom: the two days chosen); a bare "Custom" means other things elsewhere.
  "library_context.date_custom": "Custom",
  // Between a filter pill's values ("Source: WhatsApp, Zoom"): Urdu's comma (،) in Urdu.
  "library_context.values_separator": ", ",
  // A filter section's dot while it is on (a filter applied, لگا ہے; ur.json's "On" is a switch's, آن).
  "library_context.filter_on": "on",
  // Sort & display › Preview pane (UX-17): the pane is on the end side, so right to left it is on the left (بائیں).
  "library_context.preview_right": "Right",
  // The word Upgrade inside a Plan & usage meter's line ("… of your minutes. Upgrade."): in Urdu the noun alone (اپ
  // گریڈ), the sentence says کریں after it; the button Upgrade is the verb (اپ گریڈ کریں).
  "plan_context.upgrade": "Upgrade",
  // The upgrade sheet. Its title is the noun (اپ گریڈ; ur.json's "Upgrade" is the button's verb), as the web's
  // upgrade_context. "Requested" is a step that was done in the request's progress (درخواست کی) and a day's name in its
  // details (درخواست کی تاریخ); the last step of a declined request is about the request (منظور نہیں ہوئی), where
  // ur.json's "Not approved" is a tag.
  "upgrade_context.page_title": "Upgrade",
  "upgrade_context.step_requested": "Requested",
  "upgrade_context.requested_on": "Requested",
  "upgrade_context.step_not_approved": "Not approved",
  // Quiet hours' two times, a row each under Quiet hours (ur.json's "From" is a sender's, ماخذ).
  "settings_context.quiet_from": "From",
  "settings_context.quiet_to": "To",
  // What a device plays through, beside Headset (ur.json's "Speakers" are the people of a call: بولنے والے).
  "settings_context.loudspeakers": "Speakers",
  // The Mac menu bar's Edit, View and Find (Edit › Find) menus (D-248): menus' names, not the buttons' verbs (ur.json's
  // "Edit" is ترمیم کریں, "Find" تلاش کریں) nor the layout (انداز).
  "actions_context.menu_edit": "Edit",
  "actions_context.menu_view": "View",
  "actions_context.menu_find": "Find",
  // The window's Zoom (Window › Zoom) and the avatar's: the size, not the meeting app (ur.json's "Zoom" is the brand).
  "actions_context.zoom": "Zoom",
  // Between the parts of a name read out (D-253: the rail's "Activity, 3, something failed", the account's, a locked
  // command's ", Live Translate is in Pro"): Urdu's comma (،) in Urdu.
  "shell_context.separator": ", ",
  // Live's dot in the rail, said after its name: a call being recorded, or captions or dictation running (ur.json's
  // "recording" is the noun, ریکارڈنگ; "On" a switch's).
  "shell_context.live_recording": "recording",
  "shell_context.live_on": "on",
  // Pages in the window's search whose name reads otherwise in the catalogue (D-253): Upload opens the file picker
  // (ur.json's "Upload" is the verb), the Library's Waiting and No project places (a state, and an empty project field).
  "palette_context.upload": "Upload",
  "palette_context.waiting": "Waiting",
  "palette_context.no_project": "No project",
  // The new design's Record command: the verb (ریکارڈ کریں), where the rail's Record is the place (ur.json's "Record",
  // ریکارڈ).
  "palette_context.record": "Record",
  // D-261: the Record page's heading, Home, named in Urdu as Record's menu and the window's search name the page (ہوم,
  // REC-04: one name); and its and Live's Record button, the verb (ریکارڈ کریں), where the rail's Record is the place.
  "home_context.title": "Home",
  "home_context.record": "Record",
  // The "Record?" prompt's main button (CA-A6): the verb (ریکارڈ کریں), where the rail's Record is the place (ریکارڈ).
  "chip_context.record": "Record",
  // A project's page (D-261): a memory line's kind Change is a change that was made (تبدیلی), not the verb (ur.json's
  // "Change", بدلیں); a file's kind, Word (the format's name, as it is) and Text (a plain text file, ٹیکسٹ); and between
  // the ways a person can open the project ("Sent to them …; Through a share link"): Urdu's semicolon (؛) in Urdu.
  "workspace_context.memory_change": "Change",
  "workspace_context.kind_word": "Word",
  "workspace_context.kind_text": "Text",
  "workspace_context.kind_photo": "Photo",
  "workspace_context.ways_separator": "; ",
  // A call note's change (D-261, NotesSections): what was added, removed or changed, nouns (اضافہ, حذف, ترمیم), not the
  // buttons' verbs (ur.json's "Add" شامل کریں, "Remove" ہٹائیں, "Change" بدلیں).
  "notes_context.change_add": "Add",
  "notes_context.change_remove": "Remove",
  "notes_context.change_modify": "Change",
  // The same three in front of a line of a recording's Call notes tab (CallNotesV2), where the line is a button: what has
  // happened to the thing, so that "Remove" is never read as something to press.
  "notes_context.added": "Added",
  "notes_context.removed": "Removed",
  "notes_context.changed": "Changed",
  // D-264: a paid feature's tag when the plan that has it isn't named: the adjective (پیڈ, as "کسی پیڈ پلان میں"), not
  // a payment made (ur.json's "Paid until :date", ادائیگی ہو چکی).
  "plan_context.paid": "Paid",
  // D-264: the Live Assist prep field for who the call is with, a label of its own (کس کے ساتھ, "with whom"); ur.json's
  // "With" (کے ساتھ) is the web's, inside a sentence.
  "prep_context.with": "With",
  // STO-C: the account's storage under the rail's Record button, short enough for two lines of its narrow column at
  // every zoom (the button's name and the banner say it whole): جگہ بھر گئی, تقریباً بھری.
  "storage_context.rail_full": "Storage full",
  "storage_context.rail_urgent": "Almost full",
  // Screen help's plan of a change: the word beside each file's name, for a file (فائل, so نئی and بدلی ہوئی); ur.json's
  // "Changed" is a prep's badge (بدل گیا).
  "screen_help_context.file_new": "New",
  "screen_help_context.file_changed": "Changed",
};
