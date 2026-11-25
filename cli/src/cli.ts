import { homedir as osHomedir } from 'node:os';
import { resolve } from 'node:path';
import { Command, CommanderError } from 'commander';
import { KanbaiClient, type ToolCaller, redactToken } from './client.js';
import { registerAttachmentGet } from './commands/attachmentGet.js';
import { registerCommentAdd } from './commands/commentAdd.js';
import { registerConfig } from './commands/config.js';
import { registerTaskCreate } from './commands/taskCreate.js';
import { registerTaskFinish } from './commands/taskFinish.js';
import { registerTaskGet } from './commands/taskGet.js';
import { registerTaskPrepare } from './commands/taskPrepare.js';
import { registerTaskStart } from './commands/taskStart.js';
import { registerTasksAvailable } from './commands/tasksAvailable.js';
import { type ConfigEnvironment, type Connection, resolveConnection } from './config.js';
import type { CommandContext, GlobalOptions, RichText } from './context.js';
import { CliError, ExitCode } from './errors.js';
import { type FileSystem, nodeFileSystem, readStream } from './fs.js';
import { InputReader } from './input.js';
import { Output, type Writer } from './output.js';
import * as richtext from './richtext/index.js';
import { VERSION } from './version.js';

/** Dependencies of one invocation; everything but stdout/stderr defaults to the real process. */
export interface RunDeps {
  stdout: Writer;
  stderr: Writer;
  /** Reads the whole stdin (default: process.stdin). Called at most once, only for a `-` value. */
  stdin?: () => Promise<Buffer>;
  fs?: FileSystem;
  /** Current directory (default: process.cwd()). */
  cwd?: string;
  /** Environment variables (default: process.env). */
  env?: Readonly<Record<string, string | undefined>>;
  platform?: NodeJS.Platform;
  homedir?: string;
  /** Tool caller to use instead of a KanbaiClient (tests): no URL/token resolution then. */
  toolCaller?: ToolCaller;
  /** Factory of the real tool caller (default: KanbaiClient), given the resolved connection. */
  createToolCaller?: (connection: Connection) => ToolCaller;
  /** Rich text functions to use instead of src/richtext (tests); missing ones are the real ones. */
  richtext?: Partial<RichText>;
  /** Extra registrations after the real commands (tests of run() itself, e.g. a probe command). */
  extend?: (program: Command, ctx: CommandContext) => void;
}

/**
 * Builds the commander program with every command registered. `ctx` is the context of the
 * invocation; `program.opts()` gives the global options it exposes through `ctx.globalOptions()`.
 */
export function createProgram(ctx: CommandContext, stdout: Writer, stderr: Writer): Command {
  const program = new Command('kanbai')
    .description('Command-line client of the Kanbai MCP server (same token, same rules as MCP).')
    .version(VERSION, '-V, --version', 'print the version')
    .option('--json', 'print the raw result (structuredContent) as indented JSON, nothing else')
    .option('--url <url>', 'base URL of Kanbai (default: KANBAI_URL, then the configuration file)')
    .option('--token <token>', 'personal MCP token (default: KANBAI_TOKEN, then the configuration file)')
    .exitOverride()
    .configureOutput({
      writeOut: (text) => stdout.write(text),
      writeErr: (text) => stderr.write(text),
    })
    .showHelpAfterError('(add --help for usage)');

  const config = program.command('config').description('Manage the configuration file (server URL, MCP token)');
  registerConfig(config, ctx);

  const tasks = program.command('tasks').description('Lists of tasks');
  registerTasksAvailable(tasks, ctx);

  const task = program.command('task').description('Read, create, start and finish tasks');
  registerTaskGet(task, ctx);
  registerTaskPrepare(task, ctx);
  registerTaskCreate(task, ctx);
  registerTaskStart(task, ctx);
  registerTaskFinish(task, ctx);

  const attachment = program.command('attachment').description('Download attachments');
  registerAttachmentGet(attachment, ctx);

  const comment = program.command('comment').description('Comment on tasks');
  registerCommentAdd(comment, ctx);

  return program;
}

/**
 * Runs the CLI with `argv` (user arguments only, without node and the script) and resolves with the
 * exit code. Never throws and never calls process.exit: errors are printed on stderr.
 */
export async function run(argv: readonly string[], deps: RunDeps): Promise<number> {
  const fs = deps.fs ?? nodeFileSystem;
  const cwd = resolve(deps.cwd ?? process.cwd());
  const environment: ConfigEnvironment = {
    env: deps.env ?? process.env,
    platform: deps.platform ?? process.platform,
    homedir: deps.homedir ?? osHomedir(),
  };
  // Every token seen in this invocation is redacted from the error messages (defense in depth).
  const secrets = new Set<string>();
  const remember = (token: string | undefined): void => {
    if (token !== undefined && token.trim() !== '') {
      secrets.add(token.trim());
    }
  };
  remember(environment.env.KANBAI_TOKEN);

  let program: Command | undefined;
  let caller: ToolCaller | undefined;
  const globalOptions = (): GlobalOptions => {
    const options = program?.opts<{ json?: boolean; url?: string; token?: string }>() ?? {};
    remember(options.token);
    const result: GlobalOptions = { json: options.json === true };
    if (options.url !== undefined) {
      result.url = options.url;
    }
    if (options.token !== undefined) {
      result.token = options.token;
    }

    return result;
  };

  const ctx: CommandContext = {
    output: new Output(deps.stdout, deps.stderr, () => globalOptions().json),
    input: new InputReader(fs, cwd, deps.stdin ?? (() => readStream(process.stdin))),
    fs,
    cwd,
    environment,
    richtext: {
      createFileCollector: (baseDir) => new richtext.FileCollector(baseDir, fs),
      markdownToDoc: richtext.markdownToDoc,
      docToMarkdown: richtext.docToMarkdown,
      ...deps.richtext,
    },
    resolvePath: (path) => resolve(cwd, path),
    globalOptions,
    callTool: async (name, args) => {
      if (caller === undefined) {
        if (deps.toolCaller !== undefined) {
          caller = deps.toolCaller;
        } else {
          const connection = await resolveConnection(globalOptions(), environment, fs);
          remember(connection.token);
          caller = (deps.createToolCaller ?? ((c: Connection) => new KanbaiClient(c)))(connection);
        }
      }

      return caller.callTool(name, args);
    },
  };

  program = createProgram(ctx, deps.stdout, deps.stderr);
  deps.extend?.(program, ctx);
  const redact = (text: string): string => {
    globalOptions(); // remembers a --token option even when no connection was resolved
    return [...secrets].reduce(redactToken, text);
  };

  try {
    await program.parseAsync([...argv], { from: 'user' });

    return ExitCode.Success;
  } catch (error) {
    if (error instanceof CommanderError) {
      // Help and version exit with 0; commander already printed usage errors on stderr.
      return error.exitCode === 0 ? ExitCode.Success : ExitCode.Usage;
    }
    if (error instanceof CliError) {
      ctx.output.error(redact(error.message));

      return error.exitCode;
    }
    const message = error instanceof Error ? error.message : String(error);
    ctx.output.error(redact(`Unexpected error: ${message}`));

    return ExitCode.Server;
  } finally {
    try {
      await caller?.close?.();
    } catch {
      // Nothing useful to report once the command is done.
    }
  }
}
