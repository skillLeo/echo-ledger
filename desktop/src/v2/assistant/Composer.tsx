// One box of Get ready (V23-22, CA-B2), like a chat's input: what the person sent shows above it as bubbles (typed
// text, files and photos, voice notes with their words, the saved CV), each with a ⋯ menu (Edit, Move, Delete); under
// them a text field that grows, Attach and a voice note. Enter sends, Shift+Enter makes a new line; a pasted picture is
// attached; files dropped on the box come here (the page hands them over). A voice note: the microphone starts with a
// click, Send stops it and sends it, Cancel drops it (its file is deleted either way, in the core). Everything is sent
// at once, so nothing waits to be saved. Its buttons keep their places while it records: Cancel where Attach was, Send
// where Send is. The limits come from the server, never from here.
import { useEffect, useId, useRef, useState, type ClipboardEvent, type KeyboardEvent } from "react";
import { fieldDir, lineDir, t } from "../../i18n";
import { meterLevel } from "../../lib/controls";
import type { LibraryFile, PrepItem, PrepSection } from "../../lib/ipc";
import { Button, Icon, Icons, Menu, type MenuItem } from "../components";
import { bubbleLines, clock, lookOf, pastedPictureName, type BoxSpec, type BubbleLook } from "./prep";

/** What a box asks of its page: each returns once the server answered (the page shows the bubble or the refusal). */
export type BoxActions = {
  text: (section: PrepSection, text: string) => Promise<boolean>;
  attach: (section: PrepSection) => Promise<void>;
  photo: (section: PrepSection, name: string, base64: string) => Promise<void>;
  /** A pasted picture that isn't a JPEG, PNG or WebP: refused in the file-type words. */
  photoRefused: (section: PrepSection) => void;
  saved: (section: PrepSection, cv: LibraryFile) => Promise<void>;
  edit: (item: PrepItem, text: string) => Promise<boolean>;
  move: (item: PrepItem, section: PrepSection) => Promise<void>;
  remove: (item: PrepItem) => Promise<void>;
  voiceStart: (section: PrepSection) => Promise<void>;
  voiceSend: () => Promise<void>;
  voiceCancel: () => void;
};

/** The voice note recording now, with its seconds and the microphone's level (0–1). */
export type Recording = { section: PrepSection; seconds: number; level: number };

const ICONS: Record<BubbleLook, typeof Icons.MicIcon> = {
  file: Icons.TranscriptIcon,
  photo: Icons.PhotoIcon,
  voice: Icons.VoiceNoteIcon,
  cv: Icons.UserIcon,
  project: Icons.FolderIcon,
  text: Icons.ChatAppIcon,
};

const KIND_NAMES: Record<BubbleLook, string> = {
  file: "File",
  photo: "Photo",
  voice: "Voice note",
  cv: "Saved CV",
  project: "From the project",
  text: "Message",
};

/** A picture from the clipboard, as base64 (no data: prefix). */
export function readAsBase64(file: Blob): Promise<string> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(String(reader.result).replace(/^data:[^,]*,/, ""));
    reader.onerror = () => reject(reader.error);
    reader.readAsDataURL(file);
  });
}

function Bubble({ item, boxes, actions, editing, onEditing }: {
  item: PrepItem;
  boxes: readonly BoxSpec[];
  actions: BoxActions;
  editing: boolean;
  onEditing: (on: boolean) => void;
}) {
  const look = lookOf(item);
  const { title, meta } = bubbleLines(item);
  const [draft, setDraft] = useState(item.text ?? "");
  const [saving, setSaving] = useState(false);
  const editable = (look === "text" || look === "voice") && item.status !== "reading";
  const others = boxes.filter((b) => b.section !== item.section);
  const items: MenuItem[] = [
    ...(editable ? [{ label: look === "voice" ? t("Fix the words") : t("Edit"), icon: Icons.RenameIcon, onPick: () => { setDraft(item.text ?? ""); onEditing(true); } }] : []),
    ...(others.length ? [{ label: t("Move to"), icon: Icons.MoveIcon, items: others.map((b) => ({ label: t(b.label), onPick: () => void actions.move(item, b.section) })) }] : []),
    { label: t("Delete"), icon: Icons.TrashIcon, danger: true, onPick: () => void actions.remove(item) },
  ];
  const save = async () => {
    setSaving(true);
    try {
      if (await actions.edit(item, draft)) onEditing(false);
    } finally {
      setSaving(false);
    }
  };
  return (
    <li className={`el-bubble el-bubble--${look}${item.status === "failed" ? " el-bubble--failed" : ""}`} data-item={item.id}>
      <span className="el-bubble__icon" aria-hidden="true"><Icon icon={ICONS[look]} /></span>
      {editing ? (
        <span className="el-bubble__edit">
          <textarea className="el-bubble__field" aria-label={t("Edit")} value={draft} dir="auto" rows={3} onChange={(e) => setDraft(e.target.value)} autoFocus />
          <span className="el-bubble__edit-actions">
            <Button size="sm" variant="quiet" onClick={() => onEditing(false)}>{t("Cancel")}</Button>
            <Button size="sm" variant="primary" loading={saving} disabled={!draft.trim()} onClick={() => void save()}>{t("Save")}</Button>
          </span>
        </span>
      ) : (
        <span className="el-bubble__text">
          <span className="el-visually-hidden">{t(KIND_NAMES[look])}: </span>
          <span className="el-bubble__title" dir="auto">{title}</span>
          {meta && <span className={`el-caption el-bubble__meta${item.status === "failed" ? " el-bubble__meta--error" : ""}`} dir={lineDir(meta)}>{meta}</span>}
        </span>
      )}
      {!editing && <Menu label={t("More for :name", { name: title.slice(0, 40) })} items={items} button={{ variant: "quiet", size: "sm", icon: Icons.MoreIcon }} align="end" />}
    </li>
  );
}

