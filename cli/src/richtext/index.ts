/**
 * Contract of TASK 202 (Markdown <-> TipTap), frozen by TASK 201: the signatures below are used by the
 * commands (203, 204) and must not change. FileCollector is complete; markdownToDoc and docToMarkdown
 * are implemented by TASK 202 (they may live in other files of src/richtext/, re-exported here).
 */
import { basename, resolve } from 'node:path';
import { UsageError } from '../errors.js';
import { type FileSystem, nodeFileSystem } from '../fs.js';

/** Mark of a TipTap text node (`bold`, `italic`, `underline`, `strike`, `code`, `link`). */
export interface TipTapMark {
  type: string;
  attrs?: Record<string, unknown>;
}

/** Node of a TipTap/ProseMirror JSON document. */
export interface TipTapNode {
  type: string;
  attrs?: Record<string, unknown>;
  content?: TipTapNode[];
  marks?: TipTapMark[];
  text?: string;
}

/** TipTap document as validated by the server (`App\Service\RichText\RichTextValidator`). */
export interface TipTapDoc {
  type: 'doc';
  content: TipTapNode[];
}

/** File as sent to the MCP tools (`create_task`, `add_comment`): name and base64 content. */
export interface ToolFile {
  name: string;
  data: string;
}

/** Local files to send, shared between several documents of a same call (description + DoD). */
export class FileCollector {
  private readonly paths: string[] = [];
  /** Index of each collected file, by path key. */
  private readonly indexes = new Map<string, number>();

  /**
   * @param baseDir directory relative paths are resolved against (absolute)
   * @param fs      file system used by toToolFiles() (tests); defaults to node:fs
   */
  constructor(
    readonly baseDir: string,
    private readonly fs: FileSystem = nodeFileSystem,
  ) {}

  /**
   * Adds (or finds) a local file, returns its 0-based index in the `files` list of the tool.
   *
   * One index per path for the whole call, so every file is sent once: the same path cited twice in a
   * document, cited by the description and the DoD, or also given with `--file` gets the same index. The
   * server (`create_task`) stores a file referenced by both documents once per document (two attachments),
   * and a file referenced by a document is attached to that document only (a `--file` also cited in a
   * document is not attached to the task in addition). Paths are compared once absolute
   * (case-insensitively on Windows).
   */
  add(path: string): number {
    const absolute = resolve(this.baseDir, path);
    const key = process.platform === 'win32' ? absolute.toLowerCase() : absolute;
    const known = this.indexes.get(key);
    if (known !== undefined) {
      return known;
    }
    const index = this.paths.length;
    this.paths.push(absolute);
    this.indexes.set(key, index);

    return index;
  }

  /** Absolute paths of the collected files, in index order. */
  get files(): readonly string[] {
    return this.paths;
  }

  /** Number of collected files. */
  get size(): number {
    return this.paths.length;
  }

  /**
   * List in the format of the MCP tools: [{ name, data: base64 }], name = base name of the file. Reads
   * the files; a missing or unreadable file is a UsageError (code 2), so nothing is sent.
   */
  async toToolFiles(): Promise<Array<{ name: string; data: string }>> {
    const files: ToolFile[] = [];
    for (const path of this.paths) {
      let content: Buffer;
      try {
        content = await this.fs.readFile(path);
      } catch {
        throw new UsageError(`Cannot read file ${path}.`);
      }
      files.push({ name: basename(path), data: content.toString('base64') });
    }

    return files;
  }
}

// markdownToDoc and docToMarkdown live in their own files (TASK 202).
export { markdownToDoc } from './markdownToDoc.js';
export { docToMarkdown } from './docToMarkdown.js';
