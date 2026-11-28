import { readFileSync } from 'node:fs';

/** Version of the `kanbai` package, read from its package.json (one level above src/ and dist/). */
export function readVersion(): string {
  const manifest = JSON.parse(
    readFileSync(new URL('../package.json', import.meta.url), 'utf8'),
  ) as {
    version: string;
  };
  return manifest.version;
}

export { readAgentGuide } from './agent-guide.js';
export { EXIT_CODES, UsageError, type ExitCode } from './errors.js';
export { parseDodFile } from './inputs.js';
export type {
  AvailableTasksOutput,
  BacklogOutput,
  CliErrorOutput,
  HelpOutput,
  RepoAddOutput,
  RepoListOutput,
  RepoRemoveOutput,
  ServeOutput,
  StartOutput,
  TaskOutput,
} from './output.js';
export { createProgram, runCli, type CliRuntime } from './program.js';
export { resolveRepo, resolveTaskRef } from './refs.js';
export {
  defaultWebDir,
  openBrowser,
  parsePort,
  serve,
  type ServeOptions,
  type ServeRuntime,
} from './serve.js';
export {
  createCliServices,
  createServerServicesFromEnv,
  createServicesFromEnv,
  type CliServices,
  type CliServicesBase,
} from './services.js';
