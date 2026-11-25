import { mkdir, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { parseId } from '../src/args.js';
import { UsageError } from '../src/errors.js';
import { nodeFileSystem } from '../src/fs.js';
import { InputReader } from '../src/input.js';
import { tempDir } from './helpers/index.js';

function reader(cwd: string, stdin = ''): { input: InputReader; reads: () => number } {
  let reads = 0;
  const input = new InputReader(nodeFileSystem, cwd, async () => {
    reads++;

    return Buffer.from(stdin);
  });

  return { input, reads: () => reads };
}

describe('InputReader.readMarkdown', () => {
  it('takes a plain value as the Markdown itself, relative to the current directory', async () => {
    const cwd = await tempDir();

    expect(await reader(cwd).input.readMarkdown('**Done** when green', '--dod')).toEqual({
      text: '**Done** when green',
      baseDir: cwd,
      source: 'text',
    });
  });

  it('reads @<path> as a UTF-8 file, relative paths then resolving against its directory', async () => {
    const cwd = await tempDir();
    await mkdir(join(cwd, 'docs'));
    await writeFile(join(cwd, 'docs', 'dod.md'), '﻿# DoD\n\n![shot](shot.png)\n');

    expect(await reader(cwd).input.readMarkdown('@docs/dod.md', '--dod')).toEqual({
      text: '# DoD\n\n![shot](shot.png)\n',
      baseDir: join(cwd, 'docs'),
      source: 'file',
    });
  });

  it('reads - from stdin, once per call', async () => {
    const cwd = await tempDir();
    const { input, reads } = reader(cwd, 'from stdin');

    expect(await input.readMarkdown('-', '--message')).toEqual({ text: 'from stdin', baseDir: cwd, source: 'stdin' });
    await expect(input.readMarkdown('-', '--dod')).rejects.toThrow('Only one option can read stdin: --message already uses "-", --dod cannot.');
    expect(reads()).toBe(1);
  });

  it('is a usage error for a missing file, a directory or an empty @', async () => {
    const cwd = await tempDir();
    const { input } = reader(cwd);

    await expect(input.readMarkdown('@missing.md', '--dod')).rejects.toThrow(new UsageError('Cannot read file missing.md.'));
    await expect(input.readMarkdown(`@${cwd}`, '--dod')).rejects.toThrow(UsageError);
    await expect(input.readMarkdown('@', '--dod')).rejects.toThrow(/missing file path/);
  });
});

describe('InputReader.readFile', () => {
  it('reads a local file relative to the current directory', async () => {
    const cwd = await tempDir();
    await writeFile(join(cwd, 'a.bin'), Buffer.from([0, 1, 2]));

    const file = await reader(cwd).input.readFile('a.bin');

    expect(file).toEqual({ path: join(cwd, 'a.bin'), name: 'a.bin', data: Buffer.from([0, 1, 2]) });
  });
});

describe('parseId', () => {
  it('accepts positive integers only', () => {
    expect(parseId('12', 'Task ID')).toBe(12);
    expect(parseId(' 7 ', 'Task ID')).toBe(7);
    for (const invalid of ['0', '-1', '1.5', 'abc', '', '1e3', '99999999999999999999']) {
      expect(() => parseId(invalid, 'Task ID')).toThrow(UsageError);
    }
    expect(() => parseId('x', 'Task ID')).toThrow('Task ID must be a positive integer, got "x".');
  });
});
