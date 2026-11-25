import type { Command } from 'commander';
import type { CommandContext } from '../context.js';
import { NotImplementedError } from '../errors.js';

/** `kanbai task get <id>` -> tool `get_task` (TASK 203). */
export function registerTaskGet(task: Command, ctx: CommandContext): void {
  task
    .command('get')
    .description('Show a task: details, description and DoD, comments, attachments, available actions')
    .argument('<id>', 'task ID')
    .action(async (id: string) => {
      void id;
      void ctx;
      throw new NotImplementedError();
    });
}
