import type { Command } from 'commander';
import type { CommandContext } from '../context.js';
import { renderAvailableTasks, type TaskSummary } from '../format/readViews.js';

/** `kanbai tasks available` -> tool `list_available_tasks` (TASK 203). */
export function registerTasksAvailable(tasks: Command, ctx: CommandContext): void {
  tasks
    .command('available')
    .description('List the To do, unassigned, unblocked tasks of the active sprints of your teams')
    .action(async () => {
      const result = (await ctx.callTool('list_available_tasks', {})) as { tasks: TaskSummary[] };
      ctx.output.result(result, () => ctx.output.lines(renderAvailableTasks(result.tasks ?? [])));
    });
}
