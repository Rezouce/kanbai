import * as fsp from 'node:fs/promises';

/**
 * File system operations used by the CLI, injectable through `run()` deps (tests pass the real one
 * with a temporary `cwd`, or a fake). Paths given to it are already absolute (resolve them against
 * `CommandContext.cwd` first, see `CommandContext.resolvePath()`).
 */
export interface FileSystem {
  readFile(path: string): Promise<Buffer>;
  /**
   * Writes a file. `flag: 'wx'` fails with an EEXIST error when the file exists (no overwrite);
   * `mode` applies when the file is created.
   */
  writeFile(path: string, data: string | Uint8Array, options?: { flag?: string; mode?: number }): Promise<void>;
  mkdir(path: string, options?: { recursive?: boolean; mode?: number }): Promise<unknown>;
  /** Rejects with an ENOENT error when nothing exists at `path`. */
  stat(path: string): Promise<FileStat>;
  chmod(path: string, mode: number): Promise<void>;
}

export interface FileStat {
  isFile(): boolean;
  isDirectory(): boolean;
  size: number;
}

export const nodeFileSystem: FileSystem = {
  readFile: (path) => fsp.readFile(path),
  writeFile: (path, data, options) => fsp.writeFile(path, data, options),
  mkdir: (path, options) => fsp.mkdir(path, options),
  stat: (path) => fsp.stat(path),
  chmod: (path, mode) => fsp.chmod(path, mode),
};

/** Node error code of a file system error (`ENOENT`, `EEXIST`, ...), if any. */
export function fsErrorCode(error: unknown): string | undefined {
  if (typeof error === 'object' && error !== null && 'code' in error && typeof error.code === 'string') {
    return error.code;
  }

  return undefined;
}

/** Reads a whole readable stream (process.stdin) into a Buffer. */
export async function readStream(stream: AsyncIterable<unknown>): Promise<Buffer> {
  const chunks: Buffer[] = [];
  for await (const chunk of stream) {
    chunks.push(typeof chunk === 'string' ? Buffer.from(chunk) : Buffer.from(chunk as Uint8Array));
  }

  return Buffer.concat(chunks);
}
