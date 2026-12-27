import assert from "node:assert/strict";
import { test } from "node:test";
import { heardForPerson } from "./person.mjs";

const asks = (...people) => people.map((person, i) => ({ asks: i ? "captions" : "translated captions", person }));
const result = (...people) => heardForPerson(asks(...people), "one", "picked").result;

test("every stream of a call is asked for with the person who was picked, or the test says which one was not", () => {
  assert.equal(result("one"), "passed");
  assert.equal(result("one", "one", "one"), "passed");
  assert.equal(result(null), "FAILED");
  assert.equal(result("one", null), "FAILED", "a later stream too");
  assert.equal(result("one", "two"), "FAILED");
  assert.equal(result(), "not measured");
  assert.match(heardForPerson(asks("one", "two"), "one", "").words, /1 of 2 .* with somebody else/);
  assert.match(heardForPerson(asks(null), "one", "").words, /without the person/);
});