/** Under this much of the meter's scale the microphone hears only the room: no bar lights. */
const NOISE_FLOOR = 0.05;

/**
 * How many of the microphone's five small bars are lit (pure), from the core's RMS level on the Record meters' scale
 * (speech is about 0.02 to 0.2 RMS): in fifths, none for the room's hum, at least one while it hears a voice.
 */
export function litBars(rms: number): number {
  const l = meterLevel(rms);
  return l < NOISE_FLOOR ? 0 : Math.max(1, Math.round(l * 5));
}

/** The microphone's level as five small bars beside the time: a meter, never a line that reads as progress. */
function LevelBars({ level }: { level: number }) {
  const lit = litBars(level);
  return (
    <span className="el-box__level" aria-hidden="true" data-lit={lit}>
      {[0, 1, 2, 3, 4].map((i) => <span key={i} className={i < lit ? "el-box__bar el-box__bar--on" : "el-box__bar"} />)}
    </span>
  );
}

/**
 * A voice note being recorded: Cancel, its time (and the plan's longest when known) with the microphone's level, Send.
 * Cancel and Send sit where Attach and Send sit when it doesn't record, so nothing moves under the pointer.
 */
export function RecordingBar({ recording, longest, busy, onCancel, onSend, answer = false }: {
  recording: Recording;
  longest: number | null;
  busy: boolean;
  onCancel: () => void;
  onSend: () => void;
  /** A quick question's spoken answer: only its words come back, so the bar names an answer, never a voice note. */
  answer?: boolean;
}) {
  const time = clock(recording.seconds);
  // An answer's bar stands where its field was: the keyboard goes to its Done as it shows.
  const done = useRef<HTMLButtonElement>(null);
  useEffect(() => {
    if (answer) done.current?.focus();
  }, [answer]);
  return (
    <>
      {/* An answer's bar says its two words, Cancel and Done: nothing in it is a voice note. */}
      {answer
        ? <Button variant="quiet" size="sm" disabled={busy} onClick={onCancel}>{t("Cancel")}</Button>
        : <Button variant="quiet" icon={Icons.CloseIcon} aria-label={t("Cancel the voice note")} disabled={busy} onClick={onCancel} />}
      <span className="el-box__recording">
        <span className="el-box__dot" aria-hidden="true" />
        {/* A timer: read when asked, not every second; the times in their own order in Urdu too. */}
        <span className="el-tabular" role="timer" dir="ltr" aria-label={answer ? t("Recording your answer, :time", { time }) : t("Recording a voice note, :time", { time })}>
          {time}{longest ? ` / ${clock(longest)}` : ""}
        </span>
        <LevelBars level={recording.level} />
      </span>
      {/* An answer's words take a moment to read: the button says so while it waits. */}
      {answer
        ? <Button ref={done} variant="primary" size="sm" icon={Icons.CheckIcon} loading={busy} loadingLabel={t("Reading your answer…")} onClick={onSend}>{t("Done")}</Button>
        : <Button variant="primary" icon={Icons.SendIcon} directional loading={busy} onClick={onSend} aria-label={t("Send the voice note")} />}
    </>
  );
}

