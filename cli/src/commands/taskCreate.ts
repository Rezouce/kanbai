import type { Command } from 'commander';
import { collect, parseId } from '../args.js';
import type { CommandContext } from '../context.js';
import { addLocalFiles, field, toDoc } from '../format/writeSupport.js';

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
    .addHelpText(
      'after',
      [
        '',
        'Local files: ![alt](path.png) inserts an image, [name](attachment:path.pdf) an attachment; relative paths',
        'resolve against the directory of the @file, or the current directory. A file referenced by the description',
        'is attached to the description, by the DoD to the DoD; a file is sent once, even when referenced by both',
        '(it is then attached to each). A --file referenced nowhere is attached to the task itself.',
      ].join('\n'),
    )
    .action(async (options: TaskCreateOptions) => {
      const teamId = parseId(options.team, '--team');
      const typeId = parseId(options.type, '--type');
      const projectId = parseId(options.project, '--project');

      // Read every input first: a usage error stops the command before any conversion or tool call.
      const descriptionInput = options.description !== undefined ? await ctx.input.readMarkdown(options.description, '--description') : undefined;
      const dodInput = await ctx.input.readMarkdown(options.dod, '--dod');

      // One collector for the whole call: description, DoD and --file share the `files` list.
      const files = ctx.richtext.createFileCollector(ctx.cwd);
      const description = descriptionInput !== undefined ? toDoc(ctx, files, descriptionInput) : undefined;
      const dod = toDoc(ctx, files, dodInput);
      await addLocalFiles(ctx, files, options.file);
      const toolFiles = await files.toToolFiles();

      const args: Record<string, unknown> = { title: options.title, teamId, typeId, projectId, dod };
      if (description !== undefined) {
        args.description = description;
      }
      if (toolFiles.length > 0) {
        args.files = toolFiles;
      }

      const created = await ctx.callTool('create_task', args);
      ctx.output.result(created, () => {
        const id = String(field(created, 'id') ?? '?');
        ctx.output.line(`Task ${id} created: ${String(field(created, 'title') ?? options.title)}`);
        ctx.output.line(`Next: kanbai task get ${id}`);
      });
    });
}
