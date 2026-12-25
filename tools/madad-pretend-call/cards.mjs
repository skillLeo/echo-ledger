// What docs/MADAD_CONTRACT.md says about the open card, the sentence to say and the deal of the call: what they may use,
// when they have to go, and how a deal is made. `refuse(rule, text)` is called for everything that breaks a rule.

import { isDeepStrictEqual } from 'node:util';
import { datesOf, isTheDay } from './dates.mjs';
import { same } from './line.mjs';
import { numbersIn } from './numbers.mjs';

/** The states of a deal in which a yes counts. */
const READ_BACK = ['reading_back', 'waiting_them', 'waiting_me'];

/** Whether two values on cards and in the deal are the same: words such as "Separate price", or a value as in a fact. */
const sameValue = (a, b) => (a.kind === 'text' || b.kind === 'text' ? isDeepStrictEqual(a, b) : same(a, b) && a.per === b.per);

const ofThisCall = (proof) => (proof ?? []).filter(({ kind }) => kind === 'this_call');

export class Cards {
  card = null;
  sentence = null;
  deal = { state: 'none', items: [] };
  /** The person or project of the last call.state, and where both sides are. */
  file = undefined;
  sides = {};
  #cards = new Set();
  #sentences = new Map();
  #secrets = [];

  /** `lines`: line id → { line, phase } as the call has shown them so far. */
  constructor(lines, refuse) {
    this.lines = lines;
    this.refuse = refuse;
  }

  /** check.card, at the time of day `wall`. */
  open(card, wall) {
    const { id, check, proof, vars, why, file_id } = card;
    const where = `card ${id}`;
    if (this.card && this.card.id !== id) this.refuse('one-card', `${where} comes while ${this.card.id} is open`);
    if (!why) this.refuse('private', `${where} has no proof and no why: only a web page gets it like that`);
    this.#fits(where, file_id);
    const line = why && this.#use(where, why, check === 7);
    for (const entry of proof ?? []) this.#prove(where, entry);
    if (line) this.#fitsItsLine(where, card, line, wall);
    if (check === 1 && vars) {
      const item = this.deal.items.find((one) => (card.topic ? one.topic.id === card.topic.id : one.deal && sameValue(one.deal.value, vars.agreed)));
      if (!item?.deal || !sameValue(item.deal.value, vars.agreed)) this.refuse('card', `${where}: agreed is not the deal of its topic in the last agreed.changed`);
    }
    if (check === 9) {
      const agreed = this.deal.state === 'agreed' && vars.item_ids.every((item) => this.deal.items.some((one) => one.id === item));
      if (!agreed) this.refuse('agreed', `${where} says that both agreed, the deal is ${this.deal.state}`);
    }
    if (card.private) {
      const rules = (proof ?? []).filter(({ kind }) => kind === 'rule').map(({ text }) => text);
      this.#secrets.push(...rules, ...(typeof vars?.limit?.value === 'number' ? [vars.limit.value] : []));
    }
    this.card = card;
    this.#cards.add(id);
  }

  /** A card or a sentence that breaks the schema was there all the same: what follows may name it. */
  lose(type, data) {
    if (type === 'check.card' && data?.card?.id) {
      this.card = { id: data.card.id };
      this.#cards.add(data.card.id);
    }
    if (type === 'say.text' && data?.id) this.sentence = { id: data.id, why: {} };
  }

