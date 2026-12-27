import assert from "node:assert/strict";
import { test } from "node:test";
import { heardForPerson, rowsOf } from "./person.mjs";

const look = (id, status = 200) => ({ method: "GET", path: `/api/madad/projects/${id}/before`, status });
const asks = (...people) => people.map((person, i) => ({ asks: i ? "captions" : "translated captions", person }));
const judge = (people, more = {}) => heardForPerson({ asks: asks(...people), id: "one", picked: "picked", requests: [look("one")], ...more }, "picked");

test("every stream of a call is asked for with the person who was picked, or the test says which one was not", () => {
  assert.equal(judge(["one"]).result, "passed");
  assert.equal(judge(["one", "one", "one"]).result, "passed");
  assert.equal(judge([null]).result, "FAILED");
  assert.equal(judge(["one", null]).result, "FAILED", "a later stream too");
  assert.match(judge(["one", "two"]).words, /1 of 2 .* with somebody else/);
  assert.match(judge([null]).words, /without the person/);
});

test("a recording that fails does not hide what its captions knew, and the other way round", () => {
  const [bad, good] = [{ result: "FAILED", words: "too much memory" }, { result: "passed", words: "whole" }];
  assert.deepEqual(rowsOf("person", { ...bad, heard: judge(["one"]) }).map((one) => [one.name, one.result]), [["person", "FAILED"], ["person, live captions", "passed"]]);
  assert.deepEqual(rowsOf("person", { ...good, heard: judge([null]) }).map((one) => one.result), ["passed", "FAILED"]);
  assert.deepEqual(rowsOf("held", good), [{ name: "held", ...good }], "a call with nobody to pick has one row");
});

test("nobody calls the app wrong when nobody was picked", () => {
  assert.equal(judge([]).result, "not measured");
  for (const picked of ["the list did not open", undefined]) assert.equal(judge([null], { picked }).result, "not measured");
  // As in the first run: the script said "picked", and the app had never opened the list.
  for (const requests of [[], [look("two")], [look("one", 404)]]) assert.equal(judge([null], { requests }).result, "not measured");
});
