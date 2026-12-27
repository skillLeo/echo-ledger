// What must be true of an agreement when the call is over: the same price stands in every place that keeps or shows it, and
// "I will see" is a yes nowhere. Each check gives its faults; none is good.

import { isDeepStrictEqual } from 'node:util';

/** The number of the green card. */
const BOTH_SAID_YES = 9;

/** The numbers of a text, however they are written: "٢٬٠٠٠ ريال" and "2,000 SAR" both give 2000. */
export const numbersIn = (text) => (text.replace(/[٠-٩۰-۹]/g, (digit) => digit.charCodeAt(0) & 0xf).match(/\d[\d,٬]*(?:[.٫]\d+)?/g) ?? [])
  .map((one) => Number(one.replace(/[,٬]/g, '').replace('٫', '.')));

/** The words between two tags of a page, without the tags in them. */
const wordsOf = (page, between) => [...page.matchAll(between)].map(([, words]) => words.replace(/<[^>]*>/g, '').trim());

const readRows = (text) => text.split('\n').filter(Boolean).map((row) => JSON.parse(row));
const newsOf = (messages) => messages.filter(({ type }) => type === 'agreed.changed').map(({ data }) => data);
const pointOf = (agreed, { topic }) => agreed?.items.find((item) => item.topic.names.en === topic);

/** The deal as a window has it that opens when the call is over: part 1 of what it gets at first. */
export function lateDeal(late) {
  const [first] = readRows(late);
  return first?.type === 'call.snapshot' && first.data.part === 1 ? first.data.agreed : undefined;
}

/** Where a price is not the one of `deal`. A place that says no number at all is wrong too. */
const otherPrices = ({ value }, places) => Object.entries(places)
  .filter(([, numbers]) => !numbers.length || numbers.some((number) => number !== value))
  .map(([place, numbers]) => `${place} says ${numbers.join(' and ') || 'no price'} and not ${value}`);

/**
 * Both said yes: a window that opens after the call has what the last one had, the server says which saved agreement is the
 * one of this call, and the saved text, the client's page and the copy they take along say the price of the call.
 */
export function keptOf({ call: { deal }, times: { messages }, late, kept, server, page }) {
  const last = newsOf(messages).at(-1);
  const record = lateDeal(late);
  const saved = server.agreements_shown;
  const shown = saved.flatMap((one) => Object.entries(one.shown));
  return [
    !isDeepStrictEqual(record, last) && `a window that opens after the call has ${JSON.stringify(record ?? null)}`,
    kept.status !== 200 && `the agreement of the call was asked for and the server said ${kept.status}`,
    kept.status === 200 && (kept.agreement !== saved.at(-1)?.id || kept.version !== saved.at(-1).version || kept.taken_back) && `the agreement of the call is ${JSON.stringify(kept)}`,
    ...otherPrices(deal, {
      'the call': [pointOf(last, deal)?.deal?.value.value].filter(Number.isFinite),
      'the record after the call': [pointOf(record, deal)?.deal?.value.value].filter(Number.isFinite),
      'the saved agreement': shown.flatMap(([, { points }]) => points.flatMap(([, value]) => numbersIn(value))),
      "the client's page": wordsOf(page?.shown ?? '', /<span class="v">(.*?)<\/span>/gs).flatMap(numbersIn),
      "the client's copy": wordsOf(page?.copy ?? '', /<dd>(.*?)<\/dd>/gs).flatMap(numbersIn),
    }),
    ...shown.filter(([, { points }]) => points.length !== 1).map(([language, { points }]) => `the saved agreement has ${points.length} points in "${language}"`),
  ].filter(Boolean);
}

/**
 * They only said "I will see", and the checking model called it a yes: the price stays an offer, no green card comes, and
 * nothing is saved. `deal.no_yes` is the line that is none.
 */
export function noYesOf({ call: { deal }, times: { messages, said }, late, kept, server }) {
  const news = newsOf(messages);
  const states = news.map(({ state }) => state).filter((state, i, all) => state !== all[i - 1]);
  const item = pointOf(news.at(-1), deal);
  const record = lateDeal(late);
  return [
    !said.find(({ line }) => line.n === deal.no_yes)?.row?.settled_at && `line ${deal.no_yes} was never settled`,
    // Our user goes on with something else, so nobody waits for their yes any more.
    states.join() !== 'draft,reading_back,waiting_them,draft' && `the agreement went ${states.join() || 'nowhere'}`,
    (item?.deal || item?.offer?.value.value !== deal.value || item.offer.value.unit !== deal.unit) && `it ends with ${JSON.stringify(item ?? null)}`,
    messages.some(({ type, data }) => type === 'check.card' && data.card.check === BOTH_SAID_YES) && 'there is a green card',
    !isDeepStrictEqual(record, news.at(-1)) && `a window that opens after the call has ${JSON.stringify(record ?? null)}`,
    server.client_agreements.length && `the server has ${server.client_agreements.length} versions`,
    kept.status !== 404 && `the agreement of the call was asked for and the server said ${kept.status}`,
  ].filter(Boolean);
}
