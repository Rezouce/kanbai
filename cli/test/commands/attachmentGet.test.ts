import { mkdir, readFile, readdir, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import { FakeToolCaller, runCli, tempDir } from '../helpers/index.js';

const content = Buffer.from([0x89, 0x50, 0x4e, 0x47, 0x00, 0xff, 0x0a, 0x41]);

/** get_attachment result: attachment JSON plus data (base64). */
const attachment = (extra: Record<string, unknown> = {}) => ({
  id: 7,
  originalName: 'schema.png',
  mimeType: 'image/png',
  size: content.length,
  context: 'description',
  uploadedBy: { id: 5, name: 'Alice', avatar: null },
  createdAt: '2026-11-20T10:12:00+00:00',
  url: '/api/attachments/7',
  data: content.toString('base64'),
  ...extra,
});

describe('kanbai attachment get', () => {
  it('writes the file under its originalName in the current directory and prints path and metadata', async () => {
    const cwd = await tempDir();
    const tools = new FakeToolCaller().respond('get_attachment', attachment());

    const result = await runCli(['attachment', 'get', '7'], { tools, cwd });

    const path = join(cwd, 'schema.png');
    expect(result.code).toBe(0);
    expect(result.stderr).toBe('');
    expect(tools.calls).toEqual([{ name: 'get_attachment', args: { id: 7 } }]);
    expect(await readFile(path)).toEqual(content);
    expect(result.stdout).toBe(
      [
        `Fichier écrit : ${path}`,
        'Pièce jointe #7 : schema.png (image/png, 8 o), contexte description',
        'Ajoutée par Alice, le 2026-11-20 10:12 UTC',
        '',
      ].join('\n'),
    );
    expect(result.stdout).not.toContain(content.toString('base64'));
  });

  it('refuses to overwrite an existing file (code 2) and leaves it unchanged', async () => {
    const cwd = await tempDir();
    await writeFile(join(cwd, 'schema.png'), 'old');
    const tools = new FakeToolCaller().respond('get_attachment', attachment());

    const result = await runCli(['attachment', 'get', '7'], { tools, cwd });

    expect(result.code).toBe(2);
    expect(result.stdout).toBe('');
    expect(result.stderr).toBe(`Le fichier ${join(cwd, 'schema.png')} existe déjà (--force pour l'écraser).\n`);
    expect(await readFile(join(cwd, 'schema.png'), 'utf8')).toBe('old');
  });

  it('overwrites an existing file with --force', async () => {
    const cwd = await tempDir();
    await writeFile(join(cwd, 'schema.png'), 'old');
    const tools = new FakeToolCaller().respond('get_attachment', attachment());

    const result = await runCli(['attachment', 'get', '7', '--force'], { tools, cwd });

    expect(result.code).toBe(0);
    expect(await readFile(join(cwd, 'schema.png'))).toEqual(content);
  });

  it('writes into an existing directory given with -o', async () => {
    const cwd = await tempDir();
    await mkdir(join(cwd, 'downloads'));
    const tools = new FakeToolCaller().respond('get_attachment', attachment());

    const result = await runCli(['attachment', 'get', '7', '-o', 'downloads'], { tools, cwd });

    expect(result.code).toBe(0);
    expect(await readFile(join(cwd, 'downloads', 'schema.png'))).toEqual(content);
    expect(result.stdout).toContain(`Fichier écrit : ${join(cwd, 'downloads', 'schema.png')}\n`);
  });

  it('writes to the exact path given with -o, relative to the current directory', async () => {
    const cwd = await tempDir();
    const tools = new FakeToolCaller().respond('get_attachment', attachment());

    const result = await runCli(['attachment', 'get', '7', '--output', 'copie.bin'], { tools, cwd });

    expect(result.code).toBe(0);
    expect(await readFile(join(cwd, 'copie.bin'))).toEqual(content);
    expect(await readdir(cwd)).toEqual(['copie.bin']);
  });

  it('refuses to overwrite the exact path of -o without --force', async () => {
    const cwd = await tempDir();
    await writeFile(join(cwd, 'copie.bin'), 'old');
    const tools = new FakeToolCaller().respond('get_attachment', attachment());

    const refused = await runCli(['attachment', 'get', '7', '-o', 'copie.bin'], { tools, cwd });
    expect(refused.code).toBe(2);
    expect(await readFile(join(cwd, 'copie.bin'), 'utf8')).toBe('old');

    const forced = await runCli(['attachment', 'get', '7', '-o', 'copie.bin', '--force'], { tools, cwd });
    expect(forced.code).toBe(0);
    expect(await readFile(join(cwd, 'copie.bin'))).toEqual(content);
  });

  it('is a usage error when the parent directory of -o does not exist, or a directory target is missing', async () => {
    const cwd = await tempDir();
    const tools = new FakeToolCaller().respond('get_attachment', attachment());

    const noParent = await runCli(['attachment', 'get', '7', '-o', join('missing', 'x.png')], { tools, cwd });
    expect(noParent.code).toBe(2);
    expect(noParent.stderr).toContain("le dossier parent n'existe pas");

    const noDir = await runCli(['attachment', 'get', '7', '-o', 'missing/'], { tools, cwd });
    expect(noDir.code).toBe(2);
    expect(noDir.stderr).toBe(`Dossier introuvable : ${join(cwd, 'missing')}.\n`);
    expect(await readdir(cwd)).toEqual([]);
  });

  it('-o - writes the binary content on stdout and nothing else', async () => {
    const cwd = await tempDir();
    const tools = new FakeToolCaller().respond('get_attachment', attachment());

    const result = await runCli(['attachment', 'get', '7', '-o', '-'], { tools, cwd });

    expect(result.code).toBe(0);
    expect(result.stderr).toBe('');
    expect(result.stdoutBytes).toEqual(content);
    expect(await readdir(cwd)).toEqual([]);
  });

  it('--json prints the metadata without data, plus the written path', async () => {
    const cwd = await tempDir();
    const tools = new FakeToolCaller().respond('get_attachment', attachment());

    const result = await runCli(['--json', 'attachment', 'get', '7'], { tools, cwd });

    expect(result.code).toBe(0);
    const { data, ...meta } = attachment();
    void data;
    expect(JSON.parse(result.stdout)).toEqual({ ...meta, path: join(cwd, 'schema.png') });
    expect(result.stdout).not.toContain(content.toString('base64'));
    expect(await readFile(join(cwd, 'schema.png'))).toEqual(content);
  });

  it('refuses --json with -o - before any call', async () => {
    const tools = new FakeToolCaller();

    const result = await runCli(['--json', 'attachment', 'get', '7', '-o', '-'], { tools });

    expect(result.code).toBe(2);
    expect(tools.calls).toEqual([]);
  });

  it.each([
    ['../../x', 'x'],
    ['..\\..\\evil.txt', 'evil.txt'],
    ['/etc/passwd', 'passwd'],
    ['C:\\Windows\\win.ini', 'win.ini'],
    ['..', 'attachment-7'],
    ['../', 'attachment-7'],
    ['a<b>:c|d?.txt', 'a_b__c_d_.txt'],
    ['rapport.pdf. ', 'rapport.pdf'],
    ['CON.txt', '_CON.txt'],
  ])('cleans the malicious name %j into %j inside the target directory', async (originalName, expected) => {
    const root = await tempDir();
    const cwd = join(root, 'a', 'b');
    await mkdir(cwd, { recursive: true });
    const tools = new FakeToolCaller().respond('get_attachment', attachment({ originalName }));

    const result = await runCli(['attachment', 'get', '7'], { tools, cwd });

    expect(result.code).toBe(0);
    expect(await readdir(cwd)).toEqual([expected]);
    expect(await readFile(join(cwd, expected))).toEqual(content);
    expect(await readdir(root)).toEqual(['a']);
    expect(await readdir(join(root, 'a'))).toEqual(['b']);
  });

  it.each([['abc'], ['0'], ['-1'], ['7.0']])('refuses the id %s with a usage error before any call', async (id) => {
    const tools = new FakeToolCaller();

    const result = await runCli(['attachment', 'get', '--', id], { tools });

    expect(result.code).toBe(2);
    expect(result.stderr).toContain('Attachment ID must be a positive integer');
    expect(tools.calls).toEqual([]);
  });

  it('prints "Attachment not found." on stderr with code 1 and writes nothing', async () => {
    const cwd = await tempDir();
    const tools = new FakeToolCaller().refuse('get_attachment', 'Attachment not found.');

    const result = await runCli(['attachment', 'get', '404'], { tools, cwd });

    expect(result.code).toBe(1);
    expect(result.stdout).toBe('');
    expect(result.stderr).toBe('Attachment not found.\n');
    expect(tools.argsOf('get_attachment')).toEqual([{ id: 404 }]);
    expect(await readdir(cwd)).toEqual([]);
  });

  it('is a server error (code 3) when the response has no data', async () => {
    const cwd = await tempDir();
    const { data, ...meta } = attachment();
    void data;
    const tools = new FakeToolCaller().respond('get_attachment', meta);

    const result = await runCli(['attachment', 'get', '7'], { tools, cwd });

    expect(result.code).toBe(3);
    expect(await readdir(cwd)).toEqual([]);
  });
});
