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
  private readonly indexes = new Map<string, number>();

  /**
   * @param baseDir directory relative paths are resolved against (absolute)
   * @param fs      file system used by toToolFiles() (tests); defaults to node:fs
   */
  constructor(
    readonly baseDir: string,
    private readonly fs: FileSystem = nodeFileSystem,
  ) {}

  /** Adds (or finds) a local file, returns its 0-based index in the `files` list of the tool. */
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

/** Markdown -> TipTap document accepted by RichTextValidator. Local images => image node with attrs.fileIndex. */
export function markdownToDoc(markdown: string, files: FileCollector): TipTapDoc {
  void markdown;
  void files;
  throw new Error('Not implemented: markdownToDoc (TASK 202).');
}

/** TipTap document (description, DoD, comment returned by get_task) -> Markdown for display. */
export function docToMarkdown(doc: TipTapDoc | null): string {
  void doc;
  throw new Error('Not implemented: docToMarkdown (TASK 202).');
}
