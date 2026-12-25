// The JSON examples of docs/MADAD_CONTRACT.md 1.3.0, letter for letter, for the tests. That they carry the types of
// events.ts is a check of its own: the type check fails when the two say different things. The contract's words and
// numbers are invented.
import type { Agreed, CallState, CheckCard, Command, Fact, FinishedLine, MovingLine, Say, SnapshotPart } from "./events";

/** Section 3: the envelope. Its `data` is only a sign for "the content", so no reader can read it. */
export const message = {"v": 1, "seq": 1181, "type": "line.words", "call": "c_7f3k", "at_ms": 259380, "data": {}};

/** Section 4. */
export const finishedLine: FinishedLine = {
  "id": "them-142", "side": "them", "n": 142, "rev": 9, "state": "clear",
  "start_ms": 256040, "end_ms": 259380, "lang": "ar", "dialect": "gulf", "ears": 2,
  "heard": {"text": "إذن سبعة آلاف ريال لكل شيء"},
  "shown": {"text": "إذن تسعة آلاف ريال لكل شيء", "from": "ear1", "corrected": true},
  "translation": {"lang": "en", "text": "So it's nine thousand riyals for everything", "state": "settled"},
  "facts": [
    {"id": "them-142/f1", "kind": "amount", "value": 9000, "unit": "riyal", "state": "clear", "ears": 3, "tries": 3,
     "in_heard": [4, 18], "in_shown": [4, 18], "in_translation": [8, 28], "sound": [256610, 257900],
     "readings": [{"value": 7000, "unit": "riyal", "text": "سبعة آلاف ريال", "ears": 1},
                  {"value": 9000, "unit": "riyal", "text": "تسعة آلاف ريال", "ears": 3}]}
  ]
};

/** Section 4. */
export const movingLine: MovingLine = {
  "id": "them-142", "side": "them", "n": 142, "rev": 3, "state": "moving", "start_ms": 256040, "lang": "ar", "ears": 1,
  "shown": {"text": "إذن سبعة آلاف", "from": "ear1", "stable": 4},
  "translation": {"lang": "en", "text": "So it's seven", "state": "moving", "stable": 7},
  "facts": []
};

/** Section 4.3. */
export const lostNot: Fact = {"id": "them-7/f1", "kind": "not", "value": "not", "state": "checking", "ears": 1, "tries": 1,
 "in_heard": [3, 6], "in_shown": [3, 6], "missing": ["heard", "shown"], "sound": [31200, 31540],
 "readings": [{"value": null, "text": "can", "ears": 1}, {"value": "not", "text": "can't", "ears": 1}]};

/** Section 6.1. */
export const card: CheckCard = {"id": "card-7", "check": 1, "level": "amber", "title_key": "check.price_changed",
 "topic": {"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
 "vars": {"agreed": {"kind": "amount", "value": 5000, "unit": "SAR"}, "now": {"kind": "amount", "value": 4000, "unit": "SAR"},
          "difference": {"kind": "amount", "value": 1000, "unit": "SAR"}},
 "proof": [{"kind": "call", "recording_id": "r_1dec", "start_ms": 872000, "end_ms": 875400, "said_by": "them",
            "quote": "Five thousand for the website is fine.", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true},
           {"kind": "document", "file_id": "f_q2", "name": "Quotation-v2.pdf", "page": 2,
            "quote": "Mobile app: separate price.", "quote_lang": "en"}],
 "why": {"line_id": "them-188", "fact_id": "them-188/f1"}, "since_ms": 312400};

/** Section 6.2. */
export const say: Say = {"id": "say-12", "purpose": "reply", "lang": "en",
 "text": "We agreed 5,000 riyals for the website on 1 December. The app has its own price. Shall I send it today?",
 "meaning": {"lang": "ar", "text": "اتفقنا على 5,000 ريال للموقع في 1 ديسمبر. التطبيق له سعر منفصل. هل أرسله لك اليوم؟"},
 "card_id": "card-7", "why": {"line_id": "them-188", "fact_id": "them-188/f1"}};

/** Section 6.3. */
export const agreed: Agreed = {"state": "draft", "items": [
  {"id": "ag-1", "version": 1, "topic": {"id": "t-website", "names": {"en": "Website", "ar": "الموقع", "ur": "ویب سائٹ"}},
   "deal": {"value": {"kind": "amount", "value": 5000, "unit": "SAR"},
            "proof": [{"kind": "call", "recording_id": "r_1dec", "start_ms": 872000, "end_ms": 875400, "said_by": "them",
                       "quote": "Five thousand for the website is fine.", "quote_lang": "en", "at": "2026-12-01T15:12:00+03:00", "playable": true}]},
   "offer": {"value": {"kind": "amount", "value": 4000, "unit": "SAR"}, "by": "them", "state": "proposed",
             "proof": [{"kind": "this_call", "line_id": "them-188", "start_ms": 308100, "end_ms": 311900, "said_by": "them",
                        "quote": "So it's four thousand for everything.", "quote_lang": "en"}]}}
]};

/** Section 6.4. */
export const callState: CallState = {"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on", "wall": "2026-12-25T11:02:10+03:00", "level": "needed",
 "sides": {"me": {"lang": "ar", "tz": "Asia/Riyadh", "country": "SA", "city": "riyadh"},
           "them": {"lang": "en", "name": "James", "tz": "Europe/London", "country": "GB", "city": "london"}},
 "file_id": "p_james", "pack": {"state": "ready", "read": 7, "of": 7}, "app": "Zoom"};

/** Section 7. */
export const command: Command = {"v": 1, "command": "fact.pick", "command_id": "k-81", "call": "c_7f3k", "data": {"line_id": "them-142", "fact_id": "them-142/f1", "reading": 1}};

/** Section 8. */
export const snapshot: SnapshotPart = {"part": 1, "last": true, "older": 0, "call": {"contract": "1.3.0", "state": "live", "captions": "on", "checks": "on",
 "wall": "2026-12-25T11:02:10+03:00", "level": "needed", "sides": {"me": {"lang": "ar"}, "them": {"lang": "en"}}},
 "agreed": {"state": "none", "items": []}, "lines": []};