  /** The value or the day a card names is the one its line says. */
  #fitsItsLine(where, { check, vars, proof = [], why }, { facts }, wall) {
    const fact = facts.find((one) => one.id === why.fact_id);
    if (fact && [1, 2, 6].includes(check) && vars.now.kind === fact.kind && !same(vars.now, fact)) this.refuse('card', `${where}: now is not the value of ${fact.id}`);
    if (check !== 4) return;
    const said = fact ? [fact] : facts;
    const fits = datesOf(wall, this.sides).some((today) => said.some((one) => isTheDay(vars.date, one, today, facts)));
    if (said.length > 0 && !fits) this.refuse('card', `${where}: its date is not the day ${fact?.id ?? why.line_id} says`);
    const days = proof.filter(({ kind }) => kind === 'calendar').map(({ date }) => date);
    if (days.length > 0 && !days.includes(vars.date)) this.refuse('card', `${where}: its proof from the calendar is about another day`);
  }

  /** check.gone */
  close({ card_id }) {
    if (this.card?.id !== card_id) this.refuse('one-card', `check.gone names ${card_id}, ${this.card?.id ?? 'no card'} is open`);
    this.card = null;
  }

  /** say.text */
  say(sentence) {
    const { id, purpose, card_id, file_id, why, text, meaning, note } = sentence;
    const where = `sentence ${id}`;
    const known = this.#sentences.get(id);
    if (known && !isDeepStrictEqual(known, sentence)) this.refuse('say', `${where} came before with another content`);
    if (card_id && !this.#cards.has(card_id)) this.refuse('say', `${where} belongs to ${card_id}, which never came`);
    this.#fits(where, file_id);
    this.#use(where, why, purpose === 'reply');
    for (const words of [text, meaning?.text, note?.text]) if (words && this.#tellsSecret(words)) this.refuse('private', `${where} holds something from a rule of our user`);
    this.sentence = sentence;
    this.#sentences.set(id, sentence);
  }

  /** say.gone */
  unsay({ id }) {
    if (this.sentence?.id !== id) this.refuse('say', `say.gone names ${id}, ${this.sentence?.id ?? 'no sentence'} is there`);
    this.sentence = null;
  }

  /** agreed.changed */
  agree(deal) {
    const { state, items, file_id } = deal;
    this.#fits('the deal', file_id);
    if (state === 'agreed' && ![...READ_BACK, 'agreed'].includes(this.deal.state)) this.refuse('agreed', `the deal goes from ${this.deal.state} to agreed without a read back`);
    for (const item of items) this.#agreeItem(item, state);
    this.deal = deal;
  }

  #agreeItem({ id, version, deal, offer }, state) {
    const old = this.deal.items.find((one) => one.id === id);
    for (const entry of [...(deal?.proof ?? []), ...(offer?.proof ?? [])]) this.#prove(`item ${id}`, entry);

    const readBack = old?.offer && old.offer.state !== 'proposed';
    if (offer && offer.state !== 'proposed') {
      if (!READ_BACK.includes(state)) this.refuse('agreed', `item ${id}: its offer is ${offer.state} while the deal is ${state}`);
      if (readBack && !isDeepStrictEqual(offer.value, old.offer.value)) this.refuse('agreed', `item ${id}: its value changed inside the read back`);
      if (offer.state !== 'read_back' && !readBack) this.refuse('agreed', `item ${id}: its offer is ${offer.state} and was not read back`);
    }

    // The offer is gone: it became the deal when both agreed, also with the value the deal had before. Otherwise it was
    // taken back. A deal that comes without an offer was made before this call, when no proof of it is from this call.
    const lines = ofThisCall(deal?.proof).map(({ line_id }) => this.lines.get(line_id)?.line).filter(Boolean);
    const made = deal && (old?.offer && !offer ? state === 'agreed' || !isDeepStrictEqual(deal, old.deal) : lines.length > 0 && !isDeepStrictEqual(deal.value, old?.deal?.value));
    if (!made) {
      if (old && version !== old.version) this.refuse('agreed', `item ${id} has version ${version} after ${old.version}, and no new deal`);
      return;
    }
    if (!readBack || !isDeepStrictEqual(old.offer.value, deal.value)) this.refuse('agreed', `item ${id}: this deal was not read back`);
    if (version !== (old?.version ?? 0) + 1) this.refuse('agreed', `item ${id} has version ${version} after ${old?.version ?? 0}`);
    const yes = lines.some(({ side, echo, facts }) => side === 'them' && !echo && facts.some((fact) => fact.kind === 'yesno' && fact.value === 'yes' && fact.ears >= 2));
    if (!yes) this.refuse('agreed', `item ${id}: its proof holds no yes of the other side that two ears heard`);
    if (!lines.some(({ side }) => side === 'me') && !deal.proof.some(({ kind }) => kind === 'user')) this.refuse('agreed', `item ${id}: its proof holds no yes of our user`);
    const said = lines.some(({ facts }) => facts.some((fact) => fact.kind === deal.value.kind && same(fact, deal.value)));
    if (!said && deal.value.kind !== 'text') this.refuse('agreed', `item ${id}: its proof holds no line with its value`);
  }

  /** call.state: before another file comes, everything of the old one goes. */
  changeFile(file_id) {
    if (this.file !== undefined && file_id !== this.file) {
      for (const [what, of] of [[`card ${this.card?.id}`, this.card], [`sentence ${this.sentence?.id}`, this.sentence], ['the deal', this.deal]]) {
        if (of?.file_id === this.file && of.items?.length !== 0) this.refuse('file', `${what} is still there, and its file ${this.file} is not`);
      }
    }
    this.file = file_id;
  }

  /**
   * Called before a line changes. `changed`: the facts that will have another state or value, as they were; `next`: the
   * new record, or null when the line goes. What stands on them has to be gone already.
   */
  before(line, changed, next) {
    const touched = ({ line_id, fact_id, quote }) => {
      if (line_id !== line.id) return false;
      if (!next || changed.some((fact) => fact.id === fact_id)) return true;
      if (fact_id) return false;
      const from = quote ? line.shown.text.indexOf(quote) : 0;
      if (quote && changed.some(({ in_shown: [start, end] }) => start < from + quote.length && from < end)) return true;
      return quote ? !next.shown.text.includes(quote) : next.shown.text !== line.shown.text;
    };
    for (const [what, message, reasons] of [
      [`card ${this.card?.id}`, 'check.gone', this.card ? [this.card.why ?? {}, ...ofThisCall(this.card.proof)] : []],
      [`sentence ${this.sentence?.id}`, 'say.gone', this.sentence ? [this.sentence.why] : []],
      ...this.deal.items.map(({ id, deal, offer }) => [`item ${id}`, 'agreed.changed', [...ofThisCall(deal?.proof), ...ofThisCall(offer?.proof)]]),
    ]) {
      if (reasons.some(touched)) this.refuse('withdrawn', `${what} stands on ${line.id}, which changes now: ${message} has to come first`);
    }
  }

  /** The file of a card, a sentence or the deal is the one of the call; without one no file was used. */
  #fits(where, file_id) {
    if (file_id !== undefined && file_id !== this.file) this.refuse('file', `${where} is made from ${file_id}, the call has ${this.file ?? 'no file'}`);
  }

  /** Whether the line and the fact may be used: settled and clear, or with `ask` an open question. Gives the line. */
  #use(where, { line_id, fact_id }, ask) {
    const { line, phase } = this.lines.get(line_id) ?? {};
    const fact = line?.facts.find((one) => one.id === fact_id);
    const open = line?.facts.find((one) => ['not', 'yesno'].includes(one.kind) && one.state !== 'clear');
    const wrong =
      !line || phase === 'gone' ? `${line_id}, which is not there`
      : phase !== 'settled' ? `${line_id} before its line.settled`
      : line.side === 'both' ? `${line_id}, and lines of both are captions only`
      : fact_id && !fact ? `${fact_id}, which is not in ${line_id}`
      : ask && fact?.state === 'ask' ? null
      : fact && (fact.state !== 'clear' || fact.value === null) ? `${fact_id}, which is ${fact.state}${fact.value === null ? ' and was never said' : ''}`
      : open ? `${line_id}, where ${open.id} (${open.kind}) is ${open.state}`
      : null;
    if (wrong) this.refuse('used', `${where} uses ${wrong}`);
    return wrong ? undefined : line;
  }

  /** A quote from this call stands in the line it names, said by that side, at that time. */
  #prove(where, proof) {
    if (proof.kind !== 'this_call') return;
    const line = this.#use(where, proof, false);
    if (!line) return;
    const { line_id, said_by, start_ms, end_ms, quote, quote_lang } = proof;
    const from = line.shown.text.indexOf(quote);
    const wrong =
      said_by !== line.side ? `was said by ${line.side}, not ${said_by}`
      : start_ms >= end_ms || start_ms < line.start_ms || end_ms > line.end_ms ? `is from ${line.start_ms} to ${line.end_ms} ms, the proof from ${start_ms} to ${end_ms} ms`
      : line.lang && quote_lang !== line.lang ? `is ${line.lang}, the quote ${quote_lang}`
      : from < 0 ? 'does not hold the quote in its shown.text'
      : null;
    if (wrong) return void this.refuse('proof', `${where}: ${line_id} ${wrong}`);
    const open = line.facts.find(({ state, in_shown: [start, end] }) => state !== 'clear' && start < from + quote.length && from < end);
    if (open) this.refuse('used', `${where} quotes ${open.id}, which is ${open.state}`);
  }

  /** Whether the words hold a limit or a sentence from a rule of our user that nobody said in the call. */
  #tellsSecret(words) {
    const saidByNow = (number) => [...this.lines.values()].some(({ line }) => line.facts.some((fact) => fact.value === number));
    const numbers = numbersIn(words);
    return this.#secrets.some((secret) => (typeof secret === 'number' ? numbers.includes(secret) && !saidByNow(secret) : words.includes(secret)));
  }
}
