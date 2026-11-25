import type { Command } from 'commander';
import { collect, parseId } from '../args.js';
import type { CommandContext } from '../context.js';
import { addLocalFiles, field, toDoc } from '../format/writeSupport.js';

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
    .addHelpText(
      'after',
      [
        '',
        'Local files: ![alt](path.png) inserts an image, [name](attachment:path.pdf) an attachment; relative paths',
        'resolve against the directory of the @file, or the current directory. Every file, referenced or not',
        '(--file), becomes an attachment of the comment.',
      ].join('\n'),
    )
    .action(async (taskId: string, options: CommentAddOptions) => {
      const id = parseId(taskId, 'Task ID');
      const message = await ctx.input.readMarkdown(options.message, '--message');

      const files = ctx.richtext.createFileCollector(ctx.cwd);
      const content = toDoc(ctx, files, message);
      await addLocalFiles(ctx, files, options.file);
      const toolFiles = await files.toToolFiles();

      const args: Record<string, unknown> = { id, content };
      if (toolFiles.length > 0) {
        args.files = toolFiles;
      }

      const added = await ctx.callTool('add_comment', args);
      ctx.output.result(added, () => {
        const attachments = field(added, 'attachments');
        const count = Array.isArray(attachments) ? attachments.length : 0;
        const suffix = count > 0 ? ` (${count} attachment${count > 1 ? 's' : ''})` : '';
        ctx.output.line(`Comment ${String(field(added, 'id') ?? '?')} added to task ${id}${suffix}.`);
      });
    });
}
