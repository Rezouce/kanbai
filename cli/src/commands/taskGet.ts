import type { Command } from 'commander';
import { parseId } from '../args.js';
import type { CommandContext } from '../context.js';
import { renderTaskDetail, type TaskDetail } from '../format/readViews.js';

/** `kanbai task get <id>` -> tool `get_task` (TASK 203). */
export function registerTaskGet(task: Command, ctx: CommandContext): void {
  task
    .command('get')
    .description('Show a task: details, description and DoD, comments, attachments, available actions')
    .argument('<id>', 'task ID')
    .action(async (id: string) => {
      const taskId = parseId(id, 'Task ID');
      const result = (await ctx.callTool('get_task', { id: taskId })) as TaskDetail;
      ctx.output.result(result, () =>
        ctx.output.lines(renderTaskDetail(result, (doc) => ctx.richtext.docToMarkdown(doc))),
      );
    });
}
