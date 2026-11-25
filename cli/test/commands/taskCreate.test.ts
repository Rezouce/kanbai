import { mkdir, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import type { RichText } from '../../src/context.js';
import type { FileCollector, TipTapDoc, TipTapNode } from '../../src/richtext/index.js';
import { FakeToolCaller, runCli, tempDir } from '../helpers/index.js';

const b64 = (text: string): string => Buffer.from(text).toString('base64');

/**
 * Markdown-independent stand-in for markdownToDoc: one paragraph with the raw text, then one image node
 * per `![alt](path)`, added to the collector like the real module does.
 */
const fakeRichtext: Partial<RichText> = {
  markdownToDoc(markdown: string, files: FileCollector): TipTapDoc {
    const content: TipTapNode[] = [{ type: 'paragraph', content: [{ type: 'text', text: markdown }] }];
    for (const match of markdown.matchAll(/!\[([^\]]*)\]\(([^)]+)\)/g)) {
      content.push({ type: 'image', attrs: { alt: match[1], fileIndex: files.add(match[2] ?? '') } });
    }

    return { type: 'doc', content };
  },
};

const para = (text: string): TipTapDoc => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] });

const createdTask = {
  id: 42,
  title: 'Fix login',
  status: 'todo',
  assignees: [],
  project: { id: 3, name: 'Kanbai' },
};

const base = ['task', 'create', '--title', 'Fix login', '--team', '1', '--type', '2', '--project', '3'];

function findNodes(node: TipTapNode | TipTapDoc, type: string): TipTapNode[] {
  const found: TipTapNode[] = node.type === type ? [node as TipTapNode] : [];
  for (const child of node.content ?? []) {
    found.push(...findNodes(child, type));
  }

  return found;
}

