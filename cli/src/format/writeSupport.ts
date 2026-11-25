import { resolve } from 'node:path';
import { parseId } from '../args.js';
import type { CommandContext } from '../context.js';
import { UsageError } from '../errors.js';
import type { MarkdownInput } from '../input.js';
import type { FileCollector, TipTapDoc } from '../richtext/index.js';

/**
 * View of a shared FileCollector for one Markdown document whose relative paths resolve against
 * `baseDir` (the directory of its `@file`, or the current directory): `add()` resolves the path there
 * and delegates to the shared collector, so every document of a call fills the same `files` list with
 * consistent indexes. Everything else is the shared collector itself.
 */
export function collectorFor(shared: FileCollector, baseDir: string): FileCollector {
  return new Proxy(shared, {
    get(target, property) {
      if (property === 'add') {
        return (path: string): number => target.add(resolve(baseDir, path));
      }
      if (property === 'baseDir') {
        return baseDir;
      }
      const value: unknown = Reflect.get(target, property, target);

      return typeof value === 'function' ? value.bind(target) : value;
    },
  });
}

/** Converts a Markdown option value to a TipTap document, its local files going to `shared`. */
export function toDoc(ctx: CommandContext, shared: FileCollector, input: MarkdownInput): TipTapDoc {
  return ctx.richtext.markdownToDoc(input.text, collectorFor(shared, input.baseDir));
}

/**
 * Adds the `--file` paths (relative to the current directory) to the collector, after checking that
 * each one is a readable file: UsageError otherwise, before any tool call.
 */
export async function addLocalFiles(ctx: CommandContext, shared: FileCollector, paths: readonly string[]): Promise<void> {
  for (const path of paths) {
    const absolute = ctx.resolvePath(path);
    let isFile = false;
    try {
      isFile = (await ctx.fs.stat(absolute)).isFile();
    } catch {
      isFile = false;
    }
    if (!isFile) {
      throw new UsageError(`--file: cannot read file ${path}.`);
    }
    shared.add(absolute);
  }
}

/** Object field of a tool result, if the result is an object. */
export function field(value: unknown, name: string): unknown {
  return typeof value === 'object' && value !== null ? (value as Record<string, unknown>)[name] : undefined;
}

const STATUS_LABELS: Record<string, string> = { todo: 'To do', in_progress: 'In progress', done: 'Done' };

/** Readable status (`in_progress` -> `In progress`); unknown values as they are. */
export function statusLabel(status: unknown): string {
  const text = String(status ?? '?');

  return STATUS_LABELS[text] ?? text;
}

/** `Alice (#3), Bob (#4)`, or `none`. */
export function assigneesLabel(assignees: unknown): string {
  if (!Array.isArray(assignees) || assignees.length === 0) {
    return 'none';
  }

  return assignees.map((assignee) => `${String(field(assignee, 'name') ?? '?')} (#${String(field(assignee, 'id') ?? '?')})`).join(', ');
}

/** Runs `start_task` / `finish_task` on a task ID and prints `Task <id> <verb>: <status>` and the assignees. */
export async function transitionTask(ctx: CommandContext, tool: 'start_task' | 'finish_task', id: string, verb: string): Promise<void> {
  const taskId = parseId(id, 'Task ID');
  const task = await ctx.callTool(tool, { id: taskId });
  ctx.output.result(task, () => {
    ctx.output.line(`Task ${String(field(task, 'id') ?? taskId)} ${verb}: ${statusLabel(field(task, 'status'))}`);
    ctx.output.line(`Assignees: ${assigneesLabel(field(task, 'assignees'))}`);
  });
}
