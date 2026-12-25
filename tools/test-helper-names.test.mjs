// Two test files that give a helper the same name stop the whole Web run before its first test ("Cannot redeclare
// function"), and each of them alone is green. This finds it in a second, on every push.
// Run: node --test tools/test-helper-names.test.mjs
import { test } from "node:test";
import assert from "node:assert/strict";
import { readdirSync, readFileSync } from "node:fs";
import { dirname, join, relative } from "node:path";
import { fileURLToPath } from "node:url";

const root = join(dirname(fileURLToPath(import.meta.url)), "..");
const tests = join(root, "web/tests");

/** Every PHP file under web/tests, as the test run loads them. */
const files = readdirSync(tests, { recursive: true, withFileTypes: true })
  .filter((file) => file.isFile() && file.name.endsWith(".php"))
  .map((file) => join(file.parentPath, file.name))
  .sort();

/** The names a file gives to its own functions: those at the start of a line, with the file's namespace. */
export function helpersOf(php) {
  const space = php.match(/^namespace\s+([\w\\]+)\s*;/m)?.[1] ?? "";
  return [...php.matchAll(/^function\s+&?\s*(\w+)\s*\(/gm)].map((found) => `${space}\\${found[1]}`.toLowerCase());
}

test("a helper is found with its namespace, in any case, and a method or a closure is not one", () => {
  assert.deepEqual(helpersOf("<?php\nfunction wayCall(string $a): array\n{\n}\nfunction  WayCard ()\n{\n}\n"), ["\\waycall", "\\waycard"]);
  assert.deepEqual(helpersOf("<?php\nnamespace Tests\\Support;\nfunction one()\n{\n}\n"), ["tests\\support\\one"]);
  assert.deepEqual(helpersOf("<?php\nclass A\n{\n    public function two()\n    {\n    }\n}\n$b = function () {\n};\n"), []);
});

test("no two test files of the web give a helper the same name", () => {
  assert.ok(files.length > 300, `only ${files.length} files were found under web/tests`);
  const homes = new Map();
  for (const file of files) {
    for (const name of helpersOf(readFileSync(file, "utf8"))) homes.set(name, [...(homes.get(name) ?? []), relative(root, file)]);
  }
  assert.ok(homes.size > 100, `only ${homes.size} helpers were found`);
  const doubled = [...homes].filter(([, where]) => where.length > 1).map(([name, where]) => `${name.replace(/^\\/, "")}(): ${where.join(" and ")}`);
  assert.deepEqual(doubled, [], "give one of them a name of its own");
});
