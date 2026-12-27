// `start` of stand.mjs as a program of its own, for stand.test.mjs: node stand.test.command.mjs '{"folder": …, "ports": …}'
// With "plays" it plays the test call so many times into what stands there, the first time with "groq_left".

import { readCall, TEST_CALL } from './call.mjs';
import { play, start } from './stand.mjs';

try {
  const { plays, ...asked } = JSON.parse(process.argv[2]);
  if (plays) for (let i = 0; i < plays; i++) console.log((await play({ ...asked, call: readCall(TEST_CALL) })).text);
  else console.log(`it stands at ${(await start(asked)).ports.server}`);
} catch (error) {
  console.error(error.message);
  process.exitCode = error.exit_code ?? 1;
}
