import { readFileSync } from 'node:fs';
import { Command } from 'commander';
import { describeServer } from '@kanbai/server';

/** Version of the `kanbai` package, read from its package.json (one level above src/ and dist/). */
export function readVersion(): string {
  const manifest = JSON.parse(
    readFileSync(new URL('../package.json', import.meta.url), 'utf8'),
  ) as {
    version: string;
  };
  return manifest.version;
}

/** Builds the `kanbai` command line program. */
export function createProgram(version: string = readVersion()): Command {
  return new Command('kanbai')
    .description(`KanbAI command line. ${describeServer()}.`)
    .version(version, '-v, --version', 'print the version');
}
