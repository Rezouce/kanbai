import type { Command } from 'commander';
import type { CommandContext } from '../context.js';
import { NotImplementedError } from '../errors.js';

export interface AttachmentGetOptions {
  output?: string;
  force?: boolean;
}

/** `kanbai attachment get <id> [-o <path|dir|->] [--force]` -> tool `get_attachment` (TASK 203). */
export function registerAttachmentGet(attachment: Command, ctx: CommandContext): void {
  attachment
    .command('get')
    .description('Download an attachment to a local file')
    .argument('<id>', 'attachment ID')
    .option('-o, --output <target>', 'file path, existing directory, or - for stdout (default: current directory)')
    .option('--force', 'overwrite an existing file')
    .action(async (id: string, options: AttachmentGetOptions) => {
      void id;
      void options;
      void ctx;
      throw new NotImplementedError();
    });
}
