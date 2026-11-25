import type { Command } from 'commander';
import type { CommandContext } from '../context.js';
import { NotImplementedError } from '../errors.js';

/** `kanbai task start <id>` -> tool `start_task` (TASK 204). */
export function registerTaskStart(task: Command, ctx: CommandContext): void {
  task
    .command('start')
    .description('Move a To do task to In progress (you become its assignee if it has none)')
    .argument('<id>', 'task ID')
    .action(async (id: string) => {
      void id;
      void ctx;
      throw new NotImplementedError();
    });
}
