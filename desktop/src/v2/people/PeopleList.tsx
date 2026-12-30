// The list of people and projects (design picture 22): who they are, what was agreed last and what is still open, the
// filters by label, one search, and the calls that are in no file yet.
import { useMemo, useState, type ReactNode } from "react";
import { Button, Chip, Icon, Icons, SearchField } from "../components";
import { LABELS, matches, shortName, type PeopleList as ListData, type PersonLabel, type PersonRow } from "./data";
import { usePlace, useWords } from "./context";
import { inOrder, Quiet, Square } from "./parts";
import { manner, rowLine } from "./rowLine";
import { lastWhen, nextWhen } from "./when";
import type { WordKey, Words } from "./words";
import { word } from "../../madad/words";

function whenLine(row: PersonRow, words: Words, now: Date): string {
  const how = manner(row.label);
  if (row.next) return words.w(`next.${how}` as WordKey, { when: nextWhen(row.next, words, now) });
  if (row.last) return words.w(`last.${how}` as WordKey, { when: lastWhen(row.last, words, now) });
  return words.w("noCallYet");
}

function PersonCard({ row, onOpen }: { row: PersonRow; onOpen: (look?: string) => void }) {
  const { words, now } = usePlace();
  const { w, n } = words;
  const interview = row.label === "interview" ? row.interview : null;
  const soon = !!row.next && new Date(row.next).toDateString() === now().toDateString();
  const done = interview ? [interview.cv && w("cv"), interview.stories > 0 && n("stories", interview.stories)].filter((x): x is string => !!x) : [];
  return (
    <li className="el-people-card" data-soon={soon || undefined}>
      <div className="el-people-card__head">
        <Square name={row.name} on={soon} />
        <div className="el-people-card__who">
          {/* The whole card opens the page: the button's own area covers it (people.css). */}
          <h2><button type="button" className="el-people-card__open" onClick={() => onOpen()}><bdi>{row.name}</bdi></button></h2>
          <p className="el-caption">{rowLine(row, words)}</p>
        </div>
      </div>
      <p className="el-people-card__when"><Icon icon={Icons.CalendarIcon} />{whenLine(row, words, now())}</p>
      <dl className="el-people-card__lines">
        <div><dt>{w(interview ? "mustHave" : "lastAgreed")}</dt><dd dir="auto">{inOrder(row.agreedLine ?? w("nothing"))}</dd></div>
        <div><dt>{w(interview ? "toPrepare" : "toSettle")}</dt>{row.openPoints?.length ? (
          <dd>{row.openPoints.map(({ text, look }) => (
            <span key={text} className="el-people-point" data-unchecked={look ? true : undefined}><span dir="auto">{inOrder(text)}</span>
              {look && <button type="button" className="el-people-mark" aria-label={`${word("fact.notChecked", words.lang)}: ${text}`} onClick={() => onOpen(look)}>{word("fact.notChecked", words.lang)}</button>}</span>
          ))}</dd>
        ) : <dd dir="auto">{inOrder(row.openLine ?? w("nothing"))}</dd>}</div>
      </dl>
      <div className="el-people-card__foot">
        {interview ? (
          <>
            {done.length > 0 && <span data-tone="good"><Icon icon={Icons.BothAgreedIcon} />{done.length > 1 ? w("and", { a: done[0], b: done[1] }) : done[0]}</span>}
            <span data-tone={interview.ready ? "quiet" : "open"}><Icon icon={interview.ready ? Icons.CheckIcon : Icons.ClockIcon} />{w(interview.ready ? "ready" : "notReady")}</span>
          </>
        ) : (
          <>
            <span data-tone={row.agreed > 0 ? "good" : "quiet"}><Icon icon={Icons.BothAgreedIcon} />{n(manner(row.label) === "meeting" ? "decisions" : "agreed", row.agreed)}</span>
            {row.open > 0
              ? <span data-tone="open"><Icon icon={Icons.ClockIcon} />{n("stillOpen", row.open)}</span>
              : <span data-tone="quiet"><Icon icon={Icons.CheckIcon} />{w("nothingOpen")}</span>}
          </>
        )}
      </div>
    </li>
  );
}

