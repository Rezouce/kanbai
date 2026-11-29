import { Command, CommanderError, InvalidArgumentError, Option } from 'commander';
import {
  FORGE_KINDS,
  PRIORITIES,
  type BacklogFilters,
  type ForgeKind,
  type Priority,
  type RepoWarning,
  type Status,
  type TaskWritten,
} from '@kanbai/core';
import { InvalidRepoUrlError, parseRepoUrl } from '@kanbai/forges';
import { DEFAULT_PORT, type Services } from '@kanbai/server';
import { readAgentGuide } from './agent-guide.js';
import { EXIT_CODES, UsageError, describeFailure, refuse, type ExitCode } from './errors.js';
import { parseDodFile, readTextFile } from './inputs.js';
import type {
  AvailableTasksOutput,
  BacklogOutput,
  CliErrorOutput,
  HelpOutput,
  RepoAddOutput,
  RepoListOutput,
  RepoRemoveOutput,
  ServeOutput,
  StartOutput,
  TaskOutput,
} from './output.js';
import { resolveRepo, resolveTaskRef } from './refs.js';
import { parsePort, serve, type ServeRuntime } from './serve.js';
import {
  createServerServicesFromEnv,
  createServicesFromEnv,
  type CliServices,
} from './services.js';
import {
  finishHint,
  formatItems,
  formatRepoList,
  formatTask,
  formatWarnings,
  repoName,
} from './text.js';

/** Where a CLI run reads and writes. `bin.ts` passes the process; tests pass their own. */
export interface CliRuntime {
  readonly stdout: (text: string) => void;
  readonly stderr: (text: string) => void;
  /** `KANBAI_FORGE`, `KANBAI_FAKE_SEED`, `KANBAI_CONFIG`, `KANBAI_TOKEN_<HOST>`. */
  readonly env: Readonly<Record<string, string | undefined>>;
  /** Directory `--*-file` paths are relative to. */
  readonly cwd: string;
  /** Default: `createServicesFromEnv(env)`, built on the first command that needs them. */
  readonly services?: () => Promise<CliServices>;
  /** `kanbai serve`. Default: `createServerServicesFromEnv(env)`. */
  readonly serverServices?: () => Promise<Services>;
  /** `kanbai serve`: web app directory, browser, started server. */
  readonly serve?: ServeRuntime;
}

interface JsonOption {
  readonly json?: boolean;
}

const HELP_FOOTER = `
Tasks are referenced as <repo-path>#<number> (acme/api#12, group/sub/web#7), prefixed with
<host>/ only when two followed repositories share the path.

${finishHint()}

Every command takes --json: stdout is then one JSON document, and errors go to stderr as
{"error":{"code":"...","message":"...","details":...}}.

Exit codes: 0 success, 1 business refusal, 2 usage error, 3 forge, authentication or
unexpected error.

AI agents: kanbai help agents prints the workflow to follow (the agent guide).

Environment: KANBAI_CONFIG (configuration file), KANBAI_TOKEN_<HOST> (token override),
KANBAI_FORGE=fake with KANBAI_FAKE_SEED=<file> (in-memory fake forge, for tests and demos).
`;

/**
 * Runs one `kanbai` command line (arguments after the program name) and returns its exit code.
 * Never throws: failures are printed on stderr, as JSON with `--json`.
 */
export async function runCli(
  argv: readonly string[],
  runtime: CliRuntime,
  version?: string,
): Promise<ExitCode> {
  const json = argv.includes('--json');
  const program = createProgram(runtime, version, json);
  try {
    await program.parseAsync([...argv], { from: 'user' });
    return EXIT_CODES.success;
  } catch (error) {
    if (error instanceof CommanderError && error.exitCode === 0) {
      return EXIT_CODES.success;
    }
    const failure = describeFailure(error);
    if (json) {
      runtime.stderr(`${JSON.stringify(failure.output)}\n`);
    } else if (!(error instanceof CommanderError)) {
      // Commander already printed its own errors.
      runtime.stderr(formatFailure(failure.output));
    }
    return failure.exitCode;
  }
}

/**
 * Builds the `kanbai` program. Errors are thrown out of `parseAsync` (commander's included,
 * through `exitOverride`); `runCli` maps them to exit codes.
 */
