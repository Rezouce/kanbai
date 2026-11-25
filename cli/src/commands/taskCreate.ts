import type { Command } from 'commander';
import { collect } from '../args.js';
import type { CommandContext } from '../context.js';
import { NotImplementedError } from '../errors.js';

export interface TaskCreateOptions {
  title: string;
  team: string;
  type: string;
  project: string;
  dod: string;
  description?: string;
  /** Repeatable, [] when absent. */
  file: string[];
}

/** `kanbai task create --title --team --type --project --dod [--description] [--file]...` -> tool `create_task` (TASK 204). */
export function registerTaskCreate(task: Command, ctx: CommandContext): void {
  task
    .command('create')
    .description('Create a To do task at the top of the team backlog')
    .requiredOption('--title <title>', 'task title')
    .requiredOption('--team <id>', 'team ID (see kanbai task prepare)')
    .requiredOption('--type <id>', 'task type ID, associated with the team')
    .requiredOption('--project <id>', 'active project ID')
    .requiredOption('--dod <markdown>', 'Definition of Done in Markdown: text, @file or - (stdin)')
    .option('--description <markdown>', 'description in Markdown: text, @file or - (stdin)')
    .option('--file <path>', 'file to attach (repeatable)', collect, [])
    .action(async (options: TaskCreateOptions) => {
      void options;
      void ctx;
      throw new NotImplementedError();
    });
}
