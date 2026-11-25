import type { Command } from 'commander';
import type { CommandContext } from '../context.js';
import { renderTaskCreationPreparation, type TaskCreationPreparation } from '../format/readViews.js';

/** `kanbai task prepare` -> tool `prepare_task_creation` (TASK 203). */
export function registerTaskPrepare(task: Command, ctx: CommandContext): void {
  task
    .command('prepare')
    .description('List the active projects and your teams with their task types (IDs for task create)')
    .action(async () => {
      const result = (await ctx.callTool('prepare_task_creation', {})) as TaskCreationPreparation;
      ctx.output.result(result, () => ctx.output.lines(renderTaskCreationPreparation(result)));
    });
}
