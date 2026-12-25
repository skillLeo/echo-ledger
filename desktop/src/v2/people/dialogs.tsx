// The small windows of People & projects: add a person, rename, put calls in a file, paste text, write what is right.
import { useId, useRef, useState, type FormEvent, type KeyboardEvent, type ReactNode, type Ref } from "react";
import { Button, Checkbox, Dialog, Select, TextArea, TextField } from "../components";
import { LABELS, type LooseCall, type PersonLabel, type PersonRow, type Where } from "./data";
import { usePlace, useWords } from "./context";
import { LABEL_WORD } from "./parts";
import { clocksOf, COUNTRIES, countryName, findCountries, type CountryRow } from "./places";
import { clockThere, dayFull } from "./when";
import type { Words } from "./words";

/** A window with one form: Enter saves, and a save that failed says so and keeps every word. */
function FormDialog({ title, about, save, ready = true, onSave, onClose, children }: {
  title: string; about?: string; save: string; ready?: boolean; onSave: () => Promise<void>; onClose: () => void; children: ReactNode;
}) {
  const { w } = useWords();
  const [busy, setBusy] = useState(false);
  const [failed, setFailed] = useState(false);
  const form = useRef<HTMLFormElement>(null);
  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (busy) return;
    setBusy(true);
    setFailed(false);
    onSave().catch(() => setFailed(true)).finally(() => setBusy(false));
  };
  return (
    <Dialog open title={title} description={about} onClose={onClose} closeLabel={w("close")}
      actions={<><Button onClick={onClose}>{w("cancel")}</Button><Button variant="primary" loading={busy} disabled={!ready} onClick={() => form.current?.requestSubmit()}>{save}</Button></>}>
      <form ref={form} className="el-people-form" onSubmit={submit} noValidate>
        {children}
        {failed && <p className="el-people-form__failed" role="alert">{w("notSaved")}</p>}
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

/** One name and one label: a new person is there with one Enter. */
export function AddPerson({ people, onAdd, onClose }: { people: readonly PersonRow[]; onAdd: (name: string, label: PersonLabel | null) => Promise<void>; onClose: () => void }) {
  const { w } = useWords();
  const [name, setName] = useState("");
  const [label, setLabel] = useState<PersonLabel | null>("client");
  const [error, setError] = useState<string | null>(null);
  const field = useRef<HTMLInputElement>(null);
  const save = async () => {
    const clean = name.trim();
    const twin = people.find((p) => same(p.name, clean));
    if (!clean || twin) {
      setError(clean ? w("nameTaken", { name: clean }) : w("nameMissing"));
      field.current?.focus();
      return;
    }
    await onAdd(clean, label);
  };
  return (
    <FormDialog title={w("add")} about={w("addAbout")} save={w("addIt")} onSave={save} onClose={onClose}>
      <TextField ref={field} label={w("name")} hint={w("nameHint")} error={error} value={name} maxLength={120} autoComplete="off" onChange={(e) => { setName(e.target.value); setError(null); }} />
      <LabelSelect value={label} onChange={setLabel} />
    </FormDialog>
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

/** "Choose myself": which calls go in whose file. */
export function FileCalls({ calls, people, onFile, onClose }: { calls: readonly LooseCall[]; people: readonly PersonRow[]; onFile: (ids: string[], personId: string) => Promise<void>; onClose: () => void }) {
  const { w } = useWords();
  const [picked, setPicked] = useState<string[]>(calls.length === 1 ? [calls[0].id] : []);
  const [person, setPerson] = useState(people[0]?.id ?? "");
  return (
    <FormDialog title={w("chooseMyself")} save={w("putThere")} ready={picked.length > 0 && !!person} onSave={() => onFile(picked, person)} onClose={onClose}>
      <CallChoices calls={calls} picked={picked} onPick={setPicked} />
      <Select label={w("whoseFile")} value={person} onChange={setPerson} options={people.map((p) => ({ value: p.id, label: p.name }))} />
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

/** At most this many countries stand under the field: two or three letters are enough for every one. */
const COUNTRIES_AT_ONCE = 6;

/** A country by its first letters: arrow keys move in the list, Enter takes one, Esc closes the list first. */
function CountryField({ ref, country, error, onPick }: { ref: Ref<HTMLInputElement>; country: string | null; error: string | null; onPick: (country: string | null) => void }) {
  const { w, lang } = useWords();
  const id = useId();
  const [typed, setTyped] = useState(country ? countryName(country, lang) : "");
  const [open, setOpen] = useState(false);
  const [active, setActive] = useState(0);
  const found = open ? findCountries(typed, lang).slice(0, COUNTRIES_AT_ONCE) : [];
  const take = (row: CountryRow) => { setTyped(row.name); setOpen(false); onPick(row.country); };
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
  return (
    <div className="el-people-country">
      <TextField ref={ref} label={w("country")} hint={country ? undefined : w("countryHint")} error={error} value={typed} maxLength={60} autoComplete="off" spellCheck={false}
        role="combobox" aria-expanded={found.length > 0} aria-controls={`${id}-list`} aria-autocomplete="list" aria-activedescendant={found.length ? `${id}-${active}` : undefined}
        onChange={(e) => { setTyped(e.target.value); setOpen(true); setActive(0); onPick(null); }} onKeyDown={keys}
        // Left with a whole name in it, the field means that country.
        onBlur={() => { setOpen(false); if (!country) { const [first] = findCountries(typed, lang); if (first && first.name.toLocaleLowerCase() === typed.trim().toLocaleLowerCase()) take(first); } }} />
      <ul id={`${id}-list`} role="listbox" aria-label={w("country")} hidden={!found.length}>
        {found.map((row, i) => (
          <li key={row.country} id={`${id}-${i}`} role="option" aria-selected={i === active} dir="auto" onMouseDown={(e) => e.preventDefault()} onMouseEnter={() => setActive(i)} onClick={() => take(row)}>{row.name}</li>
        ))}
      </ul>
      <p className="el-caption" role="status">{open && typed.trim() && !found.length ? w("countryNone") : ""}</p>
    </div>
  );
}

/** Where a person is. A country with several clocks asks which one: a guessed clock would be a wrong one for half of them. */
export function WherePerson({ name, start, onSave, onClose }: { name: string; start?: Where; onSave: (where: Where) => Promise<void>; onClose: () => void }) {
  const { words, now } = usePlace();
  const { w, lang } = words;
  const [country, setCountry] = useState(start?.country ?? null);
  const [city, setCity] = useState(start?.city ?? "");
  const [tz, setTz] = useState(start?.tz ?? "");
  const [error, setError] = useState<string | null>(null);
  const field = useRef<HTMLInputElement>(null);
  const clocks = country ? clocksOf(country, lang) : [];
  const several = clocks.length > 1;
  // A clock that came from somewhere else than this list stays as it is.
  if (several && tz && !clocks.some((c) => c.tz === tz)) clocks.push({ tz, city: tz.split("/").pop()!.replace(/_/g, " ") });
  const pick = (next: string | null) => {
    setCountry(next);
    setError(null);
    setTz(next && clocksOf(next, lang).length < 2 ? COUNTRIES[next] : "");
    // The old place's city is not in the new country.
    if (next && next !== start?.country && city === start?.city) setCity("");
  };
  const save = async () => {
    if (!country) {
      setError(w("countryMissing"));
      field.current?.focus();
      return;
    }
    await onSave({ country, tz, ...(city.trim() && { city: city.trim() }) });
  };
  return (
    <FormDialog title={w("whereIs", { name })} about={w("whereWhy")} save={w("save")} ready={!several || tz !== ""} onSave={save} onClose={onClose}>
      <CountryField ref={field} country={country} error={error} onPick={pick} />
      {several && (
        <Select label={w("clock")} value={tz} onChange={setTz}
          options={[...(tz ? [] : [{ value: "", label: w("clockChoose"), disabled: true }]), ...clocks.map((c) => ({ value: c.tz, label: words.dots(c.city, clockThere(c.tz, words, now())) }))]} />
      )}
      <TextField label={w("city")} hint={w("cityHint")} value={city} maxLength={80} autoComplete="off" onChange={(e) => setCity(e.target.value)} />
    </FormDialog>
  );
}