describe('kanbai task create', () => {
  it('sends the converted documents and integer IDs, prints the created task', async () => {
    const tools = new FakeToolCaller().respond('create_task', createdTask);
    const result = await runCli([...base, '--dod', 'Tests pass', '--description', 'The bug'], { tools, richtext: fakeRichtext });

    expect(result.code).toBe(0);
    expect(tools.calls).toEqual([
      {
        name: 'create_task',
        args: { title: 'Fix login', teamId: 1, typeId: 2, projectId: 3, dod: para('Tests pass'), description: para('The bug') },
      },
    ]);
    expect(result.stdout).toBe('Task 42 created: Fix login\nNext: kanbai task get 42\n');
    expect(result.stderr).toBe('');
  });

  it('omits description and files when absent', async () => {
    const tools = new FakeToolCaller().respond('create_task', createdTask);
    const result = await runCli([...base, '--dod', 'Done'], { tools, richtext: fakeRichtext });

    expect(result.code).toBe(0);
    expect(Object.keys(tools.argsOf('create_task')[0] ?? {})).toEqual(['title', 'teamId', 'typeId', 'projectId', 'dod']);
  });

  it('prints the returned task with --json, nothing else', async () => {
    const tools = new FakeToolCaller().respond('create_task', createdTask);
    const result = await runCli(['--json', ...base, '--dod', 'Done'], { tools, richtext: fakeRichtext });

    expect(result.code).toBe(0);
    expect(JSON.parse(result.stdout)).toEqual(createdTask);
  });

  it('reads --dod from a file and --description from stdin', async () => {
    const cwd = await tempDir();
    await writeFile(join(cwd, 'dod.md'), '﻿All tests pass');
    const tools = new FakeToolCaller().respond('create_task', createdTask);
    const result = await runCli([...base, '--dod', '@dod.md', '--description', '-'], { tools, cwd, stdin: 'From stdin', richtext: fakeRichtext });

    expect(result.code).toBe(0);
    expect(result.stdinReads).toBe(1);
    expect(tools.argsOf('create_task')[0]).toMatchObject({ dod: para('All tests pass'), description: para('From stdin') });
  });

  it('sends one files list shared by description, DoD and --file, paths relative to each Markdown', async () => {
    const cwd = await tempDir();
    await mkdir(join(cwd, 'notes'));
    await writeFile(join(cwd, 'notes', 'desc.md'), 'See ![before](shot.png)');
    await writeFile(join(cwd, 'notes', 'shot.png'), 'PNG-notes');
    await writeFile(join(cwd, 'result.png'), 'PNG-cwd');
    await writeFile(join(cwd, 'logs.txt'), 'log lines');
    const tools = new FakeToolCaller().respond('create_task', createdTask);
    const result = await runCli([...base, '--description', '@notes/desc.md', '--dod', 'Like ![after](result.png)', '--file', 'logs.txt'], {
      tools,
      cwd,
      richtext: fakeRichtext,
    });

    expect(result.code).toBe(0);
    const args = tools.argsOf('create_task')[0] as { description: TipTapDoc; dod: TipTapDoc; files: unknown };
    expect(findNodes(args.description, 'image')).toEqual([{ type: 'image', attrs: { alt: 'before', fileIndex: 0 } }]);
    expect(findNodes(args.dod, 'image')).toEqual([{ type: 'image', attrs: { alt: 'after', fileIndex: 1 } }]);
    expect(args.files).toEqual([
      { name: 'shot.png', data: b64('PNG-notes') },
      { name: 'result.png', data: b64('PNG-cwd') },
      { name: 'logs.txt', data: b64('log lines') },
    ]);
  });

  it('with the real Markdown module: local image and attachment link get consistent fileIndex', async () => {
    const cwd = await tempDir();
    await mkdir(join(cwd, 'notes'));
    await writeFile(join(cwd, 'notes', 'desc.md'), 'Bug: ![screen](shot.png)');
    await writeFile(join(cwd, 'notes', 'shot.png'), 'PNG');
    await writeFile(join(cwd, 'trace.log'), 'trace');
    const tools = new FakeToolCaller().respond('create_task', createdTask);
    const result = await runCli([...base, '--description', '@notes/desc.md', '--dod', 'Fixed, see [trace](attachment:trace.log)'], { tools, cwd });

    expect(result.stderr).toBe('');
    expect(result.code).toBe(0);
    const args = tools.argsOf('create_task')[0] as { description: TipTapDoc; dod: TipTapDoc; files: unknown };
    expect(findNodes(args.description, 'image').map((node) => node.attrs?.fileIndex)).toEqual([0]);
    expect(findNodes(args.dod, 'attachment').map((node) => node.attrs?.fileIndex)).toEqual([1]);
    expect(args.files).toEqual([
      { name: 'shot.png', data: b64('PNG') },
      { name: 'trace.log', data: b64('trace') },
    ]);
  });

  it('with the real Markdown module: a file cited by the description, the DoD and --file is sent once', async () => {
    const cwd = await tempDir();
    await mkdir(join(cwd, 'notes'));
    await writeFile(join(cwd, 'notes', 'desc.md'), 'Before: ![screen](../shot.png) and [trace](attachment:../trace.log)');
    await writeFile(join(cwd, 'shot.png'), 'PNG');
    await writeFile(join(cwd, 'trace.log'), 'trace');
    await writeFile(join(cwd, 'other.txt'), 'other');
    const tools = new FakeToolCaller().respond('create_task', createdTask);
    const result = await runCli(
      [...base, '--description', '@notes/desc.md', '--dod', 'No longer like ![screen](shot.png)', '--file', 'shot.png', '--file', 'other.txt'],
      { tools, cwd },
    );

    expect(result.stderr).toBe('');
    expect(result.code).toBe(0);
    const args = tools.argsOf('create_task')[0] as { description: TipTapDoc; dod: TipTapDoc; files: unknown };
    expect(findNodes(args.description, 'image').map((node) => node.attrs?.fileIndex)).toEqual([0]);
    expect(findNodes(args.description, 'attachment').map((node) => node.attrs?.fileIndex)).toEqual([1]);
    expect(findNodes(args.dod, 'image').map((node) => node.attrs?.fileIndex)).toEqual([0]);
    expect(args.files).toEqual([
      { name: 'shot.png', data: b64('PNG') },
      { name: 'trace.log', data: b64('trace') },
      { name: 'other.txt', data: b64('other') },
    ]);
  });

  it.each([
    ['--team', 'abc'],
    ['--type', '0'],
    ['--project', '-3'],
  ])('refuses a non-integer %s (code 2, no call)', async (option, value) => {
    const tools = new FakeToolCaller();
    const argv = [...base, '--dod', 'Done'];
    argv[argv.indexOf(option) + 1] = value;
    const result = await runCli(argv, { tools, richtext: fakeRichtext });

    expect(result.code).toBe(2);
    expect(result.stderr).toContain(option);
    expect(tools.calls).toEqual([]);
  });

  it('refuses two options reading stdin (code 2, no call)', async () => {
    const tools = new FakeToolCaller();
    const result = await runCli([...base, '--dod', '-', '--description', '-'], { tools, stdin: 'x', richtext: fakeRichtext });

    expect(result.code).toBe(2);
    expect(tools.calls).toEqual([]);
  });

  it('refuses a missing @file (code 2, no call)', async () => {
    const tools = new FakeToolCaller();
    const result = await runCli([...base, '--dod', '@missing.md'], { tools, richtext: fakeRichtext });

    expect(result.code).toBe(2);
    expect(result.stderr).toBe('Cannot read file missing.md.\n');
    expect(tools.calls).toEqual([]);
  });

  it('refuses a missing or directory --file (code 2, no call)', async () => {
    const cwd = await tempDir();
    await mkdir(join(cwd, 'dir'));
    for (const path of ['missing.txt', 'dir']) {
      const tools = new FakeToolCaller();
      const result = await runCli([...base, '--dod', 'Done', '--file', path], { tools, cwd, richtext: fakeRichtext });

      expect(result.code).toBe(2);
      expect(result.stderr).toBe(`--file: cannot read file ${path}.\n`);
      expect(tools.calls).toEqual([]);
    }
  });

  it('refuses a missing file referenced by the Markdown (code 2, no call)', async () => {
    const tools = new FakeToolCaller();
    const result = await runCli([...base, '--dod', 'Done ![x](nowhere.png)'], { tools, richtext: fakeRichtext });

    expect(result.code).toBe(2);
    expect(result.stderr).toContain('nowhere.png');
    expect(tools.calls).toEqual([]);
  });

  it('prints a business refusal on stderr (code 1)', async () => {
    const tools = new FakeToolCaller().refuse('create_task', 'Team 1 is not one of your teams.');
    const result = await runCli([...base, '--dod', 'Done'], { tools, richtext: fakeRichtext });

    expect(result.code).toBe(1);
    expect(result.stderr).toBe('Team 1 is not one of your teams.\n');
    expect(result.stdout).toBe('');
  });
});
