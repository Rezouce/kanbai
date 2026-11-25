import { mkdir, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { UsageError } from '../../src/errors.js';
import { FileCollector } from '../../src/richtext/index.js';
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

  it('gives each document its own indexes, distinct from the direct additions', async () => {
    const dir = await tempDir();
    const files = new FileCollector(dir);

    expect(files.add('a.png')).toBe(0);
    expect(files.withDocument(() => [files.add('a.png'), files.add('./a.png'), files.add('b.pdf')])).toEqual([1, 1, 2]);
    expect(files.withDocument(() => [files.add('b.pdf'), files.withDocument(() => files.add('b.pdf'))])).toEqual([3, 3]);
    expect(files.add('a.png')).toBe(0);
    expect(files.add('b.pdf')).toBe(4);
    expect(files.files).toEqual(['a.png', 'a.png', 'b.pdf', 'b.pdf', 'b.pdf'].map((name) => join(dir, name)));
  });

  it('leaves the document scope when the conversion throws', async () => {
    const files = new FileCollector(await tempDir());
    files.add('a.png');

    expect(() =>
      files.withDocument(() => {
        files.add('a.png');
        throw new UsageError('refused');
      }),
    ).toThrow('refused');
    expect(files.add('a.png')).toBe(0);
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
