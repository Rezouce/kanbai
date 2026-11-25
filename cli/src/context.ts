import type { Command } from 'commander';
import type { ConfigEnvironment } from './config.js';
import type { FileSystem } from './fs.js';
import type { InputReader } from './input.js';
import type { Output } from './output.js';
import type { FileCollector, TipTapDoc } from './richtext/index.js';

/** Global options of the program, available to every command. */
export interface GlobalOptions {
  json: boolean;
  url?: string;
  token?: string;
}

/** Rich text functions used by the commands (the real src/richtext module unless a test injects others). */
export interface RichText {
  /** New FileCollector for `baseDir`, reading files through the injected file system. */
  createFileCollector(baseDir: string): FileCollector;
  markdownToDoc(markdown: string, files: FileCollector): TipTapDoc;
  docToMarkdown(doc: TipTapDoc | null): string;
}

/**
 * Everything a command needs, built by `run()` for one invocation. Commands never use `process`,
 * `node:fs` or `console` directly: they go through this context so that the tests can inject them.
 */
export interface CommandContext {
  /** stdout/stderr helpers; `output.json` is the global `--json` option. */
  readonly output: Output;
  /** Reads Markdown option values (`text`, `@path`, `-`) and local files, relative to `cwd`. */
  readonly input: InputReader;
  /** Injected file system: use it for every file read or write (paths absolute, see `resolvePath`). */
  readonly fs: FileSystem;
  /** Current directory of the invocation (absolute). */
  readonly cwd: string;
  /** Environment, platform and home directory (configuration file location). */
  readonly environment: ConfigEnvironment;
  readonly richtext: RichText;
  /** Absolute path of a path given on the command line (relative to `cwd`). */
  resolvePath(path: string): string;
  /** Global options (`--json`, `--url`, `--token`), read when the command runs. */
  globalOptions(): GlobalOptions;
  /**
   * Calls an MCP tool and resolves with its `structuredContent`. The connection (URL and token) is
   * resolved on the first call; errors are ToolError (code 1), UsageError when nothing is configured
   * (code 2), AuthError / ConnectionError (code 3). Let them propagate: `run()` prints them and
   * returns their exit code.
   */
  callTool(name: string, args: object): Promise<unknown>;
}

/** Registers one command on its parent group (`kanbai task`, `kanbai tasks`, ...). Called by cli.ts. */
export type RegisterCommand = (parent: Command, ctx: CommandContext) => void;
