import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { onTestFinished } from 'vitest';
import type { ToolCaller } from '../../src/client.js';
import { type RunDeps, run } from '../../src/cli.js';
import type { Connection } from '../../src/config.js';
import type { RichText } from '../../src/context.js';
import type { FileSystem } from '../../src/fs.js';
import type { Writer } from '../../src/output.js';
import { FakeToolCaller } from './FakeToolCaller.js';

export interface RunCliOptions {
  /** Tool caller (default: a new FakeToolCaller without responses). Ignored when `createToolCaller` is set. */
  tools?: ToolCaller;
  /** Real-client path: factory called with the resolved URL/token (configuration tests). */
  createToolCaller?: (connection: Connection) => ToolCaller;
  /** Content of stdin, read only for a `-` option value (default: empty). */
  stdin?: string | Buffer;
  /** Current directory (default: a temporary directory removed after the test). */
  cwd?: string;
  /** Environment variables (default: none, so the developer's KANBAI_* and config never leak in). */
  env?: Record<string, string | undefined>;
  /** File system (default: the real one; use `cwd: await tempDir()` to isolate it). */
  fs?: FileSystem;
  platform?: NodeJS.Platform;
  /** Home directory (default: a directory that does not exist, so there is no configuration file). */
  homedir?: string;
  /** Rich text functions to replace (default: the real src/richtext module). */
  richtext?: Partial<RichText>;
  /** Extra commands registered after the real ones (see RunDeps.extend). */
  extend?: RunDeps['extend'];
}

export interface RunCliResult {
  code: number;
  /** stdout decoded as UTF-8. */
  stdout: string;
  /** stdout bytes as written (binary output such as `attachment get -o -`). */
  stdoutBytes: Buffer;
  stderr: string;
  /** Number of times stdin was read. */
  stdinReads: number;
}

/**
 * Runs the CLI in-process like `kanbai <argv...>` and returns its exit code and outputs.
 *
 * ```ts
 * const tools = new FakeToolCaller().respond('get_task', task);
 * const { code, stdout, stderr } = await runCli(['task', 'get', '12', '--json'], { tools });
 * ```
 */
export async function runCli(argv: readonly string[], options: RunCliOptions = {}): Promise<RunCliResult> {
  const stdout = new Collector();
  const stderr = new Collector();
  let stdinReads = 0;
  const stdinContent = options.stdin ?? '';

  const deps: RunDeps = {
    stdout,
    stderr,
    stdin: async () => {
      stdinReads++;

      return Buffer.from(stdinContent);
    },
    cwd: options.cwd ?? (await tempDir()),
    env: options.env ?? {},
    platform: options.platform ?? process.platform,
    homedir: options.homedir ?? join(tmpdir(), 'kanbai-cli-tests-no-home'),
  };
  if (options.createToolCaller !== undefined) {
    deps.createToolCaller = options.createToolCaller;
  } else {
    deps.toolCaller = options.tools ?? new FakeToolCaller();
  }
  if (options.fs !== undefined) {
    deps.fs = options.fs;
  }
  if (options.extend !== undefined) {
    deps.extend = options.extend;
  }
  if (options.richtext !== undefined) {
    deps.richtext = options.richtext;
  }

  const code = await run(argv, deps);
  const stdoutBytes = stdout.bytes();

  return { code, stdout: stdoutBytes.toString('utf8'), stdoutBytes, stderr: stderr.bytes().toString('utf8'), stdinReads };
}

/** New empty temporary directory, removed when the current test finishes. Call it inside a test. */
export async function tempDir(): Promise<string> {
  const dir = await mkdtemp(join(tmpdir(), 'kanbai-cli-test-'));
  onTestFinished(() => rm(dir, { recursive: true, force: true }));

  return dir;
}

class Collector implements Writer {
  private readonly chunks: Buffer[] = [];

  write(chunk: string | Uint8Array): boolean {
    this.chunks.push(typeof chunk === 'string' ? Buffer.from(chunk, 'utf8') : Buffer.from(chunk));

    return true;
  }

  bytes(): Buffer {
    return Buffer.concat(this.chunks);
  }
}
