// The Linux tests on CircleCI (.circleci) are GitHub's own workflows, done by run-job.py on another machine. This holds the
// two together: every part of every mode has its job there, only a branch named cc/… starts one, and no secret is near.
// Run: node --test tools/circleci.test.mjs
import { test } from "node:test";
import assert from "node:assert/strict";
import { existsSync, readFileSync } from "node:fs";

const at = (path) => new URL(`../${path}`, import.meta.url);
const read = (path) => readFileSync(at(path), "utf8");
const config = read(".circleci/config.yml");
const script = read(".circleci/run-job.py");

/** The blocks under a key, each with its name: the lines deeper than `depth` spaces that follow "name:". */
function blocks(text, key, depth) {
  const lines = text.split("\n");
  const start = lines.findIndex((line) => line === `${" ".repeat(depth)}${key}:`);
  assert.ok(start >= 0, `no "${key}:"`);
  const out = {};
  let name = null;
  for (const line of lines.slice(start + 1)) {
    if (line.trim() === "" || line.trim().startsWith("#")) continue;
    const deep = line.match(/^ */)[0].length;
    if (deep <= depth) break;
    const found = deep === depth + 2 ? line.match(/^\s*([\w-]+):\s*(.*)$/) : null;
    if (found) out[(name = found[1])] = found[2] ? `${found[2]}\n` : "";
    else out[name] += `${line}\n`;
  }
  return out;
}

const flows = blocks(config, "workflows", 0);

/** The jobs of a workflow there, each as its parameters. */
const jobsOf = (flow) => flow.split(/^ {6}- github-job:\n/m).slice(1).map((text) => Object.fromEntries([...text.matchAll(/^ {10}([\w-]+): (.+)$/gm)].map((one) => [one[1], one[2]])));
const jobs = Object.entries(flows).flatMap(([flow, text]) => jobsOf(text).map((job) => ({ flow, ...job })));

