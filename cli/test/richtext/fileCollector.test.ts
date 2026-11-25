import { mkdir, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { UsageError } from '../../src/errors.js';
import { FileCollector, markdownToDoc } from '../../src/richtext/index.js';
import { tempDir } from '../helpers/index.js';

describe('FileCollector', () => {
  it('gives stable 0-based indexes in insertion order and deduplicates the same file', async () => {
    const dir = await tempDir();
    const files = new FileCollector(dir);

    expect(files.add('a.png')).toBe(0);
    expect(files.add('docs/b.pdf')).toBe(1);
    expect(files.add('./a.png')).toBe(0);
    expect(files.add(join(dir, 'docs', '..', 'docs', 'b.pdf'))).toBe(1);
    expect(files.add('c.txt')).toBe(2);
    expect(files.size).toBe(3);
    expect(files.files).toEqual([join(dir, 'a.png'), join(dir, 'docs', 'b.pdf'), join(dir, 'c.txt')]);
  });

  it('resolves relative paths against its base directory', async () => {
    const dir = await tempDir();
    const files = new FileCollector(join(dir, 'notes'));

    files.add('../shot.png');

    expect(files.files).toEqual([join(dir, 'shot.png')]);
  });

  it('lists the files in the tool format: base name and base64 content', async () => {
    const dir = await tempDir();
    await mkdir(join(dir, 'docs'));
    await writeFile(join(dir, 'a.png'), Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x00, 0xff]));
    await writeFile(join(dir, 'docs', 'b.txt'), 'héllo');
    const files = new FileCollector(dir);
    files.add('a.png');
    files.add('docs/b.txt');
    files.add('a.png');

    expect(await files.toToolFiles()).toEqual([
      { name: 'a.png', data: Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x00, 0xff]).toString('base64') },
      { name: 'b.txt', data: Buffer.from('héllo', 'utf8').toString('base64') },
    ]);
  });

  it('gives a path one index for the whole call: documents and direct additions share it', async () => {
    const dir = await tempDir();
    const files = new FileCollector(dir);
    const description = markdownToDoc('![a](a.png) [b](attachment:b.pdf)', files);
    const dod = markdownToDoc('Done when ![a](./a.png) matches', files);

    expect(files.add('a.png')).toBe(0);
    expect(files.add('c.txt')).toBe(2);
    expect(JSON.stringify(description)).toContain('"fileIndex":0');
    expect(JSON.stringify(dod)).toContain('"fileIndex":0');
    expect(JSON.stringify(dod)).not.toContain('"fileIndex":1');
    expect(files.files).toEqual(['a.png', 'b.pdf', 'c.txt'].map((name) => join(dir, name)));
  });

  it('is empty when nothing was added', async () => {
    expect(await new FileCollector(await tempDir()).toToolFiles()).toEqual([]);
  });

  it('is a usage error when a file cannot be read', async () => {
    const dir = await tempDir();
    const files = new FileCollector(dir);
    files.add('missing.png');

    await expect(files.toToolFiles()).rejects.toThrow(UsageError);
    await expect(files.toToolFiles()).rejects.toThrow(`Cannot read file ${join(dir, 'missing.png')}.`);
  });
});
