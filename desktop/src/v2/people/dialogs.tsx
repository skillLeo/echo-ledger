// The small windows of People & projects: add a person, rename, put calls in a file, paste text, write what is right, a
// rule and what it means, a place.
import { useId, useMemo, useRef, useState, type FormEvent, type KeyboardEvent, type ReactNode, type Ref } from "react";
import { Button, Checkbox, Dialog, Select, TextArea, TextField } from "../components";
import { findPlaces, type Choices } from "../../madad/pages/beforeAnswer";
import { LABELS, RULE_KINDS, RULE_OPS, type LooseCall, type PersonLabel, type PersonRow, type RuleDraft, type RuleKind, type RuleMeaning, type RuleOp, type Where } from "./data";
import { failedWords, useWords } from "./context";
import { LABEL_WORD } from "./rowLine";
import { dayFull } from "./when";
import type { Words } from "./words";

/** A window with one form: Enter saves, and a save that failed says so and keeps every word. */
function FormDialog({ title, about, save, ready = true, onSave, onClose, children }: {
  title: string; about?: string; save: string; ready?: boolean; onSave: () => Promise<void>; onClose: () => void; children: ReactNode;
}) {
  const words = useWords();
  const { w } = words;
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState<string | null>(null);
  const form = useRef<HTMLFormElement>(null);
  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (busy) return;
    setBusy(true);
    setFailed(null);
    onSave().catch((e: unknown) => setFailed(failedWords(e, words))).finally(() => setBusy(false));
  };
  return (
    <Dialog open title={title} description={about} onClose={onClose} closeLabel={w("close")}
      actions={<><Button onClick={onClose}>{w("cancel")}</Button><Button variant="primary" loading={busy} disabled={!ready} onClick={() => form.current?.requestSubmit()}>{save}</Button></>}>
      <form ref={form} className="el-people-form" onSubmit={submit} noValidate>
        {children}
        {failed && <p className="el-people-form__failed" role="alert">{failed}</p>}
        {/* Enter in a field sends the form also while the visible button stands outside it. */}
        <button type="submit" hidden />
      </form>
    </Dialog>
  );
}

const same = (a: string, b: string) => a.trim().toLocaleLowerCase() === b.trim().toLocaleLowerCase();

function LabelSelect({ value, onChange }: { value: PersonLabel | null; onChange: (label: PersonLabel | null) => void }) {
  const { w } = useWords();
  return (
    <Select label={w("who")} value={value ?? ""} onChange={(v) => onChange((v || null) as PersonLabel | null)}
      options={[...LABELS.map((l) => ({ value: l as string, label: w(LABEL_WORD[l]) })), { value: "", label: w("label.none") }]} />
  );
}

export interface NewPerson { name: string; label: PersonLabel | null }

/** A name and a label, and why the name cannot be taken. `check` gives the new person, or says what is missing. */
function useNewPerson(people: readonly PersonRow[]) {
  const { w } = useWords();
  const [name, setName] = useState("");
  const [label, setLabel] = useState<PersonLabel | null>("client");
  const [error, setError] = useState<string | null>(null);
  const field = useRef<HTMLInputElement>(null);
  const check = (): NewPerson | null => {
    const clean = name.trim();
    if (clean && !people.some((p) => same(p.name, clean))) return { name: clean, label };
    setError(clean ? w("nameTaken", { name: clean }) : w("nameMissing"));
    field.current?.focus();
    return null;
  };
  const fields = (
    <>
      <TextField ref={field} label={w("name")} hint={w("nameHint")} error={error} value={name} maxLength={120} autoComplete="off" onChange={(e) => { setName(e.target.value); setError(null); }} />
      <LabelSelect value={label} onChange={setLabel} />
    </>
  );
  return { check, fields };
}

