import { mkdir, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { describe, expect, it } from 'vitest';
import type { RichText } from '../../src/context.js';
import type { FileCollector, TipTapDoc, TipTapNode } from '../../src/richtext/index.js';
import { FakeToolCaller, runCli, tempDir } from '../helpers/index.js';

const b64 = (text: string): string => Buffer.from(text).toString('base64');

/** Markdown-independent stand-in for markdownToDoc: raw text paragraph, then one image node per `![alt](path)`. */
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

const comment = {
  id: 7,
  author: { id: 3, name: 'Alice', avatar: null },
  content: para('Done'),
  attachments: [],
  sprintOccurrence: null,
  createdAt: '2026-11-25T10:00:00+00:00',
  updatedAt: '2026-11-25T10:00:00+00:00',
};

function findNodes(node: TipTapNode | TipTapDoc, type: string): TipTapNode[] {
  const found: TipTapNode[] = node.type === type ? [node as TipTapNode] : [];
  for (const child of node.content ?? []) {
    found.push(...findNodes(child, type));
  }

  return found;
}

describe('kanbai comment add', () => {
  it('sends the task ID and the converted content, prints the comment ID', async () => {
    const tools = new FakeToolCaller().respond('add_comment', comment);
    const result = await runCli(['comment', 'add', '12', '--message', 'Done'], { tools, richtext: fakeRichtext });

    expect(result.code).toBe(0);
    expect(tools.calls).toEqual([{ name: 'add_comment', args: { id: 12, content: para('Done') } }]);
    expect(result.stdout).toBe('Comment 7 added to task 12.\n');
    expect(result.stderr).toBe('');
  });

  it('prints the returned comment with --json, nothing else', async () => {
    const tools = new FakeToolCaller().respond('add_comment', comment);
    const result = await runCli(['--json', 'comment', 'add', '12', '--message', 'Done'], { tools, richtext: fakeRichtext });

    expect(result.code).toBe(0);
    expect(JSON.parse(result.stdout)).toEqual(comment);
  });

  it('reads the message from stdin', async () => {
    const tools = new FakeToolCaller().respond('add_comment', comment);
    const result = await runCli(['comment', 'add', '12', '--message', '-'], { tools, stdin: 'From stdin', richtext: fakeRichtext });

    expect(result.code).toBe(0);
    expect(result.stdinReads).toBe(1);
    expect(tools.argsOf('add_comment')[0]).toEqual({ id: 12, content: para('From stdin') });
  });

  it('sends referenced files (relative to the @file) then the unreferenced --file ones, in one list', async () => {
    const cwd = await tempDir();
    await mkdir(join(cwd, 'notes'));
    await writeFile(join(cwd, 'notes', 'comment.md'), 'Result ![after](after.png)');
    await writeFile(join(cwd, 'notes', 'after.png'), 'PNG');
    await writeFile(join(cwd, 'logs.txt'), 'log lines');
    const tools = new FakeToolCaller().respond('add_comment', { ...comment, attachments: [{ id: 1 }, { id: 2 }] });
    const result = await runCli(['comment', 'add', '12', '--message', '@notes/comment.md', '--file', 'logs.txt'], { tools, cwd, richtext: fakeRichtext });

    expect(result.code).toBe(0);
    const args = tools.argsOf('add_comment')[0] as { content: TipTapDoc; files: unknown };
    expect(findNodes(args.content, 'image')).toEqual([{ type: 'image', attrs: { alt: 'after', fileIndex: 0 } }]);
    expect(args.files).toEqual([
      { name: 'after.png', data: b64('PNG') },
      { name: 'logs.txt', data: b64('log lines') },
    ]);
    expect(result.stdout).toBe('Comment 7 added to task 12 (2 attachments).\n');
  });

  it('with the real Markdown module: local image and attachment link get their fileIndex', async () => {
    const cwd = await tempDir();
    await writeFile(join(cwd, 'shot.png'), 'PNG');
    await writeFile(join(cwd, 'trace.log'), 'trace');
    const tools = new FakeToolCaller().respond('add_comment', comment);
    const result = await runCli(['comment', 'add', '12', '--message', 'Fixed ![screen](shot.png) and [trace](attachment:trace.log)'], { tools, cwd });

    expect(result.stderr).toBe('');
    expect(result.code).toBe(0);
    const args = tools.argsOf('add_comment')[0] as { content: TipTapDoc; files: unknown };
    expect(findNodes(args.content, 'image').map((node) => node.attrs?.fileIndex)).toEqual([0]);
    expect(findNodes(args.content, 'attachment').map((node) => node.attrs?.fileIndex)).toEqual([1]);
    expect(args.files).toEqual([
      { name: 'shot.png', data: b64('PNG') },
      { name: 'trace.log', data: b64('trace') },
    ]);
  });

  it('refuses a non-integer task ID (code 2, no call)', async () => {
    const tools = new FakeToolCaller();
    const result = await runCli(['comment', 'add', 'x', '--message', 'Done'], { tools, richtext: fakeRichtext });

    expect(result.code).toBe(2);
    expect(result.stderr).toBe('Task ID must be a positive integer, got "x".\n');
    expect(tools.calls).toEqual([]);
  });

  it('refuses a missing --file or @file (code 2, no call)', async () => {
    for (const argv of [
      ['--message', 'Done', '--file', 'missing.txt'],
      ['--message', '@missing.md'],
    ]) {
      const tools = new FakeToolCaller();
      const result = await runCli(['comment', 'add', '12', ...argv], { tools, richtext: fakeRichtext });

      expect(result.code).toBe(2);
      expect(result.stderr).toContain('missing.');
      expect(tools.calls).toEqual([]);
    }
  });

  it('prints a business refusal on stderr (code 1)', async () => {
    const tools = new FakeToolCaller().refuse('add_comment', 'Task not found.');
    const result = await runCli(['comment', 'add', '12', '--message', 'Done'], { tools, richtext: fakeRichtext });

    expect(result.code).toBe(1);
    expect(result.stderr).toBe('Task not found.\n');
    expect(result.stdout).toBe('');
  });
});
