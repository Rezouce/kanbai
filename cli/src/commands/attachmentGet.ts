import { join } from 'node:path';
import type { Command } from 'commander';
import { parseId } from '../args.js';
import type { CommandContext } from '../context.js';
import { ConnectionError, UsageError } from '../errors.js';
import { type AttachmentMeta, renderAttachmentWritten } from '../format/readViews.js';
import { fsErrorCode } from '../fs.js';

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
      const attachmentId = parseId(id, 'Attachment ID');
      const toStdout = options.output === '-';
      if (toStdout && ctx.output.json) {
        throw new UsageError('--json et -o - sont incompatibles : stdout reçoit déjà le contenu du fichier.');
      }

      const result = (await ctx.callTool('get_attachment', { id: attachmentId })) as AttachmentMeta & { data?: unknown };
      const { data, ...meta } = result;
      if (typeof data !== 'string') {
        throw new ConnectionError('Réponse inattendue du serveur : get_attachment sans contenu (data).');
      }
      const content = Buffer.from(data, 'base64');

      if (toStdout) {
        ctx.output.raw(content);

        return;
      }

      const path = await targetPath(ctx, options.output, meta);
      await writeContent(ctx, path, content, options.force === true);
      ctx.output.result(meta, () => ctx.output.lines(renderAttachmentWritten(meta, path)), { ...meta, path });
    });
}

/**
 * Absolute path to write: `<cwd>/<name>` without `-o`, `<dir>/<name>` for an existing directory (or a
 * target ending with a path separator), the exact path otherwise. `<name>` is the cleaned originalName.
 */
async function targetPath(ctx: CommandContext, output: string | undefined, meta: AttachmentMeta): Promise<string> {
  const name = safeFileName(meta.originalName, meta.id);
  if (output === undefined) {
    return join(ctx.cwd, name);
  }
  if (output.trim() === '') {
    throw new UsageError('-o attend un chemin de fichier, un dossier existant ou -.');
  }
  const resolved = ctx.resolvePath(output);
  let isDirectory = false;
  try {
    isDirectory = (await ctx.fs.stat(resolved)).isDirectory();
  } catch (error) {
    if (fsErrorCode(error) !== 'ENOENT') {
      throw new UsageError(`Impossible d'accéder à ${resolved}.`);
    }
    if (/[\\/]$/.test(output)) {
      throw new UsageError(`Dossier introuvable : ${resolved}.`);
    }
  }

  return isDirectory ? join(resolved, name) : resolved;
}

async function writeContent(ctx: CommandContext, path: string, content: Buffer, force: boolean): Promise<void> {
  try {
    await ctx.fs.writeFile(path, content, { flag: force ? 'w' : 'wx' });
  } catch (error) {
    switch (fsErrorCode(error)) {
      case 'EEXIST':
        throw new UsageError(`Le fichier ${path} existe déjà (--force pour l'écraser).`);
      case 'ENOENT':
        throw new UsageError(`Impossible d'écrire ${path} : le dossier parent n'existe pas.`);
      case 'EISDIR':
        throw new UsageError(`Impossible d'écrire ${path} : c'est un dossier.`);
      default:
        throw new UsageError(`Impossible d'écrire ${path}.`);
    }
  }
}

const WINDOWS_RESERVED = /^(con|prn|aux|nul|com[0-9]|lpt[0-9])(\..*)?$/i;

/**
 * File name from the server's originalName, safe to join to a directory: last path segment only (no
 * separator, no `.`/`..`), control and Windows-forbidden characters replaced, no trailing dot or space,
 * no reserved device name. Falls back to `attachment-<id>` when nothing is left.
 */
export function safeFileName(originalName: string, id: number): string {
  const segments = originalName.split(/[\\/]/).filter((segment) => segment !== '' && segment !== '.' && segment !== '..');
  let name = (segments.at(-1) ?? '')
    .replace(/[\u0000-\u001f\u007f<>:"|?*]/g, '_')
    .trim()
    .replace(/[. ]+$/, '');
  if (name === '' || /^\.+$/.test(name)) {
    return `attachment-${id}`;
  }
  if (WINDOWS_RESERVED.test(name)) {
    name = `_${name}`;
  }

  return name;
}
