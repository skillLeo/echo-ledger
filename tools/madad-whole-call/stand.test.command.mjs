// `start` of stand.mjs as a program of its own, for stand.test.mjs: node stand.test.command.mjs '{"folder": …, "ports": …}'

import { start } from './stand.mjs';

try {
  const { ports } = await start(JSON.parse(process.argv[2]));
  console.log(`it stands at ${ports.server}`);
} catch (error) {
  console.error(error.message);
  process.exitCode = error.exit_code ?? 1;
}