/** The calls that are in no file yet, with one suggestion when there is a reason for it. */
export function LooseCalls({ data, onFile, onChoose, filing }: { data: ListData; onFile: () => void; onChoose: () => void; filing?: boolean }) {
  const { w, n } = useWords();
  const suggested = data.suggestion && data.people.find((p) => p.id === data.suggestion!.personId);
  if (data.loose.length === 0) return null;
  return (
    <section className="el-people-loose" aria-labelledby="el-people-loose-title">
      <Square name="" icon={Icons.PhoneIcon} />
      <div className="el-people-loose__text">
        <h2 id="el-people-loose-title">{n("loose", data.looseCount ?? data.loose.length)}</h2>
        <p className="el-secondary">{suggested ? w(`loose.${data.suggestion!.reason}` as WordKey, { name: shortName(suggested.name) }) : w("loose.none")}</p>
      </div>
      <div className="el-people-loose__actions">
        {suggested && <Button variant="primary" size="lg" loading={filing} onClick={onFile}>{w("putInFile", { name: shortName(suggested.name) })}</Button>}
        {/* With nobody yet, the page's main button is to add the first one (FirstTime). */}
        <Button variant={suggested || data.people.length === 0 ? "secondary" : "primary"} size="lg" onClick={onChoose}>{w("chooseMyself")}</Button>
      </div>
    </section>
  );
}

export function PeopleList({ data, onOpen, onAdd, onFile, onChoose, menu, filing }: {
  data: ListData;
  /** `look`: the fact in it that nobody has looked at, when its mark was pressed. */
  onOpen: (id: string, look?: string) => void;
  onAdd: () => void;
  /** Puts the suggested calls in the suggested file. */
  onFile: () => void;
  onChoose: () => void;
  /** What Projects can do besides (Archived, Shared with me, sort…): the app's own menu. */
  menu?: ReactNode;
  filing?: boolean;
}) {
  const { w } = useWords();
  const [query, setQuery] = useState("");
  const [label, setLabel] = useState<PersonLabel | null>(null);
  const counts = useMemo(() => new Map(LABELS.map((l) => [l, data.people.filter((p) => p.label === l).length])), [data.people]);
  // A label whose last person went away is no filter any more.
  const chosen = label && counts.get(label) ? label : null;
  const shown = data.people.filter((p) => (!chosen || p.label === chosen) && matches(p, query));

  return (
    <>
      <header className="el-people-head">
        <div className="el-people-head__titles">
          <h1>{w("title")}</h1>
          <p className="el-secondary">{w("about")}</p>
        </div>
        <Button variant="primary" size="lg" onClick={onAdd}>{w("add")}</Button>
      </header>
      <div className="el-people-tools">
        <div className="el-people-tools__labels" role="group" aria-label={w("filter")}>
          <Chip label={w("all")} count={data.people.length} selected={!chosen} onToggle={() => setLabel(null)} />
          {LABELS.filter((l) => counts.get(l)).map((l) => (
            <Chip key={l} label={w(`labels.${l}` as WordKey)} count={counts.get(l)} selected={chosen === l} onToggle={() => setLabel(chosen === l ? null : l)} />
          ))}
        </div>
        <SearchField label={w("search")} value={query} onChange={setQuery} clearLabel={w("clearSearch")} />
        {menu}
      </div>
      {shown.length > 0
        ? <ul className="el-people-grid" aria-label={w("title")}>{shown.map((row) => <PersonCard key={row.id} row={row} onOpen={(look) => onOpen(row.id, look)} />)}</ul>
        : <Quiet title={w("noneFound")}>{w("noneFoundAbout")}</Quiet>}
      <span className="el-visually-hidden" role="status">{query || chosen ? (shown.length ? String(shown.length) : w("noneFound")) : ""}</span>
      <LooseCalls data={data} onFile={onFile} onChoose={onChoose} filing={filing} />
    </>
  );
}