export function createProgram(runtime: CliRuntime, version = '0.0.0', json = false): Command {
  let services: Promise<CliServices> | undefined;
  const getServices = (): Promise<CliServices> =>
    (services ??= (runtime.services ?? (() => createServicesFromEnv(runtime.env)))());
  const followed = async (svc: CliServices) => (await svc.config.read()).repos;

  const emit = (
    options: JsonOption,
    value: unknown,
    text: string,
    warnings: readonly RepoWarning[] = [],
  ): void => {
    if (options.json === true) {
      runtime.stdout(`${JSON.stringify(value, null, 2)}\n`);
      return;
    }
    runtime.stdout(text);
    if (warnings.length > 0) runtime.stderr(formatWarnings(warnings));
  };
  const emitTask = (options: JsonOption, written: TaskWritten, text: string): void => {
    const output: TaskOutput = { task: written.task, warnings: written.warnings };
    emit(options, output, text, written.warnings);
  };

  const program = new Command('kanbai')
    .description('KanbAI command line: sprints and Kanban on top of GitHub and GitLab issues.')
    .version(version, '-v, --version', 'print the version')
    .exitOverride()
    // Replaced by the `help [topic...]` command below, which also knows `help agents`.
    .helpCommand(false)
    .configureOutput({
      writeOut: runtime.stdout,
      // With --json, stderr carries one JSON document only: the error `runCli` writes.
      writeErr: json ? () => undefined : runtime.stderr,
      outputError: json ? () => undefined : (text, write) => write(text),
    })
    .addHelpText('after', HELP_FOOTER);

  const command = (parent: Command, nameAndArgs: string, description: string): Command =>
    parent.command(nameAndArgs).description(description).option('--json', 'print JSON');

  // --- Repositories ---------------------------------------------------------------------------

  // `kanbai help repo add` replaces `kanbai repo help add`.
  const repo = program
    .command('repo')
    .description('follow and unfollow repositories')
    .helpCommand(false);

  command(repo, 'add <url>', 'follow a repository (it needs a .kanbai.yaml)')
    .addOption(
      new Option('--forge <forge>', 'forge kind, required for self-hosted hosts').choices(
        FORGE_KINDS,
      ),
    )
    .action(async (url: string, options: JsonOption & { forge?: ForgeKind }) => {
      let location: { host: string; path: string };
      try {
        location = parseRepoUrl(url);
      } catch (error) {
        if (error instanceof InvalidRepoUrlError) {
          throw new UsageError('invalid-repo-url', error.message);
        }
        throw error;
      }
      const svc = await getServices();
      const result = await svc.repositories.follow({
        ...location,
        ...(options.forge === undefined ? {} : { forge: options.forge }),
      });
      if (!result.ok) refuse(result);
      const output: RepoAddOutput = {
        repo: result.repo,
        alreadyFollowed: result.alreadyFollowed,
        rules: result.rules,
        labels: result.labels,
      };
      const lines = [
        `${result.alreadyFollowed ? 'Already following' : 'Following'} ${repoName(result.repo)}.`,
        ...(result.labels.created.length > 0
          ? [`Created labels: ${result.labels.created.map((label) => label.name).join(', ')}.`]
          : []),
      ];
      emit(options, output, lines.join('\n') + '\n');
      if (options.json !== true) {
        for (const conflict of result.labels.caseConflicts) {
          runtime.stderr(
            `warning: ${repoName(result.repo)}: the label "${conflict.expected}" exists as "${conflict.existing}". Rename it to "${conflict.expected}".\n`,
          );
        }
      }
    });

  command(repo, 'list', 'list the followed repositories and the state of their rules').action(
    async (options: JsonOption) => {
      const svc = await getServices();
      const output: RepoListOutput = { repos: await svc.repositories.list() };
      emit(options, output, formatRepoList(output.repos));
    },
  );

  command(repo, 'remove <repo>', 'stop following a repository (path, host/path or URL)').action(
    async (input: string, options: JsonOption) => {
      const svc = await getServices();
      const result = await svc.repositories.unfollow(resolveRepo(input, await followed(svc)));
      if (!result.ok) refuse(result);
      const output: RepoRemoveOutput = { repo: result.repo };
      emit(options, output, `Stopped following ${repoName(result.repo)}.\n`);
    },
  );

  // --- Reads ----------------------------------------------------------------------------------

  interface ListOptions extends JsonOption {
    readonly backlog?: boolean;
    readonly repo?: string[];
    readonly type?: string[];
    readonly priority?: string[];
    readonly status?: string[];
    readonly ready?: boolean;
    readonly blocked?: boolean;
  }

  command(
    program,
    'list',
    'list the tasks an agent may take: active sprint, To do, unassigned, not blocked',
  )
    .option('--backlog', 'list the backlog instead: every open task, with filters')
    .option('--repo <repo>', 'backlog: repository path or host/path (repeatable)', collect)
    .option('--type <key>', 'backlog: type key (repeatable)', collect)
    .option('--priority <priority>', `backlog: ${PRIORITIES.join(', ')} (repeatable)`, collect)
    .option('--status <status>', `backlog: ${BACKLOG_STATUSES.join(', ')} (repeatable)`, collect)
    .option('--ready', 'backlog: only Ready for work tasks')
    .option('--no-ready', 'backlog: only tasks not Ready for work')
    .option('--blocked', 'backlog: only blocked tasks')
    .option('--no-blocked', 'backlog: only tasks not blocked')
    .action(async (options: ListOptions) => {
      const filters = backlogFilters(options);
      const svc = await getServices();
      if (options.backlog !== true) {
        if (filters !== null) {
          throw new UsageError('usage', 'Filters need --backlog: kanbai list --backlog --type …');
        }
        const result = await svc.taskReads.listAvailableForAgents();
        const output: AvailableTasksOutput = { ...result, finish: finishHint() };
        const header =
          result.sprint === null
            ? 'No active sprint: no task is available.\n'
            : `Sprint ${String(result.sprint)}: tasks To do, unassigned and not blocked.\n`;
        const body = result.sprint === null ? '' : formatItems(result.items);
        emit(
          options,
          output,
          `${header}${body}\nStart one with: kanbai start <ref>\n${finishHint()}\n`,
          result.warnings,
        );
        return;
      }
      // Resolved like every other repository argument, so a typo or an unfollowed repository is
      // refused instead of filtering everything out.
      const repos = await followed(svc);
      const resolved =
        filters?.repo === undefined
          ? filters
          : { ...filters, repo: filters.repo.map((input) => repoName(resolveRepo(input, repos))) };
      const result = await svc.taskReads.listBacklog(resolved ?? {});
      const output: BacklogOutput = { items: result.items, warnings: result.warnings };
      emit(options, output, formatItems(result.items), result.warnings);
    });

  command(
    program,
    'get <ref>',
    'show a task: status, labels, description, Definition of Done, comments',
  ).action(async (input: string, options: JsonOption) => {
    const svc = await getServices();
    const result = await svc.taskReads.getTask(resolveTaskRef(input, await followed(svc)));
    if (!result.ok) refuse(result);
    emitTask(options, result, formatTask(result.task));
  });

  // --- Writes ---------------------------------------------------------------------------------

  interface CreateOptions extends JsonOption {
    readonly repo: string;
    readonly title: string;
    readonly type: string;
    readonly priority?: Priority;
    readonly storyPoints?: string;
    readonly description?: string;
    readonly descriptionFile?: string;
    readonly dod?: string[];
    readonly dodFile?: string;
  }

  command(program, 'create', 'create a task')
    .requiredOption('--repo <repo>', 'repository path or host/path')
    .requiredOption('--title <title>', 'title')
    .requiredOption('--type <key>', 'type key from the .kanbai.yaml')
    .addOption(new Option('--priority <priority>', 'priority (default normal)').choices(PRIORITIES))
    .option('--story-points <n>', 'estimate')
    .option('--description <markdown>', 'description')
    .addOption(
      new Option('--description-file <path>', 'description, from a file').conflicts('description'),
    )
    .option('--dod <criterion>', 'Definition of Done criterion (repeatable)', append)
    .addOption(
      new Option(
        '--dod-file <path>',
        'Definition of Done: one criterion per line, or a Markdown checklist',
      ).conflicts('dod'),
    )
    .action(async (options: CreateOptions) => {
      let definitionOfDone: string[];
      if (options.dodFile !== undefined) {
        definitionOfDone = parseDodFile(
          await readTextFile(options.dodFile, runtime.cwd, '--dod-file'),
        );
      } else {
        // Optional: without a Definition of Done, the task is not Ready until it gets one.
        definitionOfDone = options.dod ?? [];
      }
      const description =
        options.descriptionFile !== undefined
          ? await readTextFile(options.descriptionFile, runtime.cwd, '--description-file')
          : options.description;
      const storyPoints =
        options.storyPoints === undefined ? undefined : parseNumber(options.storyPoints);

      const svc = await getServices();
      const result = await svc.taskWrites.createTask({
        repo: resolveRepo(options.repo, await followed(svc)),
        title: options.title,
        type: options.type,
        definitionOfDone,
        ...(options.priority === undefined ? {} : { priority: options.priority }),
        ...(description === undefined ? {} : { description }),
        ...(storyPoints === undefined ? {} : { storyPoints }),
      });
      if (!result.ok) refuse(result);
      emitTask(
        options,
        result,
        `Created ${result.task.ref} · ${result.task.title}\n${result.task.url}\n`,
      );
    });

  command(program, 'start <ref>', 'move a task to In progress and assign it to you')
    .option('--take-over', 'take the task from the person assigned to it')
    .action(async (input: string, options: JsonOption & { takeOver?: boolean }) => {
      const svc = await getServices();
      const ref = resolveTaskRef(input, await followed(svc));
      const result = await svc.workflow.start(ref, { takeOver: options.takeOver === true });
      if (!result.ok) refuse(result);
      const { task } = result;
      const output: StartOutput = {
        task,
        warnings: result.warnings,
        finish: finishHint(task.number),
      };
      const assignee = task.assignee === null ? '' : `, assigned to @${task.assignee.login}`;
      emit(
        options,
        output,
        `Started ${task.ref} · ${task.title} (In progress${assignee}).\n${finishHint(task.number)}\n`,
        result.warnings,
      );
    });

  command(program, 'comment <ref>', 'comment on a task')
    .option('--body <markdown>', 'comment')
    .addOption(new Option('--body-file <path>', 'comment, from a file').conflicts('body'))
    .action(async (input: string, options: JsonOption & { body?: string; bodyFile?: string }) => {
      let body: string;
      if (options.bodyFile !== undefined) {
        body = await readTextFile(options.bodyFile, runtime.cwd, '--body-file');
      } else if (options.body !== undefined) {
        body = options.body;
      } else {
        throw new UsageError(
          'usage',
          'A comment is required: --body <markdown> or --body-file <path>.',
        );
      }
      const svc = await getServices();
      const result = await svc.workflow.comment(resolveTaskRef(input, await followed(svc)), body);
      if (!result.ok) refuse(result);
      emitTask(options, result, `Commented on ${result.task.ref}.\n`);
    });

  command(program, 'block <ref>', 'block a task, with the reason')
    .requiredOption('--reason <text>', 'why the task is blocked')
    .action(async (input: string, options: JsonOption & { reason: string }) => {
      const svc = await getServices();
      const ref = resolveTaskRef(input, await followed(svc));
      const result = await svc.workflow.block(ref, options.reason);
      if (!result.ok) refuse(result);
      emitTask(options, result, `Blocked ${result.task.ref}: ${options.reason.trim()}\n`);
    });

  command(program, 'unblock <ref>', 'unblock a task').action(
    async (input: string, options: JsonOption) => {
      const svc = await getServices();
      const result = await svc.workflow.unblock(resolveTaskRef(input, await followed(svc)));
      if (!result.ok) refuse(result);
      emitTask(options, result, `Unblocked ${result.task.ref}.\n`);
    },
  );

  command(program, 'approve <ref>', 'approve a task with your 👍, or withdraw it')
    .option('--withdraw', 'remove your 👍 instead')
    .action(async (input: string, options: JsonOption & { withdraw?: boolean }) => {
      const svc = await getServices();
      const ref = resolveTaskRef(input, await followed(svc));
      const result =
        options.withdraw === true
          ? await svc.workflow.withdrawApproval(ref)
          : await svc.workflow.approve(ref);
      if (!result.ok) refuse(result);
      const { valid, required } = result.task.approvals;
      const count = `${String(valid)}/${required === null ? '-' : String(required)} approvals`;
      emitTask(
        options,
        result,
        options.withdraw === true
          ? `Withdrew your approval of ${result.task.ref} (${count}).\n`
          : `Approved ${result.task.ref} (${count}).\n`,
      );
    });

  // --- Web UI ---------------------------------------------------------------------------------

  command(program, 'serve', 'start the web UI on 127.0.0.1 and open it in the browser')
    .option('--port <port>', 'port, 0 for any free one', parsePort, DEFAULT_PORT)
    .option('--no-open', 'do not open the browser')
    .action(async (options: JsonOption & { port: number; open: boolean }) => {
      const services = await (
        runtime.serverServices ?? (() => createServerServicesFromEnv(runtime.env))
      )();
      const server = await serve(services, options, runtime.serve ?? {});
      const output: ServeOutput = { url: server.url, port: server.port, forge: services.mode };
      const fake = services.mode === 'fake' ? ' (fake forge)' : '';
      emit(
        options,
        output,
        `KanbAI is running on ${server.url}${fake}
Press Ctrl+C to stop.
`,
      );
    });

  // --- Help ---------------------------------------------------------------------------------

  command(
    program,
    'help [topic...]',
    'show the help of a command, or with "agents" the guide for AI agents',
  ).action(async (topic: string[], options: JsonOption) => {
    if (topic.length === 1 && topic[0] === 'agents') {
      const guide = await readAgentGuide();
      const output: HelpOutput = { topic: 'agents', text: guide };
      emit(options, output, guide);
      return;
    }
    let target = program;
    for (const name of topic) {
      const next = target.commands.find((candidate) => candidate.name() === name);
      if (next === undefined) {
        throw new UsageError(
          'usage',
          `Unknown help topic "${topic.join(' ')}". Run kanbai --help, or kanbai help agents.`,
        );
      }
      target = next;
    }
    if (options.json !== true) {
      target.outputHelp();
      return;
    }
    // outputHelp, unlike helpInformation, adds the text of addHelpText (the program's footer):
    // capture what it writes, so the JSON text is the same as `--help`.
    const configuration = target.configureOutput();
    let text = '';
    target.configureOutput({ ...configuration, writeOut: (chunk) => (text += chunk) });
    try {
      target.outputHelp();
    } finally {
      target.configureOutput(configuration);
    }
    const output: HelpOutput = { topic: topic.length === 0 ? null : topic.join(' '), text };
    emit(options, output, text);
  });

  return program;
}