/** Which workflows a branch starts: every pattern of a `when` has to fit the whole name, and none under `not`. */
function started(branch) {
  return Object.entries(flows).filter(([, text]) => {
    const when = text.slice(0, text.indexOf("    jobs:"));
    const patterns = [...when.matchAll(/(not:\s+)?matches: \{ pattern: '([^']+)', value: << pipeline\.git\.branch >> \}/g)];
    assert.ok(patterns.length > 0, "a workflow without a `when` starts for every branch");
    assert.equal(patterns.length, when.match(/pattern:/g).length, "a pattern this test can't read");
    return patterns.every(([, not, pattern]) => new RegExp(`^(?:${pattern})$`).test(branch) === !not);
  }).map(([name]) => name);
}

test("only a branch named cc/… starts anything, and its name says what", () => {
  for (const branch of ["main", "v1.1", "v1.1.0", "madad/main", "madad/MQ-14", "ci/madad-12", "cc", "cc/", "accc/web-1", "fix-web/cc/web-1", "pull/12/head", ""]) assert.deepEqual(started(branch), [], branch);
  assert.deepEqual(Object.keys(flows).sort(), ["core", "crates", "desktop", "files", "front", "maria", "relay", "rust", "web"]);
  for (const kind of ["core", "crates", "front", "relay"]) assert.deepEqual(started(`cc/${kind}-1a2b`), [kind], kind);
  for (const [branch, flow] of [["cc/web-1a2b", "web"], ["cc/files-120000-1a2b", "files"], ["cc/maria-1a2b", "maria"], ["cc/desk-1a2b", "desktop"], ["cc/rust-1a2b", "rust"]]) assert.deepEqual(started(branch), [flow], branch);
  assert.deepEqual(started("cc/m13").sort(), ["desktop", "maria", "rust", "web"]);
});

test("every job there is a job of ours, with its own name", () => {
  assert.ok(jobs.length > 15);
  assert.equal(new Set(jobs.map((job) => job.name)).size, jobs.length);
  for (const job of jobs) {
    const path = `.github/workflows/${job.workflow}.yml`;
    if (!existsSync(at(path)) && job.more?.includes("--may-lack")) continue;
    assert.ok(job.job in blocks(read(path), "jobs", 0), `${path} has no job "${job.job}" (${job.name})`);
  }
});

const picks = (job) => Object.fromEntries([...(job.more ?? "").matchAll(/--pick (\w+)=(\S+)/g)].map((one) => [one[1], one[2]]));

test("every mode and every part of the suites has exactly one job, and the summary waits for each", () => {
  for (const [flow, workflow] of [["maria", "web-mariadb"], ["desktop", "desktop-tests"]]) {
    const text = read(`.github/workflows/${workflow}.yml`);
    const list = (key) => text.match(new RegExp(`^ {8}${key}: \\[(.+)\\]$`, "m"))[1].split(",").map((one) => one.trim());
    const [modes, parts] = [list("mode"), list("part")];
    assert.equal(Number(text.match(/^ {2}PARTS: (\d+)$/m)[1]), parts.length, `${workflow}: PARTS and its list of parts`);
    const mine = jobs.filter((job) => job.flow === flow);
    const tests = mine.filter((job) => job.job === "tests").map((job) => `${picks(job).mode} ${picks(job).part}`);
    assert.deepEqual(tests.sort(), modes.flatMap((mode) => parts.map((part) => `${mode} ${part}`)).sort(), workflow);
    const waits = [...flows[flow].slice(flows[flow].indexOf("requires:")).matchAll(/- ([\w-]+): \[success, failed\]/g)].map((one) => one[1]);
    assert.deepEqual(waits.sort(), mine.filter((job) => job.job !== "summary").map((job) => job.name).sort(), `${workflow}: what its summary waits for`);
    // Its other jobs too, so a new one is not forgotten there.
    assert.deepEqual([...new Set(mine.map((job) => job.job))].sort(), Object.keys(blocks(text, "jobs", 0)).sort(), workflow);
  }
});

test("Web runs there in both of its modes, every part once, and money and locks once", () => {
  const web = jobs.filter((job) => job.flow === "web");
  // They stand in web.yml as JSON, or as the matrix itself.
  const text = read(".github/workflows/web.yml").replaceAll('\\"', '"');
  const modes = [...text.matchAll(/\{"label":"([^"]+)","flags_on":"([^"]*)"\}|- label: (.+)\n\s+flags_on: (?:''|(\w+))$/gm)].map((one) => JSON.stringify({ label: one[1] ?? one[3], flags_on: one[2] ?? one[4] ?? "" }));
  assert.equal(new Set(modes).size, 2, "the modes of web.yml");
  for (const mode of new Set(modes)) {
    const parts = web.filter((job) => job.more?.includes(`'${mode}'`)).map((job) => job.more.match(/--part (\d+)\/(\d+)$/).slice(1).map(Number));
    assert.ok(parts.length > 0, mode);
    assert.deepEqual(parts.map(([part]) => part).sort(), parts.map((_, n) => n + 1), mode);
    assert.ok(parts.every(([, of]) => of === parts.length), mode);
  }
  assert.equal(web.filter((job) => job.job === "money").length, 1);
});

test("the relay runs there in every part of its list, once in the whole Rust run and once in its own", () => {
  const parts = read(".github/workflows/relay.yml").match(/^ {8}part: \[(.+)\]$/m)[1].split(",").map((one) => one.trim()).sort();
  for (const flow of ["relay", "rust"]) assert.deepEqual(jobs.filter((job) => job.flow === flow && job.workflow === "relay").map((job) => picks(job).part).sort(), parts, flow);
});

test("a small run has one machine, runs a job of the whole run, and only what its commit names", () => {
  const small = Object.fromEntries(["core", "crates", "front"].map((flow) => [flow, jobs.filter((job) => job.flow === flow)]));
  for (const [flow, list] of Object.entries(small)) {
    assert.equal(list.length, 1, flow);
    assert.ok(jobs.some((job) => ["desktop", "rust"].includes(job.flow) && job.workflow === list[0].workflow && job.job === list[0].job), flow);
  }
  // The whole part 1 of 1, or files would be missing without a word.
  assert.match(small.front[0].more, /--also types .*--pick part=1 --env PARTS=1 --asked$/);
  assert.match(small.crates[0].more, /--asked$/);
  // What a commit can name for each: the runner reads these lines, and config.yml's first lines tell them.
  for (const line of ["test: ", "front: ", "crate: "]) assert.ok(config.includes(`"${line}`), line);
});

test("a run that nobody wants any more ends before it loads anything", () => {
  const steps = config.slice(config.indexOf("    steps:\n"));
  assert.ok(steps.indexOf("name: Is it still wanted") > 0 && steps.indexOf("name: Is it still wanted") < steps.indexOf("- checkout"));
});

test("run-job.py knows every action these jobs use", () => {
  const known = [...script.slice(script.indexOf("ACTIONS = {")).split("\n}")[0].matchAll(/^ {4}"([^"]+)":/gm)].map((one) => one[1]);
  assert.ok(known.includes("actions/checkout"));
  for (const job of jobs) {
    const path = `.github/workflows/${job.workflow}.yml`;
    if (!existsSync(at(path))) continue;
    for (const [, action] of blocks(read(path), "jobs", 0)[job.job].matchAll(/uses: ([^@\s]+)@/g)) assert.ok(known.includes(action), `${job.workflow}, ${job.job}: ${action}`);
  }
});

test("no secret is near: the setup asks for none, and none of these jobs uses one", () => {
  assert.doesNotMatch(config, /\bcontext:|\$\{?\w*(TOKEN|SECRET|PASSWORD|KEY)\b|add_ssh_keys|setup_remote_docker|\borbs:/i);
  for (const job of jobs) {
    const path = `.github/workflows/${job.workflow}.yml`;
    if (existsSync(at(path))) assert.doesNotMatch(blocks(read(path), "jobs", 0)[job.job], /secrets\.|github\.token/, `${job.workflow}, ${job.job}`);
  }
});
