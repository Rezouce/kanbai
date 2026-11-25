import type { Command } from 'commander';
import { collect } from '../args.js';
import type { CommandContext } from '../context.js';
import { NotImplementedError } from '../errors.js';

export interface CommentAddOptions {
  message: string;
  /** Repeatable, [] when absent. */
  file: string[];
}

/** `kanbai comment add <taskId> --message <md> [--file <path>]...` -> tool `add_comment` (TASK 204). */
export function registerCommentAdd(comment: Command, ctx: CommandContext): void {
  comment
    .command('add')
    .description('Add a comment to a task')
    .argument('<taskId>', 'task ID')
    .requiredOption('--message <markdown>', 'comment in Markdown: text, @file or - (stdin)')
    .option('--file <path>', 'file to attach to the comment (repeatable)', collect, [])
    .action(async (taskId: string, options: CommentAddOptions) => {
      void taskId;
      void options;
      void ctx;
      throw new NotImplementedError();
    });
}
