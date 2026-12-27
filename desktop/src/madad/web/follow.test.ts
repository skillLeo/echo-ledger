import { beforeEach, describe, expect, it } from "vitest";
import type { CallEvent, CheckCard, LineRecord } from "../store/events";
import type { Clock } from "../store/lineStore";
import { fastCall, snapshotParts } from "../store/testCall";
import { follow, WAIT_MS, type Follower } from "./follow";
import { readMessage, type CallListener, type CallSource } from "./source";
import { cutCard, withoutRules } from "./withoutRules";

/** Time that goes on only when it is told to. */
function handClock() {
  let now = 1_000;
  let waiting: { at: number; run: () => void }[] = [];
  const clock: Clock = {
    now: () => now,
    later: (run, ms) => void waiting.push({ at: now + ms, run }),
    frame: (run) => void waiting.push({ at: now + 16, run: () => run(now) }),
  };
  const go = (ms: number) => {
    const end = now + ms;
    for (;;) {
      const next = waiting.filter(({ at }) => at <= end).sort((a, b) => a.at - b.at)[0];
      if (!next) break;
      waiting = waiting.filter((one) => one !== next);
      now = Math.max(now, next.at);
      next.run();
    }
    now = end;
  };
  /** `waits`: how much is still to come by itself. */
  return { clock, go, waits: () => waiting.length };
}

/** A source in the test's hand: it says which streams were opened, and which are still open. */
function handSource() {
  const streams: { from: number | undefined; listener: CallListener; open: boolean }[] = [];
  const source: CallSource = {
    open(from, listener) {
      const stream = { from, listener, open: true };
      streams.push(stream);
      return () => void (stream.open = false);
    },
  };
  return { source, streams, newest: () => streams[streams.length - 1], openNow: () => streams.filter(({ open }) => open).length };
}

const CALL = fastCall({ minutes: 1, facts: true });
const end = (follower: Follower) => {
  const store = follower.store();
  return { ids: store.lists.all.ids(), lines: store.lists.all.ids().map((id) => store.line(id)?.record), call: store.call(), last: store.last() };
};
const whole = () => {
  const hand = handSource();
  const { clock, go } = handClock();
  const follower = follow(hand.source, clock);
  CALL.forEach((message) => hand.newest().listener.message(message));
  go(5_000);
  return end(follower);
};
/** The whole call in one answer, in parts. */
const answer = (partBytes: number, more: { card?: CheckCard } = {}) => {
  const { lines, call, last } = whole();
  const { state, agreed, card, say } = call;
  return snapshotParts(lines as LineRecord[], { call: state!, agreed, card, say, ...more }, { seq: last, at_ms: 60_000 }, partBytes);
};

let hand: ReturnType<typeof handSource>;
let time: ReturnType<typeof handClock>;
let follower: Follower;
const give = (messages: CallEvent[]) => messages.forEach((message) => hand.newest().listener.message(message));
beforeEach(() => {
  hand = handSource();
  time = handClock();
  follower = follow(hand.source, time.clock);
});

describe("following a call", () => {
  it("opens one stream, for the whole call so far, and keeps it", () => {
    expect(follower.now().status).toBe("opening");
    give(CALL);
    time.go(60_000);
    expect(hand.streams.map(({ from }) => from)).toEqual([undefined]);
    expect(hand.openNow()).toBe(1);
    expect(follower.now().status).toBe("following");
    expect(end(follower)).toEqual(whole());
  });

  it("asks at once for a message that was left out, also while others keep coming", () => {
    give(CALL.slice(0, 50));
    time.go(WAIT_MS.first);
    give(CALL.slice(51, 52));
    expect(hand.streams.map(({ from }) => from)).toEqual([undefined, 51]);
    expect(hand.openNow()).toBe(1);
    give(CALL.slice(50));
    expect(end(follower)).toEqual(whole());
  });

  it("hears nothing more from the stream it left", () => {
    give(CALL.slice(0, 50));
    time.go(WAIT_MS.first);
    give(CALL.slice(51, 52));
    const [old] = hand.streams;
    old.listener.message(CALL[50]);
    old.listener.refused();
    old.listener.lost();
    expect(follower.store().last()).toBe(50);
    expect(follower.now().status).toBe("following");
  });

  it("never opens streams quickly one after the other, and never gives up", () => {
    give(CALL.slice(0, 50));
    // Each new stream leaves the same message out again.
    for (let s = 0; s < 120; s++) {
      give(CALL.slice(51, 53));
      time.go(1_000);
    }
    expect(hand.streams.length).toBeGreaterThan(5);
    expect(hand.streams.length).toBeLessThan(11);
    give(CALL.slice(50));
    expect(end(follower)).toEqual(whole());
  });

  it("leaves a slow line alone while a long call is still coming", () => {
    const parts = answer(8_000);
    expect(parts.length).toBeGreaterThan(3);
    for (const part of parts) {
      give([part]);
      time.go(WAIT_MS.first - 100);
    }
    expect(hand.streams).toHaveLength(1);
    // The same, when the last part does not come at all.
    hand = handSource();
    follower = follow(hand.source, time.clock);
    give(parts.slice(0, -1));
    time.go(WAIT_MS.first * 2);
    expect(hand.streams.map(({ from }) => from)).toEqual([undefined, undefined]);
  });

  it("asks for the whole call again when a part of it was lost, though new messages go on", () => {
    const parts = answer(8_000);
    give(parts.filter((_, i) => i !== 1));
    const { last, call } = whole();
    for (let i = 1; i <= 5; i++) {
      give([{ v: 1, seq: last + i, type: "call.state", call: CALL[0].call, at_ms: 60_000, data: call.state! }]);
      time.go(1_000);
    }
    expect(hand.streams.map(({ from }) => from)).toEqual([undefined, undefined]);
    give(answer(8_000));
    expect(end(follower).ids).toEqual(whole().ids);
  });

  it("goes on after the line was lost, and says so only then", () => {
    give(CALL.slice(0, 80));
    const { listener } = hand.newest();
    listener.lost();
    expect(follower.now().status).toBe("lost");
    time.go(10_000);
    expect(hand.streams).toHaveLength(1); // the source tries again by itself
    listener.found();
    expect(follower.now().status).toBe("following");
    give(CALL.slice(80));
    expect(end(follower)).toEqual(whole());
  });
});

