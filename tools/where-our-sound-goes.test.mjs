// Where our sound goes, and what our texts say about it.
//
// Dependency-free; run from the repository root with:
//   node --test tools/where-our-sound-goes.test.mjs
//
// It reads tracked files of every folder, so it runs with the Repository checks on every push, whatever that push changed.

import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { describe, test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const SELF = 'tools/where-our-sound-goes.test.mjs';

const tracked = execFileSync('git', ['ls-files', '-z'], { cwd: root, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 })
  .split('\0')
  .filter((path) => path !== '' && path !== SELF && existsSync(join(root, path)))
  .filter((path) => !/\.(png|ico|icns|jar|apk|webp|gif|jpe?g|woff2?|ttf|ogg|wav|mp3|m4a|pdf|zip)$/i.test(path));

/** Every line of [paths] in which [wrong] finds something, as `path:line`. */
function linesWith(paths, wrong) {
  return paths.flatMap((path) =>
    readFileSync(join(root, path), 'utf8')
      .split('\n')
      .flatMap((line, index) => (wrong(line) ? [`${path}:${index + 1}`] : [])),
  );
}

describe('the call server', () => {
  // Since 1 January 2027 it stands in India. Only the privacy page names the country, because people have a right to know it;
  // everywhere else it is "the call server", which stays true when it moves again.
  const LEFT = /malaysia|ملائیشیا|ماليزيا/i;

  test('no page, mail, guide or script says that it stands in the country it has left', () => {
    // The word lists of calls: countries that people talk about, not places of ours.
    const wordLists = /^(services\/madad-[a-z]+|web\/resources\/madad)\//;
    assert.deepEqual(linesWith(tracked.filter((path) => !wordLists.test(path)), (line) => LEFT.test(line)), []);
  });
});

describe('AssemblyAI', () => {
  // The privacy page says that AssemblyAI hears our sound on servers in Europe. Which address is asked is chosen in one place,
  // by the setting "Data region" in Admin; each way from there is driven in web/tests/Feature/Stt/AssemblyAiEuropeTest.php.
  // So an address stands on these lines and nowhere else: the tables that are chosen from. An app has none: it opens the one
  // that the server gives it.
  const TABLES = {
    'web/app/Stt/Drivers/AssemblyAiDriver.php': [
      "private const API = ['us' => 'https://api.assemblyai.com', self::EUROPE => 'https://api.eu.assemblyai.com'];",
      "private const STREAM_HOSTS = ['us' => 'streaming.assemblyai.com', self::EUROPE => 'streaming.eu.assemblyai.com'];",
    ],
    // Europe first: it is the one that is asked when nobody names a place.
    'services/madad-engines/src/engines/assemblyai_sync.rs': [
      'Region { name: "eu", base: "https://sync.eu.assemblyai.com" },',
      'Region { name: "global", base: "https://sync.assemblyai.com" },',
      'Region { name: "us", base: "https://sync.us.assemblyai.com" },',
    ],
  };
  /** Two files know how the company's addresses end, to recognise an answer of it. These words there, once, and no others. */
  const ENDINGS = {
    'web/app/Services/Madad/CompanyRoom.php': "'assemblyai' => '.assemblyai.com'",
    'web/app/Services/Health/AlarmKind.php': "'assemblyai.com' => 'assemblyai'",
  };
  /** Any mention of an address: whole, with its beginning left open, or in parts that are put together. Not a page for people (www). */
  const MENTION = /(?<!www\.)assemblyai(?:\.|['"`]?\s*[+.,]\s*['"`]?\.?)com\b/gi;
  const EUROPEAN = /(?<![\w.-])(?:api|streaming|sync)\.eu\.$/;

  /**
   * Whether [path] is a test. By its folder; by its name only where a test stands beside the code and its runner asks for that
   * name (vitest, node --test, unittest). MicTest.kt and CaptureTest.kt are the phone's own checks, and no tests.
   */
  const isTest = (path) =>
    /^(web\/tests|desktop\/src-tauri\/tests|services\/[^/]+\/tests|deploy\/(vps\/)?tests|mobile\/app\/src\/(test|androidTest))\//.test(path) ||
    /^(desktop\/src|tools)\/.*\.test\.(mjs|tsx?)$/.test(path) ||
    /^tools\/(.*\/)?test_[^/]+\.py$/.test(path);
  const isText = (path) => path.startsWith('docs/') || path.endsWith('.md');

  /** What runs of a file, line for line: a Rust file without the tests inside it, wherever they stand. */
  const code = (path, text) =>
    path.endsWith('.rs')
      ? text.replace(/^#\[cfg\(test\)\]\n(?:#\[.*\]\n)*(?:pub(?:\(\w+\))? )?mod \w+ \{\n[\s\S]*?^\}$/gm, (tests) => tests.replace(/[^\n]/g, ''))
      : text;

  /** Each address that stands where none may stand, in [files] (path and text), as `path:line: the line`. */
  function misplaced(files) {
    return files.flatMap(([path, text]) => {
      if (isTest(path) || isText(path)) return [];
      // One allowed ending is taken out, so a second one counts.
      const runs = ENDINGS[path] ? code(path, text).replace(ENDINGS[path], '') : code(path, text);
      const lines = runs.split('\n');
      const found = [...runs.matchAll(MENTION)].map((mention) => {
        const line = runs.slice(0, mention.index).split('\n').length;
        return { line, words: lines[line - 1].trim(), isEuropean: EUROPEAN.test(runs.slice(Math.max(0, mention.index - 40), mention.index)) };
      });
      const where = ({ line, words }) => `${path}:${line}: ${words}`;
      if (TABLES[path]) {
        const rows = found.filter(({ line }, n) => line !== found[n - 1]?.line);
        const left = [...TABLES[path]];
        const more = rows.filter(({ words }) => !left.includes(words) || !left.splice(left.indexOf(words), 1));
        const isAsItWas = JSON.stringify(rows.map(({ words }) => words)) === JSON.stringify(TABLES[path]);
        return more.length > 0 ? more.map(where) : isAsItWas ? [] : [`${path}: a row of its table is gone or stands at another place`];
      }
      // Tools for tests with made-up recordings do not ask the setting, so they always ask Europe.
      return found.filter(({ isEuropean }) => !(path.startsWith('tools/') && isEuropean)).map(where);
    });
  }
  const readable = (path) => [path, readFileSync(join(root, path), 'utf8')];

  /** What stands in a file of ours with something planted behind [after], or at its end. */
  const planted = (path, line, after) => {
    const text = existsSync(join(root, path)) ? readable(path)[1] : '';
    if (after === undefined) return [path, `${text}\n${line}\n`];
    assert.ok(text.includes(after), `${path} has no "${after}" any more: plant it somewhere else`);
    return [path, text.replace(after, `${after}\n${line}`)];
  };

  for (const [name, file] of Object.entries({
    'a second time in the table\'s own file (PHP)': () =>
      planted('web/app/Stt/Drivers/AssemblyAiDriver.php', "    public function other(string $sound): void { Http::withBody($sound)->post('https://api.assemblyai.com/v2/upload'); }", 'final class AssemblyAiDriver implements SttProvider\n{'),
    'also the European one, typed a second time there (PHP)': () => planted('web/app/Stt/Drivers/AssemblyAiDriver.php', "const OTHER = 'https://api.eu.assemblyai.com/v2/upload';"),
    'in two parts (PHP)': () => planted('web/app/Services/DoubleCheck.php', "$url = 'https://api'.'.assemblyai.com/v2/upload';"),
    'in two parts, in the file that knows the end of the company\'s addresses (PHP)': () => planted('web/app/Services/Madad/CompanyRoom.php', "$url = 'https://api'.'.assemblyai.com';"),
    'in three parts over two lines (PHP)': () => planted('web/app/Services/DoubleCheck.php', "$url = 'https://api.assemblyai'\n    .'.com/v2/upload';"),
    'with the place left open (PHP)': () => planted('web/app/Services/DoubleCheck.php', '$url = "https://api.{$place}assemblyai.com/v2/upload";'),
    'in the phone app, in a file that is called Test (Kotlin)': () => planted('mobile/app/src/main/java/com/echoledger/mobile/recording/MicTest.kt', 'const val OTHER = "wss://streaming.assemblyai.com/v3/ws"'),
    'in the phone app, in parts (Kotlin)': () => planted('mobile/app/src/main/java/com/echoledger/mobile/recording/CaptureTest.kt', 'val other = "wss://streaming.assemblyai" + ".com/v3/ws"'),
    'in the computer app (Rust)': () => planted('desktop/src-tauri/src/stt/stream.rs', 'const OTHER: &str = "wss://streaming.assemblyai.com/v3/ws";'),
    'in the computer app, behind the tests in the same file (Rust)': () =>
      ['desktop/src-tauri/src/stt/other.rs', '#[cfg(test)]\nmod tests {\n    fn a() {}\n}\n\nconst OTHER: &str = "wss://streaming.assemblyai.com/v3/ws";\n'],
    'in the computer app\'s window (TypeScript)': () => planted('desktop/src/lib/format.ts', 'export const other = `wss://streaming.assemblyai.com/v3/ws`;'),
    'in the call server (Rust)': () => planted('services/assist-relay/src/server.rs', 'const OTHER: &str = "https://sync.assemblyai.com";'),
    'in the call server, in parts (Rust)': () => planted('services/madad-engines/src/http.rs', 'const OTHER: &str = concat!("https://sync", ".assemblyai", ".com");'),
    'once more in the call server\'s own table (Rust)': () => planted('services/madad-engines/src/engines/assemblyai_sync.rs', '        Region { name: "other", base: "https://sync.assemblyai.com" },', 'regions: &['),
    'in a tool (Python)': () => planted('tools/madad-bench/recordings.py', 'OTHER = "https://api.assemblyai.com"'),
    'in a tool, beside the European one (JavaScript)': () => planted('tools/madad-whole-call/way-out.mjs', "const other = ['sync.eu.assemblyai.com', 'sync.assemblyai.com'];"),
    'in a script for a server (shell)': () => planted('deploy/vps/ops/alert.sh', 'curl https://api.assemblyai.com/v2/transcript'),
  })) {
    test(`finds a planted address ${name}`, () => {
      const [path, text] = file();
      assert.deepEqual(misplaced([[path, text]]).map((line) => line.split(':')[0]), [path]);
    });
  }

  test('lets pages for people, tests and our guides be', () => {
    assert.deepEqual(misplaced([
      ['web/app/Stt/SttRefusals.php', "const DASHBOARD_URL = 'https://www.assemblyai.com/dashboard/home';"],
      ['web/tests/Feature/Stt/OneTest.php', "'https://api.assemblyai.com/v2/upload'"],
      ['mobile/app/src/test/java/com/echoledger/mobile/net/OneTest.kt', '"wss://streaming.assemblyai.com/v3/ws"'],
      ['desktop/src/lib/one.test.ts', '"wss://streaming.assemblyai.com/v3/ws"'],
      ['desktop/src-tauri/src/stt/terms.rs', 'fn a() {}\n\n#[cfg(test)]\nmod tests {\n    const A: &str = "wss://streaming.assemblyai.com/v3/ws";\n}\n'],
      ['docs/API.md', 'wss://streaming.assemblyai.com/v3/ws'],
      ['tools/madad-bench/recordings.py', 'ASSEMBLYAI = "https://api.eu.assemblyai.com"'],
    ]), []);
  });

  test('an address stands only where the setting chooses it, or is the European one of a tool', () => {
    assert.deepEqual(misplaced(tracked.map(readable)), [], 'an address of AssemblyAI in a new place: take the one that AssemblyAiDriver chooses by the setting');
    // The tables are there, and the apps were read.
    for (const path of [...Object.keys(TABLES), ...Object.keys(ENDINGS)]) assert.ok(tracked.includes(path), path);
    const inApps = tracked.filter((path) => /^(desktop|mobile|services\/madad-(ear|phone|record|core|sound))\//.test(path) && !isTest(path) && !isText(path));
    assert.ok(inApps.length > 500, `only ${inApps.length} files of the apps were read`);
  });
});
