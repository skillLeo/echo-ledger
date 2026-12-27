// Starts the pretend engines as a program of its own. README.md beside this file explains every option.

import { readFileSync } from 'node:fs';
import { parseArgs } from 'node:util';
import { Mistake } from './mistake.mjs';
import { PretendEngines } from './server.mjs';

const USAGE = `usage: node tools/madad-pretend-engines/cli.mjs [options]
  --port <port>            0 takes any free port (the first line it prints says which)
  --answers <file.json>    what each clip gives; without it a test sends the rows itself
  --fail <engine>=<fault>  breaks an engine from the start: azure-mai=slow, or azure-mai=slow:8000`;

try {
  const { values } = parseArgs({
    options: { port: { type: 'string', default: '0' }, answers: { type: 'string' }, fail: { type: 'string', multiple: true, default: [] }, help: { type: 'boolean' } },
  });
  if (values.help) {
    console.log(USAGE);
  } else {
    const port = Number(values.port);
    if (!Number.isInteger(port) || port < 0 || port > 65535) throw new Mistake(`--port is a number from 0 to 65535, not ${values.port}`);
    const engines = await PretendEngines.start({ port, answers: values.answers ? JSON.parse(readFileSync(values.answers, 'utf8')) : [] });
    for (const one of values.fail) {
      const [, engine, fault, ms] = /^([^=]+)=([^:]+)(?::(\d+))?$/.exec(one) ?? [];
      engines.fail(engine, fault, { ms: ms && Number(ms) });
    }
    console.log(JSON.stringify({ ready: true, port: engines.port, address: engines.address }));
    for (const signal of ['SIGINT', 'SIGTERM']) process.once(signal, () => engines.close());
  }
} catch (error) {
  console.error(error instanceof Mistake || error.code ? error.message : error);
  if (!(error instanceof Mistake)) console.error(USAGE);
  process.exit(2);
}