describe("the end", () => {
  it("keeps everything when the call is over, and closes the stream", () => {
    give(CALL);
    hand.newest().listener.over();
    time.go(60_000);
    expect(follower.now().status).toBe("over");
    expect(follower.now().time.running).toBe(false);
    expect(hand.openNow()).toBe(0);
    expect(hand.streams).toHaveLength(1);
    expect(end(follower)).toEqual(whole());
  });

  it("keeps nothing of a call it may not see any more", () => {
    give(CALL);
    const had = follower.store();
    const seen: string[] = [];
    follower.subscribe(() => seen.push(`${follower.now().status} ${follower.store() === had}`));
    hand.newest().listener.refused();
    expect(seen).toEqual(["refused false"]);
    expect(end(follower)).toEqual({ ids: [], lines: [], call: {}, last: 0 });
    expect(follower.now().time).toEqual({ ms: 0, running: false });
    give(CALL);
    time.go(60_000);
    expect(end(follower).ids).toEqual([]);
    expect(hand.streams).toHaveLength(1);
  });

  it("stops without a word to the call", () => {
    give(CALL.slice(0, 50));
    follower.stop();
    expect(hand.openNow()).toBe(0);
    give(CALL.slice(60));
    time.go(60_000);
    expect(follower.store().last()).toBe(50);
    expect(hand.streams).toHaveLength(1);
  });

  it("leaves nothing that goes on by itself: stopped, or without its right, while a message is missing", () => {
    give(CALL.slice(0, 50));
    give(CALL.slice(60, 61));
    expect(follower.store().askFrom()).toBe(51);
    hand.newest().listener.refused();
    time.go(60_000);
    expect(time.waits()).toBe(0);

    follower = follow(hand.source, time.clock);
    give(CALL.slice(0, 50));
    give(CALL.slice(60, 61));
    follower.stop();
    time.go(60_000);
    expect(time.waits()).toBe(0);
  });
});

describe("the time of the call", () => {
  const live = CALL[0];
  const at = (seq: number, at_ms: number): CallEvent => ({ ...(CALL[1] as CallEvent), seq, at_ms });

  it("runs by itself and is set again only when it is off", () => {
    give([live]);
    const first = follower.now();
    expect(first.time).toEqual({ ms: 0, running: true });
    time.go(10_000);
    give([at(2, 10_400)]);
    expect(follower.now()).toBe(first);
    give([at(3, 14_000)]);
    expect(follower.now().time).toEqual({ ms: 14_000, running: true });
  });

  it("stands while the recording is paused", () => {
    give([live]);
    time.go(5_000);
    if (live.type !== "call.state") throw new Error("the first message says how the call stands");
    give([{ ...live, seq: 2, at_ms: 5_000, data: { ...live.data, state: "paused" } }]);
    expect(follower.now().time).toEqual({ ms: 5_000, running: false });
  });

  it("tells the page a few times while a long call comes in at once, not with every message", () => {
    let told = 0;
    follower.subscribe(() => (told += 1));
    give(CALL);
    time.go(1_000);
    expect(told).toBeLessThan(4);
  });
});

/** As the web page follows (CallPage.tsx). */
const asPage = () => {
  hand = handSource();
  follower = follow(withoutRules(hand.source), time.clock);
};

