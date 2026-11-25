import { basename, dirname, resolve } from 'node:path';
import { UsageError } from './errors.js';
import type { FileSystem } from './fs.js';

/** Markdown read from an option, with the directory its relative file paths are resolved against. */
export interface MarkdownInput {
  text: string;
  /** Directory of the Markdown file for `@path`, otherwise the current directory. */
  baseDir: string;
  source: 'text' | 'file' | 'stdin';
}

/** Local file read for upload. */
export interface LocalFile {
  /** Absolute path. */
  path: string;
  /** Base name, the name sent to the tool. */
  name: string;
  data: Buffer;
}

/**
 * Reads the values of the options and the local files of one command invocation, against the injected
 * file system, current directory and stdin. Every failure is a UsageError (code 2), raised before any
 * tool call.
 */
export class InputReader {
  private stdinOwner: string | undefined;

  constructor(
    private readonly fs: FileSystem,
    readonly cwd: string,
    private readonly readStdin: () => Promise<Buffer>,
  ) {}

  /** Absolute path of a path given on the command line (relative to the current directory). */
  resolvePath(path: string): string {
    return resolve(this.cwd, path);
  }

  /**
   * Reads a Markdown option value: `-` reads stdin (one option per call), `@<path>` reads a UTF-8 file
   * (relative paths of the Markdown then resolve against its directory), anything else is the text itself.
   *
   * @param option option name for error messages, e.g. `--dod`
   */
  async readMarkdown(value: string, option: string): Promise<MarkdownInput> {
    if (value === '-') {
      if (this.stdinOwner !== undefined) {
        throw new UsageError(`Only one option can read stdin: ${this.stdinOwner} already uses "-", ${option} cannot.`);
      }
      this.stdinOwner = option;
      let data: Buffer;
      try {
        data = await this.readStdin();
      } catch {
        throw new UsageError(`Cannot read stdin for ${option}.`);
      }

      return { text: stripBom(data.toString('utf8')), baseDir: this.cwd, source: 'stdin' };
    }
    if (value.startsWith('@')) {
      const path = value.slice(1);
      if (path === '') {
        throw new UsageError(`${option}: missing file path after "@".`);
      }
      const file = await this.readFile(path);

      return { text: stripBom(file.data.toString('utf8')), baseDir: dirname(file.path), source: 'file' };
    }

    return { text: value, baseDir: this.cwd, source: 'text' };
  }

  /** Reads a local file (relative to the current directory); missing, unreadable or a directory: UsageError. */
  async readFile(path: string): Promise<LocalFile> {
    const absolute = this.resolvePath(path);
    let data: Buffer;
    try {
      const stat = await this.fs.stat(absolute);
      if (!stat.isFile()) {
        throw new Error('not a file');
      }
      data = await this.fs.readFile(absolute);
    } catch {
      throw new UsageError(`Cannot read file ${path}.`);
    }

    return { path: absolute, name: basename(absolute), data };
  }
}

function stripBom(text: string): string {
  return text.charCodeAt(0) === 0xfeff ? text.slice(1) : text;
}
