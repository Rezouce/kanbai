import type { Command } from 'commander';
import type { CommandContext } from '../context.js';
import { NotImplementedError } from '../errors.js';

/** `kanbai task prepare` -> tool `prepare_task_creation` (TASK 203). */
export function registerTaskPrepare(task: Command, ctx: CommandContext): void {
  task
    .command('prepare')
    .description('List the active projects and your teams with their task types (IDs for task create)')
    .action(async () => {
      void ctx;
      throw new NotImplementedError();
    });
}
