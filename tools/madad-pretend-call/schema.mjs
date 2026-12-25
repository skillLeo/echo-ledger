// A small checker for JSON Schema (draft 2020-12). It knows only the keywords docs/madad-contract.schema.json uses, so
// that file stays the one place that says what a message looks like. A keyword it does not know stops it at once: a
// rule somebody adds to the schema is never left out without a word.
//
// Fields the schema does not name are allowed, because every reader of the contract ignores them. They are listed, so a
// wrongly spelled name is seen.

import { isDeepStrictEqual } from 'node:util';

const isObject = (value) => typeof value === 'object' && value !== null && !Array.isArray(value);

const TYPES = {
  array: Array.isArray,
  boolean: (value) => typeof value === 'boolean',
  integer: Number.isInteger,
  null: (value) => value === null,
  number: (value) => typeof value === 'number',
  object: isObject,
  string: (value) => typeof value === 'string',
};

/** Keywords that explain and never refuse anything. */
const NOTES = new Set(['$schema', '$id', '$defs', '$comment', 'title', 'description', 'examples']);

/** What one value got wrong, and the fields nobody named. `path` is where the checker stands now. */
class Report {
  constructor() {
    this.path = [];
    this.errors = [];
    this.fields = new Map();
  }

  fail(text, value) {
    this.errors.push({ path: written(this.path), text, value });
    return false;
  }

  /** `names`: the fields a schema names at this object; `null` when any field is welcome there. */
  names(object, names) {
    const seen = this.fields.get(object);
    if (seen) seen.known.push(names);
    else this.fields.set(object, { path: [...this.path], known: [names] });
  }

  unknown() {
    const found = [];
    for (const [object, { path, known }] of this.fields) {
      if (known.includes(null)) continue;
      for (const key of Object.keys(object)) if (!known.some((names) => names.has(key))) found.push(written([...path, key]));
    }
    return found;
  }
}

/** data, line, facts, 0, state → data.line.facts[0].state */
const written = (path) => path.map((key, i) => (typeof key === 'number' ? `[${key}]` : i ? `.${key}` : key)).join('');

/**
 * One function for each keyword: its argument in, a check out. A check gets the value and a report (none inside `if` and
 * `contains`, where only yes or no counts) and says whether the value passes. A value of another type passes: `type` says no.
 */
const KEYWORDS = {
  type(wanted) {
    const names = [wanted].flat();
    return (value, report) => names.some((name) => TYPES[name](value)) || refuse(report, `is not ${names.join(' or ')}`, value);
  },
  const: (wanted) => (value, report) => isDeepStrictEqual(value, wanted) || refuse(report, `is not ${JSON.stringify(wanted)}`, value),
  enum: (wanted) => (value, report) => wanted.includes(value) || refuse(report, `is not one of ${wanted.join(', ')}`, value),
  minimum: (least) => (value, report) => typeof value !== 'number' || value >= least || refuse(report, `is below ${least}`, value),
  maximum: (most) => (value, report) => typeof value !== 'number' || value <= most || refuse(report, `is above ${most}`, value),
  minLength: (least) => (value, report) =>
    typeof value !== 'string' || [...value].length >= least || refuse(report, `has fewer than ${least} characters`, value),
  pattern(source) {
    const pattern = new RegExp(source, 'u');
    return (value, report) => typeof value !== 'string' || pattern.test(value) || refuse(report, `does not match ${source}`, value);
  },
  minItems: (least) => (value, report) =>
    !Array.isArray(value) || value.length >= least || refuse(report, `has ${value.length} entries and needs at least ${least}`),
  maxItems: (most) => (value, report) =>
    !Array.isArray(value) || value.length <= most || refuse(report, `has ${value.length} entries and takes at most ${most}`),
  uniqueItems: () => (value, report) =>
    !Array.isArray(value) ||
    value.every((item, i) => !value.slice(0, i).some((other) => isDeepStrictEqual(other, item))) ||
    refuse(report, 'has the same entry twice', value),
  items(schema, compile) {
    const check = compile(schema);
    return (value, report) => !Array.isArray(value) || every(value.keys(), (i) => at(report, i, check, value[i]));
  },
  contains(schema, compile) {
    const check = compile(schema);
    return (value, report) => !Array.isArray(value) || value.some((item) => check(item)) || refuse(report, 'has no entry of the kind needed here');
  },
  required: (names) => (value, report) =>
    !isObject(value) || every(names, (name) => Object.hasOwn(value, name) || refuse(report, `has no "${name}"`)),
  properties(schemas, compile) {
    const names = new Set(Object.keys(schemas));
    const checks = Object.entries(schemas).map(([name, schema]) => [name, compile(schema)]);
    return (value, report) => {
      if (!isObject(value)) return true;
      report?.names(value, names);
      return every(checks, ([name, check]) => !Object.hasOwn(value, name) || at(report, name, check, value[name]));
    };
  },
  additionalProperties(allowed) {
    if (allowed !== true) throw new Error('schema: additionalProperties must be true, a reader ignores fields it does not know');
    return (value, report) => {
      if (isObject(value)) report?.names(value, null);
      return true;
    };
  },
  allOf(schemas, compile) {
    const checks = schemas.map((schema) => compile(schema));
    return (value, report) => every(checks, (check) => check(value, report));
  },
  if(condition, compile, { then: yes = true, else: no = true }) {
    const [test, whenTrue, whenFalse] = [condition, yes, no].map((schema) => compile(schema));
    return (value, report) => (test(value) ? whenTrue : whenFalse)(value, report);
  },
};

/** Every check runs, also after one that failed, so one look shows every mistake. */
function every(list, passes) {
  let ok = true;
  for (const item of list) if (!passes(item)) ok = false;
  return ok;
}

const refuse = (report, text, value) => (report ? report.fail(text, value) : false);

/** Runs `check` on the part of the value named `key`. */
function at(report, key, check, value) {
  report?.path.push(key);
  const ok = check(value, report);
  report?.path.pop();
  return ok;
}

/**
 * Turns the part of a schema named by `ref` (for example `#/$defs/fact`, or `#` for all of it) into a function that
 * checks a value: { errors: [{ path, text, value }], unknown: [path] }.
 */
export function checker(root, ref = '#') {
  const refs = new Map();

  /** The check of a `$ref`, made once; a schema may name itself. */
  function resolve(name) {
    if (!refs.has(name)) {
      if (!/^#(\/|$)/.test(name)) throw new Error(`schema: ${name} is not in this file`);
      const part = name.split('/').slice(1).reduce((schema, key) => schema?.[key], root);
      if (part === undefined) throw new Error(`schema: there is no ${name}`);
      refs.set(name, null);
      refs.set(name, compile(part));
    }
    return (value, report) => refs.get(name)(value, report);
  }

  function compile(schema) {
    if (schema === true) return () => true;
    if (schema === false) return (value, report) => refuse(report, 'is not allowed here', value);
    const checks = [];
    for (const [keyword, argument] of Object.entries(schema)) {
      if (keyword === '$ref') checks.push(resolve(argument));
      else if (Object.hasOwn(KEYWORDS, keyword)) checks.push(KEYWORDS[keyword](argument, compile, schema));
      else if (!NOTES.has(keyword) && !(['then', 'else'].includes(keyword) && 'if' in schema)) throw new Error(`schema: the keyword "${keyword}" is not known here`);
    }
    return (value, report) => every(checks, (check) => check(value, report));
  }

  const check = resolve(ref);
  return (value) => {
    const report = new Report();
    check(value, report);
    return { errors: report.errors, unknown: report.unknown() };
  };
}