/** Statuses of open tasks: the backlog has no Done or Abandoned task. */
const BACKLOG_STATUSES = ['todo', 'in-progress'] as const satisfies readonly Status[];

/** Repeatable option, values kept as given (a criterion may contain commas). */
function append(value: string, previous: string[] | undefined): string[] {
  return [...(previous ?? []), value];
}

/** Repeatable option, comma-separated values allowed: `--type a --type b,c`. */
function collect(value: string, previous: string[] | undefined): string[] {
  const values = value
    .split(',')
    .map((part) => part.trim())
    .filter((part) => part !== '');
  if (values.length === 0) {
    // An empty filter would match every task: `--repo "$REPO"` with REPO unset must not.
    throw new InvalidArgumentError('A value is required.');
  }
  return [...(previous ?? []), ...values];
}

/** The backlog filters given, null when none is. */
function backlogFilters(options: {
  readonly repo?: string[];
  readonly type?: string[];
  readonly priority?: string[];
  readonly status?: string[];
  readonly ready?: boolean;
  readonly blocked?: boolean;
}): BacklogFilters | null {
  const filters: {
    -readonly [K in keyof BacklogFilters]: BacklogFilters[K];
  } = {};
  if (options.repo !== undefined) filters.repo = options.repo;
  if (options.type !== undefined) filters.type = options.type;
  if (options.priority !== undefined) {
    filters.priority = oneOf(options.priority, PRIORITIES, '--priority');
  }
  if (options.status !== undefined) {
    filters.status = oneOf(options.status, BACKLOG_STATUSES, '--status');
  }
  if (options.ready !== undefined) filters.ready = [options.ready];
  if (options.blocked !== undefined) filters.blocked = [options.blocked];
  return Object.keys(filters).length === 0 ? null : filters;
}

