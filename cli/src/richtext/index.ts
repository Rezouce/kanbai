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
  /** Indexes of the files added directly (outside any document), by path key. */
  private readonly directIndexes = new Map<string, number>();
  /** Indexes of the files referenced by the document being converted, null outside withDocument(). */
  private documentIndexes: Map<string, number> | null = null;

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
   * Index semantics (the server rules: `create_task` refuses a file index referenced by both the
   * description and the DoD, while one document may reference the same index several times):
   * - each document converted by markdownToDoc() (see withDocument()) has its own indexes: the same path
   *   cited twice in one document gets one index, the same path cited by two documents gets two indexes
   *   (the file is sent twice, once attached to each document);
   * - direct calls outside any document (`--file` files, referenced nowhere) share one scope: the same path
   *   added twice gets one index. They never reuse the index of a document, and a document never reuses
   *   theirs (a file both referenced and given with `--file` is sent twice: inline, and attached on its own).
   * Paths are compared once absolute (case-insensitively on Windows).
   */
  add(path: string): number {
    const absolute = resolve(this.baseDir, path);
    const key = process.platform === 'win32' ? absolute.toLowerCase() : absolute;
    const indexes = this.documentIndexes ?? this.directIndexes;
    const known = indexes.get(key);
    if (known !== undefined) {
      return known;
    }
    const index = this.paths.length;
    this.paths.push(absolute);
    indexes.set(key, index);

    return index;
  }

  /**
   * Runs `convert` as the conversion of one document: the add() calls it makes get the indexes of that
   * document (see add()). Used by markdownToDoc(); calls add() on the object markdownToDoc received, so
   * a wrapper that resolves paths differently before delegating to add() keeps working. Nested calls
   * stay in the outer document.
   */
  withDocument<T>(convert: () => T): T {
    if (this.documentIndexes !== null) {
      return convert();
    }
    this.documentIndexes = new Map();
    try {
      return convert();
    } finally {
      this.documentIndexes = null;
    }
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
