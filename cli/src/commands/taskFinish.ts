import type { Command } from 'commander';
import type { CommandContext } from '../context.js';
import { transitionTask } from '../format/writeSupport.js';

/** `kanbai task finish <id>` -> tool `finish_task` (TASK 204). */
export function registerTaskFinish(task: Command, ctx: CommandContext): void {
  task
    .command('finish')
    .description('Move an In progress task you are assigned to to Done')
    .argument('<id>', 'task ID')
    .action(async (id: string) => {
      await transitionTask(ctx, 'finish_task', id, 'finished');
    });
}