/** One name and one label: a new person is there with one Enter. */
export function AddPerson({ people, onAdd, onClose }: { people: readonly PersonRow[]; onAdd: (person: NewPerson) => Promise<void>; onClose: () => void }) {
  const { w } = useWords();
  const { check, fields } = useNewPerson(people);
  return (
    <FormDialog title={w("add")} about={w("addAbout")} save={w("addIt")} onSave={async () => { const made = check(); if (made) await onAdd(made); }} onClose={onClose}>{fields}</FormDialog>
  );
}

export function RenamePerson({ row, people, onRename, onClose }: { row: PersonRow; people: readonly PersonRow[]; onRename: (name: string) => Promise<void>; onClose: () => void }) {
  const { w } = useWords();
  const [name, setName] = useState(row.name);
  const [error, setError] = useState<string | null>(null);
  const save = async () => {
    const clean = name.trim();
    const twin = people.find((p) => p.id !== row.id && same(p.name, clean));
    if (!clean || twin) return setError(clean ? w("nameTaken", { name: clean }) : w("nameMissing"));
    await onRename(clean);
  };
  return (
    <FormDialog title={w("rename")} save={w("save")} onSave={save} onClose={onClose}>
      <TextField label={w("name")} error={error} value={name} maxLength={120} autoComplete="off" onFocus={(e) => e.target.select()} onChange={(e) => { setName(e.target.value); setError(null); }} />
    </FormDialog>
  );
}

const callLine = (call: LooseCall, words: Words) => words.dots(call.app, dayFull(call.at, words.lang), words.n("minutes", Math.max(1, Math.round(call.ms / 60_000))));

function CallChoices({ calls, picked, onPick }: { calls: readonly LooseCall[]; picked: readonly string[]; onPick: (ids: string[]) => void }) {
  const words = useWords();
  return (
    <fieldset className="el-people-form__calls">
      <legend>{words.w("whichCalls")}</legend>
      {calls.map((c) => (
        <Checkbox key={c.id} label={<bdi>{c.title}</bdi>} hint={callLine(c, words)} checked={picked.includes(c.id)}
          onChange={(e) => onPick(e.target.checked ? [...picked, c.id] : picked.filter((id) => id !== c.id))} />
      ))}
    </fieldset>
  );
}

const SOMEBODY_NEW = "new";

/** "Choose myself": which calls go in whose file, also in that of somebody who is not there yet. */
export function FileCalls({ calls, people, onFile, onClose }: { calls: readonly LooseCall[]; people: readonly PersonRow[]; onFile: (ids: string[], to: string | NewPerson) => Promise<void>; onClose: () => void }) {
  const { w } = useWords();
  const [picked, setPicked] = useState<string[]>(calls.length === 1 ? [calls[0].id] : []);
  const [person, setPerson] = useState(people[0]?.id ?? SOMEBODY_NEW);
  const { check, fields } = useNewPerson(people);
  const save = async () => {
    const to = person === SOMEBODY_NEW ? check() : person;
    if (to) await onFile(picked, to);
  };
  return (
    <FormDialog title={w("chooseMyself")} save={w("putThere")} ready={picked.length > 0} onSave={save} onClose={onClose}>
      <CallChoices calls={calls} picked={picked} onPick={setPicked} />
      {people.length > 0 && <Select label={w("whoseFile")} value={person} onChange={setPerson} options={[...people.map((p) => ({ value: p.id, label: p.name })), { value: SOMEBODY_NEW, label: w("add") }]} />}
      {person === SOMEBODY_NEW && fields}
    </FormDialog>
  );
}

/** Teach Madad › Choose calls. */
export function ChooseCalls({ calls, onAdd, onClose }: { calls: readonly LooseCall[]; onAdd: (ids: string[]) => Promise<void>; onClose: () => void }) {
  const { w, n } = useWords();
  const [picked, setPicked] = useState<string[]>([]);
  if (calls.length === 0) return <Dialog open title={w("chooseCalls")} description={w("callsNone")} onClose={onClose} closeLabel={w("close")} actions={<Button variant="primary" onClick={onClose}>{w("close")}</Button>} />;
  return (
    <FormDialog title={w("chooseCalls")} save={picked.length ? n("putCalls", picked.length) : w("addIt")} ready={picked.length > 0} onSave={() => onAdd(picked)} onClose={onClose}>
      <CallChoices calls={calls} picked={picked} onPick={setPicked} />
    </FormDialog>
  );
}

