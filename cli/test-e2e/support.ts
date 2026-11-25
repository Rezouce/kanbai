import { spawn } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

/** The built binary, as installed by `npm install -g ./cli` (bin "kanbai" -> dist/bin.js). */
export const BIN = resolve(dirname(fileURLToPath(import.meta.url)), '..', 'dist', 'bin.js');

/** Variables set by bin/cli-e2e.ps1 (KANBAI_URL, KANBAI_TOKEN and the IDs of the prepared data). */
export interface E2eEnvironment {
  url: string;
  token: string;
  developerId: number;
  teamId: number;
  projectId: number;
  typeId: number;
  /** To do task of the active sprint of the team, unassigned. */
  taskId: number;
}

export function e2eEnvironment(): E2eEnvironment {
  const read = (name: string): string => {
    const value = process.env[name];
    if (value === undefined || value === '') {
      throw new Error(`${name} is not set: run the suite with pwsh bin/cli-e2e.ps1.`);
    }

    return value;
  };
  const id = (name: string): number => {
    const value = Number(read(name));
    if (!Number.isInteger(value) || value <= 0) {
      throw new Error(`${name} is not a positive integer.`);
    }

    return value;
  };

  return {
    url: read('KANBAI_URL'),
    token: read('KANBAI_TOKEN'),
    developerId: id('KANBAI_E2E_DEVELOPER_ID'),
    teamId: id('KANBAI_E2E_TEAM_ID'),
    projectId: id('KANBAI_E2E_PROJECT_ID'),
    typeId: id('KANBAI_E2E_TYPE_ID'),
    taskId: id('KANBAI_E2E_TASK_ID'),
  };
}

export interface CliResult {
  code: number | null;
  stdout: string;
  stderr: string;
  /** Raw stdout (binary output of `attachment get -o -`). */
  stdoutBuffer: Buffer;
}

export interface KanbaiOptions {
  cwd: string;
  /** Variables replacing the KANBAI_* ones of the process (undefined removes one). */
  env?: Record<string, string | undefined>;
  stdin?: string | Buffer;
}

/**
 * Runs `node dist/bin.js <args>` in a subprocess. The configuration file is isolated (empty
 * XDG_CONFIG_HOME / APPDATA): the connection only comes from KANBAI_URL / KANBAI_TOKEN.
 */
export function kanbai(args: readonly string[], options: KanbaiOptions): Promise<CliResult> {
  const env: Record<string, string | undefined> = {
    ...process.env,
    XDG_CONFIG_HOME: join(options.cwd, '.config'),
    APPDATA: join(options.cwd, '.appdata'),
    NO_COLOR: '1',
    ...options.env,
  };
  for (const [name, value] of Object.entries(env)) {
    if (value === undefined) {
      delete env[name];
    }
  }

  return new Promise((resolvePromise, reject) => {
    const child = spawn(process.execPath, [BIN, ...args], { cwd: options.cwd, env, stdio: ['pipe', 'pipe', 'pipe'] });
    const stdout: Buffer[] = [];
    const stderr: Buffer[] = [];
    child.stdout.on('data', (chunk: Buffer) => stdout.push(chunk));
    child.stderr.on('data', (chunk: Buffer) => stderr.push(chunk));
    child.on('error', reject);
    child.on('close', (code) => {
      const stdoutBuffer = Buffer.concat(stdout);
      resolvePromise({ code, stdout: stdoutBuffer.toString('utf8'), stderr: Buffer.concat(stderr).toString('utf8'), stdoutBuffer });
    });
    child.stdin.end(options.stdin ?? '');
  });
}

/** Runs the CLI with --json, expects exit code 0 and returns the parsed stdout. */
export async function kanbaiJson<T = Record<string, unknown>>(args: readonly string[], options: KanbaiOptions): Promise<T> {
  const result = await kanbai(['--json', ...args], options);
  if (result.code !== 0) {
    throw new Error(`kanbai ${args.join(' ')} exited with ${String(result.code)}: ${result.stderr}`);
  }

  return JSON.parse(result.stdout) as T;
}

export async function tempDir(): Promise<{ path: string; remove: () => Promise<void> }> {
  const path = await mkdtemp(join(tmpdir(), 'kanbai-cli-e2e-'));

  return { path, remove: () => rm(path, { recursive: true, force: true }) };
}

/** A valid 1x1 PNG (red pixel). */
export const PNG_1X1 = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFBQIAX8jx0gAAAABJRU5ErkJggg==',
  'base64',
);
