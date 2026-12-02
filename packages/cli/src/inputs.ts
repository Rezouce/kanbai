import { readFile } from 'node:fs/promises';
import { basename, resolve } from 'node:path';
import { isBlank } from '@kanbai/core';
import { UsageError } from './errors.js';

/** Reads a UTF-8 file named on the command line, relative to `cwd`. Unreadable: usage error. */
export async function readTextFile(path: string, cwd: string, option: string): Promise<string> {
  try {
    return await readFile(resolve(cwd, path), 'utf8');
  } catch (error) {
    const reason = error instanceof Error && 'code' in error ? String(error.code) : 'unreadable';
    throw new UsageError('file-unreadable', `Cannot read ${option} ${path} (${reason}).`, {
      option,
      path,
    });
  }
}

/** A file named on the command line, read as bytes, relative to `cwd`. Unreadable: usage error. */
export async function readBinaryFile(
  path: string,
  cwd: string,
  option: string,
): Promise<{ name: string; content: Uint8Array }> {
  try {
    const content = await readFile(resolve(cwd, path));
    return { name: basename(path), content: new Uint8Array(content) };
  } catch (error) {
    const reason = error instanceof Error && 'code' in error ? String(error.code) : 'unreadable';
    throw new UsageError('file-unreadable', `Cannot read ${option} ${path} (${reason}).`, {
      option,
      path,
    });
  }
}

/** A Markdown checkbox item: `- [ ] text`, `* [x] text`, `1. [ ] text`. */
const CHECKBOX_LINE = /^[ \t]*(?:[-*+]|\d+[.)])[ \t]+\[[ xX]\](?:[ \t]|$)/;

/** A list marker in front of a plain line: `- `, `* `, `+ `, `1. `, `1) `. */
const LIST_MARKER = /^(?:[-*+]|\d+[.)])[ \t]+/;

/**
 * Criteria of a `--dod-file`. A file with Markdown checkbox items gives those items, as written
 * (a ticked `- [x]` stays ticked), and ignores its other lines (headings, notes). Any other file
 * gives one criterion per non-blank line, without its list marker (`- `, `1. `)
 * when it has one.
 */
export function parseDodFile(text: string): string[] {
  const lines = text.split(/\r?\n/);
  const checkboxes = lines.filter((line) => CHECKBOX_LINE.test(line));
  if (checkboxes.length > 0) {
    return checkboxes.map((line) => line.trim());
  }
  return lines
    .filter((line) => !isBlank(line))
    .map((line) => line.trim().replace(LIST_MARKER, ''))
    .filter((line) => !isBlank(line));
}