/** One field of free words: pasted text, a rule to fix, the right answer. */
export function WriteWords({ title, label, about, save, start = "", rows = 4, onSave, onClose }: {
  title: string; label: string; about?: string; save: string; start?: string; rows?: number; onSave: (words: string) => Promise<void>; onClose: () => void;
}) {
  const [text, setText] = useState(start);
  return (
    <FormDialog title={title} about={about} save={save} ready={text.trim() !== ""} onSave={() => onSave(text.trim())} onClose={onClose}>
      <TextArea label={label} rows={rows} value={text} onChange={(e) => setText(e.target.value)} />
    </FormDialog>
  );
}

/** Nothing is missing in what a rule's words say, and there is nothing to tell about it before it is saved. */
export const isWhole = (m: RuleMeaning): boolean => m.op !== null && m.kind !== null && !m.whichMoney && m.watched !== false;
export const draftOf = (text: string, m: RuleMeaning, picked: { op?: RuleOp | null; kind?: RuleKind | null; topicId?: string } = {}): RuleDraft => ({
  text, op: m.op ?? picked.op ?? undefined, kind: m.kind ?? picked.kind ?? undefined, topicId: picked.topicId, language: m.language,
});

/** A rule in the person's own words. What the words do not say for sure is asked here, and nothing is chosen beforehand.
 *  `topic`: what the rule was about until now. Other words keep it only when they are about the same kind of thing. */
export function WriteRule({ title, start, read = null, topic, onRead, onSave, onClose }: {
  title: string; start: string; /** What `start` means, when it was read already. */ read?: RuleMeaning | null; topic?: { id: string; kind: RuleKind | null };
  onRead: (text: string) => Promise<RuleMeaning>; onSave: (rule: RuleDraft) => Promise<void>; onClose: () => void;
}) {
  const { w } = useWords();
  const [text, setText] = useState(start);
  const [known, setKnown] = useState<{ text: string; meaning: RuleMeaning } | null>(read && { text: start, meaning: read });
  const [op, setOp] = useState<RuleOp | null>(null);
  const [kind, setKind] = useState<RuleKind | null>(null);
  const clean = text.trim();
  const meaning = known?.text === clean ? known.meaning : null;
  const asks = !!meaning && (!meaning.op || !meaning.kind);
  const save = async () => {
    const now = meaning ?? await onRead(clean);
    if (!meaning) {
      setKnown({ text: clean, meaning: now });
      setOp(null);
      setKind(null);
      if (!isWhole(now)) return;
    }
    const about = now.kind ?? kind;
    await onSave(draftOf(clean, now, { op, kind, topicId: topic && (clean === start.trim() || (about !== null && about === topic.kind)) ? topic.id : undefined }));
  };
  const pick = <T extends string>(label: string, value: T | null, onPick: (value: T) => void, options: { value: string; label: string }[]) => (
    <Select label={label} value={value ?? ""} onChange={(v) => { if (v) onPick(v as T); }} options={[...(value ? [] : [{ value: "", label: w("choose"), disabled: true }]), ...options]} />
  );
  return (
    <FormDialog title={title} save={w("save")} ready={clean !== "" && !meaning?.whichMoney && (!asks || ((!!meaning.op || !!op) && (!!meaning.kind || !!kind)))} onSave={save} onClose={onClose}>
      <TextArea label={w("rulePlace")} rows={3} maxLength={500} value={text} onChange={(e) => setText(e.target.value)} />
      <div role="status" className="el-people-form__told">
        {asks && <p>{w("ruleAsk")}</p>}
        {meaning?.whichMoney && <p>{w("ruleMoney")}</p>}
        {meaning?.watched === false && <p>{w("ruleSilent")}</p>}
      </div>
      {meaning && !meaning.op && pick(w("ruleMeans"), op, setOp, RULE_OPS.map((o) => ({ value: o, label: w(`op.${o}`) })))}
      {meaning && !meaning.kind && pick(w("ruleAbout"), kind, setKind, RULE_KINDS.map((k) => ({ value: k, label: w(`kind.${k}`) })))}
    </FormDialog>
  );
}