function oneOf<T extends string>(
  values: readonly string[],
  allowed: readonly T[],
  option: string,
): T[] {
  for (const value of values) {
    if (!(allowed as readonly string[]).includes(value)) {
      throw new UsageError(
        'usage',
        `${option} must be one of ${allowed.join(', ')}, not "${value}".`,
      );
    }
  }
  return values as T[];
}

function parseNumber(text: string): number {
  const value = Number(text);
  if (text.trim() === '' || Number.isNaN(value)) {
    throw new UsageError('usage', `--story-points must be a number, not "${text}".`);
  }
  return value;
}

/** Text of a failure: the message, and what a missing or invalid .kanbai.yaml needs. */
function formatFailure(output: CliErrorOutput): string {
  const { code, message, details } = output.error;
  const lines = [`error: ${message}`];
  if (code === 'invalid-rules' && hasField(details, 'errors') && Array.isArray(details.errors)) {
    lines.push(...details.errors.map((error) => `  - ${String(error)}`));
  }
  if (
    (code === 'missing-rules' || code === 'invalid-rules') &&
    hasField(details, 'defaultRules') &&
    typeof details.defaultRules === 'string'
  ) {
    const file = hasField(details, 'file') ? String(details.file) : '.kanbai.yaml';
    lines.push('', `Default ${file}:`, '', details.defaultRules.trimEnd());
  }
  return lines.join('\n') + '\n';
}

function hasField<K extends string>(value: unknown, key: K): value is Record<K, unknown> {
  return typeof value === 'object' && value !== null && key in value;
}