describe("what a web page may know of a card", () => {
  beforeEach(asPage);
  const RULE = "never below 40,000";
  const card = { id: "card-1", check: 6, level: "care", title_key: "check.your_rule", vars: { rule: RULE }, proof: [{ kind: "rule", text: RULE }], why: { line_id: "me-1" } } as unknown as CheckCard;
  const other = { ...card, check: 1, title_key: "check.money", proof: [] } as unknown as CheckCard;

  it("cuts a card with a rule of the person's own to its title", () => {
    const titleOnly = { id: "card-1", check: 6, level: "care", title_key: "check.your_rule", private: true };
    expect(cutCard(card)).toEqual(titleOnly);
    expect(cutCard({ ...card, check: 1 } as CheckCard)).toEqual({ ...titleOnly, check: 1 });
    expect(cutCard({ ...other, private: true } as unknown as CheckCard)).toEqual({ ...titleOnly, check: 1, title_key: "check.money" });
    expect(cutCard(other)).toBe(other);
  });

  it("cuts it before anything keeps it, from a message and from the whole call", () => {
    const [state] = CALL;
    give([state, { ...state, seq: 2, type: "check.card", data: { card } } as CallEvent]);
    expect(follower.store().call().card?.id).toBe("card-1");
    expect(JSON.stringify(follower.store().call())).not.toContain(RULE);
    give(answer(65_536, { card }));
    expect(follower.store().call().card?.id).toBe("card-1");
    expect(JSON.stringify(follower.store().call())).not.toContain(RULE);
  });
});

describe("a rule in other places", () => {
  beforeEach(asPage);
  const RULE = "never below 40,000";
  const rule = { kind: "rule", rule_id: "r1", text: RULE };
  const heard = { kind: "this_call", line_id: "me-1", fact_id: "f" };
  const say = { id: "say-1", text: `We go ${RULE}`, lang: "en", why: { line_id: "me-1" }, sources: [heard, rule] };
  const clean = { ...say, id: "say-0", text: "Fine.", sources: [heard] };
  const agreed = { state: "open", items: [{ id: "a", version: 1, deal: { value: {}, proof: [heard, rule] }, offer: { value: {}, by: "me", state: "proposed", proof: [rule] } }] };
  const message = (seq: number, type: string, data: unknown) => ({ ...CALL[0], seq, type, data }) as CallEvent;
  const known = () => follower.store().call();

  it("shows no sentence that leans on a rule, nor the one before it", () => {
    give([CALL[0], message(2, "say.text", clean)]);
    expect(known().say?.id).toBe("say-0");
    give([message(3, "say.text", say)]);
    expect(known().say).toBeUndefined();
    expect(follower.store().last()).toBe(3);
  });

  it("takes a sentence that came without anything in it for none: it only takes the one before it away", () => {
    give([CALL[0], message(2, "say.text", clean)]);
    expect(known().say?.id).toBe("say-0");
    give([message(3, "say.text", {})]);
    expect(known().say).toBeUndefined();
  });

  it("keeps an agreed point without its rule", () => {
    give([CALL[0], message(2, "agreed.changed", agreed)]);
    expect(known().agreed?.items[0].deal?.proof).toEqual([heard]);
    // Only a rule stood behind the offer, so its value is the rule's own number: it goes with it.
    expect(known().agreed?.items[0].offer).toBeUndefined();
  });

  it("keeps no point at all when only a rule stood behind it, and touches no other", () => {
    const point = (id: string, deal: unknown) => ({ id, version: 1, topic: "price", deal });
    const value = { kind: "money", amount: "40000" };
    const own = point("own", { value, proof: [rule] });
    const others = [point("heard", { value, proof: [heard] }), point("by-hand", { value, proof: [] }), { id: "empty", version: 1, topic: "price" }];
    give([CALL[0], message(2, "agreed.changed", { state: "draft", items: [own, ...others] })]);
    expect(known().agreed).toEqual({ state: "draft", items: others });
  });

  it("cuts both from the whole call too", () => {
    const [part] = answer(65_536);
    give([{ ...part, data: { ...part.data, say, agreed } } as unknown as CallEvent]);
    expect(known().say).toBeUndefined();
    expect(known().agreed?.items).toHaveLength(1);
    expect(JSON.stringify(known())).not.toContain(RULE);
  });
});

describe("the call window itself", () => {
  it("follows without that: the person sees their own rules there", () => {
    const card = { id: "card-1", check: 6, level: "red", title_key: "check.your_rule", vars: { op: "at_least" }, proof: [{ kind: "rule", rule_id: "r", text: "never below 40,000" }], why: { line_id: "me-1" } };
    give([CALL[0], { ...CALL[0], seq: 2, type: "check.card", data: { card } } as unknown as CallEvent]);
    expect(follower.store().call().card).toEqual(card);
  });
});

describe("reading a message", () => {
  it("takes only a message of the contract, and says nothing about the rest", () => {
    const good = { v: 1, seq: 4, type: "line.final", call: "c", at_ms: 5, data: { line: {} as LineRecord } };
    expect(readMessage(JSON.stringify(good))).toEqual(good);
    for (const bad of ["", "{", "null", "[]", "7", JSON.stringify({ ...good, v: 2 }), JSON.stringify({ ...good, seq: "4" }), JSON.stringify({ ...good, data: null }), 5, undefined]) expect(readMessage(bad)).toBeUndefined();
  });
});