/** At most this many places stand under the field: two or three letters are enough for every one. */
const PLACES_AT_ONCE = 6;

/** A city or a country by its first letters: arrow keys move in the list, Enter takes one, Esc closes the list first. */
function PlaceField({ ref, choices, start, picked, error, onPick }: { ref: Ref<HTMLInputElement>; choices: Choices; start: string; picked: boolean; error: string | null; onPick: (id: string | null) => void }) {
  const { w, lang } = useWords();
  const id = useId();
  const [typed, setTyped] = useState(start);
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const find = useMemo(() => findPlaces(choices, lang), [choices, lang]);
  const found = open ? find(typed).slice(0, PLACES_AT_ONCE) : [];
  const take = (place: { id: string; name: string }) => { setTyped(place.name); setOpen(false); onPick(place.id); };
  const keys = (e: KeyboardEvent) => {
    // While the keyboard still writes a word (an input method), Enter and the arrows belong to it.
    if (e.nativeEvent.isComposing || !found.length) return;
    if (e.key === "ArrowDown" || e.key === "ArrowUp") {
      e.preventDefault();
      setActive((active + (e.key === "ArrowDown" ? 1 : found.length - 1)) % found.length);
    } else if (e.key === "Enter") {
      e.preventDefault();
      take(found[active]);
    } else if (e.key === "Escape") {
      e.preventDefault();
      e.stopPropagation();
      setOpen(false);
    }
  };
  // Left with a whole name in it, the field means that place.
  const leave = () => {
    setOpen(false);
    const whole = !picked && find(typed).find((place) => same(place.name, typed));
    if (whole) take(whole);
  };
  return (
    <div className="el-people-country">
      <TextField ref={ref} label={w("place")} hint={picked ? undefined : w("placeHint")} error={error} value={typed} maxLength={80} autoComplete="off" spellCheck={false}
        role="combobox" aria-expanded={found.length > 0} aria-controls={`${id}-list`} aria-autocomplete="list" aria-activedescendant={found.length ? `${id}-${active}` : undefined}
        onChange={(e) => { setTyped(e.target.value); setOpen(true); setActive(0); onPick(null); }} onKeyDown={keys} onBlur={leave} />
      <ul id={`${id}-list`} role="listbox" aria-label={w("place")} hidden={!found.length}>
        {found.map((place, i) => (
          <li key={place.id} id={`${id}-${i}`} role="option" aria-selected={i === active} dir="auto" onMouseDown={(e) => e.preventDefault()} onMouseEnter={() => setActive(i)} onClick={() => take(place)}>{place.name}</li>
        ))}
      </ul>
      <p className="el-caption" role="status">{open && typed.trim() && !found.length ? w("placeNone") : ""}</p>
    </div>
  );
}

/** Where a person is: one place of the list, a city or only the country. */
export function WherePerson({ name, start, choices, onSave, onClose }: { name: string; start?: Where; choices: Choices; onSave: (place: string) => Promise<void>; onClose: () => void }) {
  const { w } = useWords();
  const [place, setPlace] = useState(start?.id ?? null);
  const [error, setError] = useState<string | null>(null);
  const field = useRef<HTMLInputElement>(null);
  const save = async () => {
    if (place) return onSave(place);
    setError(w("placeMissing"));
    field.current?.focus();
  };
  return (
    <FormDialog title={w("whereIs", { name })} about={w("whereWhy")} save={w("save")} onSave={save} onClose={onClose}>
      <PlaceField ref={field} choices={choices} start={start?.name ?? ""} picked={place !== null} error={error} onPick={(id) => { setPlace(id); setError(null); }} />
    </FormDialog>
  );
}