export function Composer({ spec, items, boxes, actions, recording, otherRecording, error, busy, dropOver, savedCvs, footer, longest }: {
  spec: BoxSpec;
  /** This box's bubbles, in order. */
  items: PrepItem[];
  /** Every box of the prep (Move to). */
  boxes: readonly BoxSpec[];
  actions: BoxActions;
  /** The voice note recording now, when it is this box's. */
  recording: Recording | null;
  /** Another box records: this box's microphone waits. */
  otherRecording: boolean;
  error: string | null;
  /** Something is being sent from this box. */
  busy: boolean;
  /** Files are dragged over this box. */
  dropOver: boolean;
  /** The saved CVs this box offers (the CV box only). */
  savedCvs?: LibraryFile[];
  /** A line under the box (the prep's counts). */
  footer?: string | null;
  /** The plan's longest voice note, in seconds, when the server said. */
  longest?: number | null;
}) {
  const headId = useId();
  const hintId = useId();
  const [text, setText] = useState("");
  const [editing, setEditing] = useState<string | null>(null);
  const field = useRef<HTMLTextAreaElement>(null);
  // The field grows with its words, up to its CSS height.
  useEffect(() => {
    const el = field.current;
    if (!el) return;
    el.style.height = "auto";
    el.style.height = `${el.scrollHeight}px`;
  }, [text]);
  const send = async () => {
    const words = text.trim();
    if (!words || busy) return;
    if (await actions.text(spec.section, words)) setText("");
  };
  const keyDown = (e: KeyboardEvent<HTMLTextAreaElement>) => {
    if (e.key === "Enter" && !e.shiftKey && !e.nativeEvent.isComposing) {
      e.preventDefault();
      void send();
    }
  };
  // A pasted picture is attached only when the clipboard has no text with it (a copy from a web page or a document
  // carries both, and then its words are what was meant).
  const paste = (e: ClipboardEvent<HTMLTextAreaElement>) => {
    const picture = Array.from(e.clipboardData?.files ?? []).find((f) => f.type.startsWith("image/"));
    if (!picture || (e.clipboardData?.getData("text/plain") ?? "").trim() !== "") return;
    e.preventDefault();
    // Its extension from its type (a JPEG, a PNG or a WebP); any other picture is refused here.
    const name = pastedPictureName(picture.type, picture.name);
    if (!name) return actions.photoRefused(spec.section);
    void readAsBase64(picture).then((data) => actions.photo(spec.section, name, data));
  };
  const placeholder = t(spec.placeholder);
  const cvOffer = (savedCvs ?? []).filter((cv) => cv.status !== "failed" && !items.some((i) => i.library_file_id === cv.id));
  const recordingHere = recording?.section === spec.section;
  return (
    <section className={`el-box${dropOver ? " el-box--drop" : ""}`} data-prep-box={spec.section} aria-labelledby={headId}>
      <h3 className="el-body-strong el-box__label" id={headId} dir="auto">{t(spec.label)}</h3>
      {items.length > 0 && (
        <ul className="el-box__bubbles" aria-label={t(spec.label)}>
          {items.map((item) => (
            <Bubble key={item.id} item={item} boxes={boxes} actions={actions} editing={editing === item.id}
              onEditing={(on) => setEditing(on ? item.id : null)} />
          ))}
        </ul>
      )}
      {cvOffer.length > 0 && !recordingHere && (
        <div className="el-box__saved" role="group" aria-label={t("Your saved CVs")}>
          {cvOffer.map((cv) => (
            <Button key={cv.id} size="sm" variant="secondary" icon={Icons.UserIcon} disabled={busy} onClick={() => void actions.saved(spec.section, cv)}>
              {t("Use my saved CV: :name", { name: cv.name })}
            </Button>
          ))}
        </div>
      )}
      <div className={`el-box__input${recordingHere ? " el-box__input--recording" : ""}`}>
        {recording && recordingHere ? (
          <RecordingBar recording={recording} longest={longest ?? null} busy={busy} onCancel={actions.voiceCancel} onSend={() => void actions.voiceSend()} />
        ) : (
          <>
            {/* The paperclip says Attach and the mic Voice note, as the web's (its box's region names which box); empty, the
                box reads as the window does (fieldDir), so an Urdu placeholder starts at the right and keeps its parts in order. */}
            <Button variant="quiet" icon={Icons.AttachIcon} aria-label={t("Attach")} title={t("Attach")} disabled={busy}
              onClick={() => void actions.attach(spec.section)} />
            <textarea ref={field} className="el-box__field" rows={1} dir={fieldDir(text, placeholder)} value={text} placeholder={placeholder}
              aria-label={t(spec.label)} aria-describedby={footer ? hintId : undefined} onChange={(e) => setText(e.target.value)} onKeyDown={keyDown} onPaste={paste} />
            <Button variant="quiet" icon={Icons.MicIcon} aria-label={t("Voice note")} title={t("Voice note")} disabled={busy || otherRecording}
              onClick={() => void actions.voiceStart(spec.section)} />
            <Button variant="primary" icon={Icons.SendIcon} directional aria-label={t("Send")} disabled={!text.trim()} loading={busy && !!text.trim()} onClick={() => void send()} />
          </>
        )}
      </div>
      {error && <p className="el-field__error el-box__error" role="alert" dir={lineDir(error)}>{error}</p>}
      {/* Only the counts: that any language is fine is said once, under the page's title. */}
      {footer && <p className="el-caption el-box__hint" id={hintId} dir={lineDir(footer)}>{footer}</p>}
    </section>
  );
}
