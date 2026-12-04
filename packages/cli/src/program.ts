import { Command, CommanderError, Option } from 'commander';
import {
  BACKLOG_SORTS,
  BACKLOG_STATUSES,
  FORGE_KINDS,
  PRIORITIES,
  sprintName,
  statusDisplayName,
  type ForgeKind,
  type BacklogSort,
  type Priority,
  type RepoRef,
  type RepoWarning,
  type TaskEdit,
  type TaskWritten,
} from '@kanbai/core';
import { InvalidRepoUrlError, parseRepoUrl, type Services } from '@kanbai/forges';
import { readAgentGuide } from './agent-guide.js';
import { EXIT_CODES, UsageError, describeFailure, refuse, type ExitCode } from './errors.js';
import { parseDodFile, readUploadFile, readTextFile } from './inputs.js';
import type {
  AttachOutput,
  AvailableTasksOutput,
  BacklogOutput,
  CliErrorOutput,
  HelpOutput,
  RepoAddOutput,
  RepoListOutput,
  RepoRemoveOutput,
  RepoRenameOutput,
  RepoUsersOutput,
  ReviewsOutput,
  ServeOutput,
  SprintAddOutput,
  StartOutput,
  TaskOutput,
  TeamOutput,
} from './output.js';
import { resolveRepo, resolveTaskRef } from './refs.js';
import { addKanbanFilterOptions, collect, taskFilters, type TaskFilterOptions } from './filters.js';
import { exclusiveNegation } from './negation.js';
import { DEFAULT_PORT, parsePort, serve, type ServeRuntime } from './serve.js';
import { createServicesFromEnv, type CliServices } from './services.js';
import { registerSprintCommands } from './sprint-commands.js';
import {
  finishHint,
  formatItems,
  formatRepoList,
  formatReviews,
  formatTask,
  formatUsers,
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
  /** `kanbai serve`. Default: `createServicesFromEnv(env)`. */
  readonly serverServices?: () => Promise<Services>;
  /** `kanbai serve`: web app directory, browser, started server. */
  readonly serve?: ServeRuntime;
}

export interface JsonOption {
  readonly json?: boolean;
}

/** What the command groups defined outside this file share with it. */
export interface CommandContext {
  readonly runtime: CliRuntime;
  /** Built on the first command that needs them. */
  readonly getServices: () => Promise<CliServices>;
  /** The followed repositories, from the configuration. */
  readonly followed: (svc: CliServices) => Promise<readonly RepoRef[]>;
  /** Prints the JSON document with `--json`, else the text, and the warnings on stderr. */
  readonly emit: (
    options: JsonOption,
    value: unknown,
    text: string,
    warnings?: readonly RepoWarning[],
  ) => void;
  /** A subcommand with `--json`. */
  readonly command: (parent: Command, nameAndArgs: string, description: string) => Command;
}

const HELP_FOOTER = `
Tasks are referenced as <repo-path>#<number> (acme/api#12, group/sub/web#7), prefixed with
<host>/ only when two followed repositories share the path.

Every command reads and writes GitHub or GitLab directly, with the gh / glab login: no server
and no web UI is needed. kanbai serve starts the web UI for those who want it.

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
  const mode: JsonMode = { json: false };
  const program = createProgram(runtime, version, mode);
  const line = scanCommandLine(program, argv);
  // Until the action runs, errors come from parsing: guess from the command line.
  mode.json = line.json;
  // `--help --json` prints HelpOutput, as `kanbai help <command> --json` does.
  const args = line.json && line.help ? ['help', ...line.path, '--json'] : [...argv];
  // Once parsed, the action command's own --json decides.
  program.hook('preAction', (_program, action) => {
    mode.json = action.opts<JsonOption>().json === true;
  });
  try {
    await program.parseAsync(args, { from: 'user' });
    return EXIT_CODES.success;
  } catch (error) {
    if (error instanceof CommanderError && error.exitCode === 0) {
      return EXIT_CODES.success;
    }
    const failure = describeFailure(error);
    if (mode.json) {
      runtime.stderr(`${JSON.stringify(failure.output)}
`);
    } else if (!(error instanceof CommanderError)) {
      // Commander already printed its own errors.
      runtime.stderr(formatFailure(failure.output));
    }
    return failure.exitCode;
  }
}

/** Whether errors are printed as JSON. Read when commander writes an error, so it can change. */
export interface JsonMode {
  json: boolean;
}

interface CommandLine {
  /** `--json` is an option of the command line. */
  readonly json: boolean;
  /** `--help` or `-h` is an option of the command line. */
  readonly help: boolean;
  /** Names of the subcommands it reaches (`['repo', 'add']`), empty for the program. */
  readonly path: readonly string[];
}

/**
 * Reads `argv` the way commander parses it: a token taken as the value of an option
 * (`--body --json`) or after `--` is not an option. For what happens before the action.
 */
function scanCommandLine(program: Command, argv: readonly string[]): CommandLine {
  let command = program;
  let options = [...program.options];
  let json = false;
  let help = false;
  const path: string[] = [];
  for (let index = 0; index < argv.length; index += 1) {
    const token = argv[index] ?? '';
    if (token === '--') break;
    if (token === '--json') json = true;
    if (token === '--help' || token === '-h') help = true;
    if (token.startsWith('-')) {
      // `--name=value` and `-xvalue` carry their value; `--name value` takes the next token.
      const option = options.find(
        (candidate) => candidate.long === token || candidate.short === token,
      );
      if (option?.required === true) index += 1;
      continue;
    }
    const sub = command.commands.find(
      (candidate) => candidate.name() === token || candidate.aliases().includes(token),
    );
    if (sub !== undefined) {
      command = sub;
      options = [...options, ...sub.options];
      path.push(sub.name());
    }
  }
  return { json, help, path };
}

/**
 * Builds the `kanbai` program. Errors are thrown out of `parseAsync` (commander's included,
 * through `exitOverride`); `runCli` maps them to exit codes.
 */
export function createProgram(
  runtime: CliRuntime,
  version = '0.0.0',
  mode: JsonMode = { json: false },
): Command {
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
      writeErr: (text) => {
        if (!mode.json) runtime.stderr(text);
      },
      outputError: (text, write) => {
        if (!mode.json) write(text);
      },
    })
    .addHelpText('after', HELP_FOOTER);

  const command = (parent: Command, nameAndArgs: string, description: string): Command =>
    parent.command(nameAndArgs).description(description).option('--json', 'print JSON');

  // --- Repositories ---------------------------------------------------------------------------

  // `kanbai help repo add` replaces `kanbai repo help add`.
  const repo = program
    .command('repo')
    .description('list, follow, rename and unfollow repositories, list their assignable users')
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

  command(repo, 'rename <repo> [name]', 'set the display name of a repository, or remove it')
    .option('--clear', 'remove the display name')
    .action(
      async (
        input: string,
        name: string | undefined,
        options: JsonOption & { clear?: boolean },
      ) => {
        if ((name === undefined) === (options.clear !== true)) {
          throw new UsageError('usage', 'Give exactly one of <name> or --clear.');
        }
        const svc = await getServices();
        const result = await svc.repositories.rename(
          resolveRepo(input, await followed(svc)),
          name ?? null,
        );
        if (!result.ok) refuse(result);
        const output: RepoRenameOutput = { repo: result.repo, name: result.name };
        emit(
          options,
          output,
          result.name === null
            ? `${repoName(result.repo)} has no display name.\n`
            : `${repoName(result.repo)} is now shown as "${result.name}".\n`,
        );
      },
    );

  command(
    repo,
    'users <repo>',
    'list the users a task of the repository can be assigned to',
  ).action(async (input: string, options: JsonOption) => {
    const svc = await getServices();
    const target = resolveRepo(input, await followed(svc));
    const result = await svc.taskWorkflow.listAssignableUsers(target);
    if (!result.ok) refuse(result);
    const output: RepoUsersOutput = { repo: target, users: result.users };
    emit(options, output, formatUsers(result.users));
  });

  // --- Team -----------------------------------------------------------------------------------

  command(
    program,
    'team [key]',
    'show your team, or set it: in repositories shared by several teams, you see the tasks and sprints of your team',
  )
    .option('--clear', 'remove your team: every task is shown, sprints have no team')
    .action(async (key: string | undefined, options: JsonOption & { clear?: boolean }) => {
      if (key !== undefined && options.clear === true) {
        throw new UsageError('usage', 'Give <key> or --clear, not both.');
      }
      const svc = await getServices();
      let team: string | null;
      if (key === undefined && options.clear !== true) {
        team = await svc.repositories.getUserTeam();
      } else {
        const result = await svc.repositories.setUserTeam(key ?? null);
        if (!result.ok) refuse(result);
        team = result.team;
      }
      const output: TeamOutput = { team };
      emit(
        options,
        output,
        team === null ? 'You have no team: every task is shown.\n' : `Your team is ${team}.\n`,
      );
    });

  // --- Reads ----------------------------------------------------------------------------------

  command(
    program,
    'list',
    'list the tasks an agent may take: active sprint, To do, unassigned, not blocked',
  ).action(async (options: JsonOption) => {
    const svc = await getServices();
    const result = await svc.taskReads.listAvailableForAgents();
    const output: AvailableTasksOutput = { ...result, finish: finishHint() };
    const header =
      result.sprint === null
        ? 'No active sprint: no task is available.\n'
        : `${sprintName(result.sprint, result.team)}: tasks To do, unassigned and not blocked.\n`;
    const body = result.sprint === null ? '' : formatItems(result.items);
    emit(
      options,
      output,
      `${header}${body}\nStart one with: kanbai start <ref>\n${finishHint()}\n`,
      result.warnings,
    );
  });

  const backlogCommand = addKanbanFilterOptions(
    command(
      program,
      'backlog',
      'list the backlog: every open task, in backlog order, with the filters and sorts of the web UI',
    ),
  )
    .option('--priority <priority>', `${PRIORITIES.join(', ')} (repeatable)`, collect)
    .option('--status <status>', `${BACKLOG_STATUSES.join(', ')} (repeatable)`, collect)
    .option('--ready', 'only Ready for work tasks')
    .option('--no-ready', 'only tasks not Ready for work')
    .option('--blocked', 'only blocked tasks')
    .option('--no-blocked', 'only tasks not blocked')
    .option('--needs-attention', 'only tasks with an anomaly')
    .addOption(
      new Option(
        '--sort <order>',
        'priority (backlog order), newest or oldest (creation date), recently-updated or least-recently-updated',
      )
        .choices(BACKLOG_SORTS)
        .default('priority'),
    )
    .addHelpText(
      'after',
      `
Values of one filter combine with "or" (--priority high,critical, or repeated), filters with
"and". Without a filter, every open task of every followed repository. Ties of a date sort are
in backlog order.`,
    )
    .action(async (options: JsonOption & TaskFilterOptions & { readonly sort: BacklogSort }) => {
      const svc = await getServices();
      const filters = await taskFilters(options, {
        followed: await followed(svc),
        forgeProvider: svc.forgeProvider,
      });
      const result = await svc.taskReads.listBacklog(filters, options.sort);
      const output: BacklogOutput = { items: result.items, warnings: result.warnings };
      emit(options, output, formatItems(result.items), result.warnings);
    });
  exclusiveNegation(backlogCommand, 'ready');
  exclusiveNegation(backlogCommand, 'blocked');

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

  command(
    program,
    'reviews',
    'list the open pull/merge requests waiting for your approval: not drafts, not yours, not approved by you',
  )
    .option('--hide-approved', 'leave out the ones the forge says have the approvals to be merged')
    .addHelpText(
      'after',
      `
"approved" is what the forge says: on GitHub, a branch rule's required reviews are met (without
a rule, never); on GitLab, the approval rules are met (Premium, Ultimate), or at least one user
approved when no rule requires approvals (Free).`,
    )
    .action(async (options: JsonOption & { hideApproved?: boolean }) => {
      const svc = await getServices();
      const result = await svc.reviews.listPendingReviews({
        hideApproved: options.hideApproved === true,
      });
      const output: ReviewsOutput = { items: result.items, warnings: result.warnings };
      emit(options, output, formatReviews(result.items), result.warnings);
    });

  // --- Writes ---------------------------------------------------------------------------------

  interface CreateOptions extends JsonOption {
    readonly repo: string;
    readonly title: string;
    readonly type: string;
    readonly team?: string;
    readonly priority?: Priority;
    readonly storyPoints?: string;
    readonly description?: string;
    readonly descriptionFile?: string;
    readonly dod?: string[];
    readonly dodFile?: string;
    readonly activeSprint?: boolean;
    readonly assignee?: string;
  }

  command(program, 'create', 'create a task')
    .requiredOption('--repo <repo>', 'repository path or host/path')
    .requiredOption('--title <title>', 'title')
    .requiredOption('--type <key>', 'type key from the .kanbai.yaml')
    .option(
      '--team <key>',
      'team key from the .kanbai.yaml of a shared repository (default: your team when declared there)',
    )
    .addOption(new Option('--priority <priority>', 'priority (default normal)').choices(PRIORITIES))
    .option('--story-points <n>', 'estimate')
    .option('--assignee <login>', 'assign the new task to this user, @me for you')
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
    .option(
      '--active-sprint',
      'add the new task to the active sprint, as Not planned, without the Ready check',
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
      const target = resolveRepo(options.repo, await followed(svc));
      let assignee = options.assignee?.replace(/^@/, '');
      // `@me` is the current user of the repository's host, as with `gh` and `glab`.
      if (options.assignee?.toLowerCase() === '@me') {
        assignee = (await svc.forgeProvider(target.forge, target.host).getCurrentUser()).login;
      }
      const request = {
        repo: target,
        title: options.title,
        type: options.type,
        definitionOfDone,
        ...(options.priority === undefined ? {} : { priority: options.priority }),
        ...(description === undefined ? {} : { description }),
        ...(storyPoints === undefined ? {} : { storyPoints }),
        ...(options.team === undefined ? {} : { team: options.team }),
        ...(assignee === undefined ? {} : { assignee }),
      };
      if (options.activeSprint === true) {
        const added = await svc.sprints.createInActiveSprint(request);
        if (!added.ok) refuse(added);
        const output: SprintAddOutput = {
          sprint: added.sprint,
          team: added.team,
          milestoneCreated: added.milestoneCreated,
          task: added.task,
          warnings: added.warnings,
        };
        emit(
          options,
          output,
          `Created ${added.task.ref} · ${added.task.title} in ${sprintName(added.sprint, added.team)} (Not planned)\n${added.task.url}\n`,
          added.warnings,
        );
        return;
      }
      const result = await svc.taskWrites.createTask(request);
      if (!result.ok) refuse(result);
      emitTask(
        options,
        result,
        `Created ${result.task.ref} · ${result.task.title}\n${result.task.url}\n`,
      );
    });

  command(program, 'start <ref>', 'move a task to In progress and assign it to you')
    .option('--take-over', 'take the task from the person assigned to it')
    .option('--keep-assignee', 'start it and leave it assigned to the person assigned to it')
    .action(
      async (
        input: string,
        options: JsonOption & { takeOver?: boolean; keepAssignee?: boolean },
      ) => {
        const takeOver = options.takeOver === true;
        const keepAssignee = options.keepAssignee === true;
        if (takeOver && keepAssignee) {
          throw new UsageError('usage', 'Give --take-over or --keep-assignee, not both.');
        }
        const svc = await getServices();
        const ref = resolveTaskRef(input, await followed(svc));
        const result = await svc.taskWorkflow.start(ref, { takeOver, keepAssignee });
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
      },
    );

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
      const result = await svc.taskWorkflow.comment(
        resolveTaskRef(input, await followed(svc)),
        body,
      );
      if (!result.ok) refuse(result);
      emitTask(options, result, `Commented on ${result.task.ref}.\n`);
    });

  command(
    program,
    'attach <ref> <file>',
    'upload a file to the forge and link it in the description (GitLab)',
  ).action(async (input: string, path: string, options: JsonOption) => {
    const file = await readUploadFile(path, runtime.cwd, '<file>');
    const svc = await getServices();
    const result = await svc.taskWrites.attachFile(
      resolveTaskRef(input, await followed(svc)),
      file,
    );
    if (!result.ok) refuse(result);
    const output: AttachOutput = {
      task: result.task,
      warnings: result.warnings,
      file: result.file,
    };
    emit(
      options,
      output,
      `Attached ${result.file.name} to ${result.task.ref}.\n${result.file.url}\n`,
      result.warnings,
    );
  });

  command(program, 'block <ref>', 'block a task, with the reason')
    .requiredOption('--reason <text>', 'why the task is blocked')
    .action(async (input: string, options: JsonOption & { reason: string }) => {
      const svc = await getServices();
      const ref = resolveTaskRef(input, await followed(svc));
      const result = await svc.taskWorkflow.block(ref, options.reason);
      if (!result.ok) refuse(result);
      emitTask(options, result, `Blocked ${result.task.ref}: ${options.reason.trim()}\n`);
    });

  command(program, 'unblock <ref>', 'unblock a task').action(
    async (input: string, options: JsonOption) => {
      const svc = await getServices();
      const result = await svc.taskWorkflow.unblock(resolveTaskRef(input, await followed(svc)));
      if (!result.ok) refuse(result);
      emitTask(options, result, `Unblocked ${result.task.ref}.\n`);
    },
  );

  command(program, 'pause <ref>', 'pause the time tracking of a task in progress').action(
    async (input: string, options: JsonOption) => {
      const svc = await getServices();
      const result = await svc.taskWorkflow.pause(resolveTaskRef(input, await followed(svc)));
      if (!result.ok) refuse(result);
      emitTask(options, result, `Paused ${result.task.ref}: its time is no longer tracked.\n`);
    },
  );

  command(program, 'resume <ref>', 'resume the time tracking of a paused task').action(
    async (input: string, options: JsonOption) => {
      const svc = await getServices();
      const result = await svc.taskWorkflow.resume(resolveTaskRef(input, await followed(svc)));
      if (!result.ok) refuse(result);
      emitTask(options, result, `Resumed ${result.task.ref}: its time is tracked again.\n`);
    },
  );

  command(program, 'approve <ref>', 'approve a task with your 👍, or withdraw it')
    .option('--withdraw', 'remove your 👍 instead')
    .action(async (input: string, options: JsonOption & { withdraw?: boolean }) => {
      const svc = await getServices();
      const ref = resolveTaskRef(input, await followed(svc));
      const result =
        options.withdraw === true
          ? await svc.taskWorkflow.withdrawApproval(ref)
          : await svc.taskWorkflow.approve(ref);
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

  interface EditOptions extends JsonOption {
    readonly title?: string;
    readonly description?: string;
    readonly descriptionFile?: string;
    readonly dod?: string[];
    readonly dodFile?: string;
    readonly type?: string;
    readonly team?: string;
    readonly priority?: Priority;
    /** False with `--no-story-points`. */
    readonly storyPoints?: string | false;
  }

  const editCommand = command(
    program,
    'edit <ref>',
    'change the title, description, Definition of Done, type, team, priority or estimate of a task',
  )
    .option('--title <title>', 'new title')
    .option('--description <markdown>', 'new description')
    .addOption(
      new Option('--description-file <path>', 'new description, from a file').conflicts(
        'description',
      ),
    )
    .option(
      '--dod <criterion>',
      'Definition of Done criterion (repeatable): replaces every criterion',
      append,
    )
    .addOption(
      new Option(
        '--dod-file <path>',
        'Definition of Done: one criterion per line, or a Markdown checklist',
      ).conflicts('dod'),
    )
    .option('--type <key>', 'type key from the .kanbai.yaml')
    .option('--team <key>', 'team key from the .kanbai.yaml of a shared repository')
    .addOption(new Option('--priority <priority>', 'priority').choices(PRIORITIES))
    .option('--story-points <n>', 'estimate')
    .option('--no-story-points', 'remove the estimate')
    .action(async (input: string, options: EditOptions) => {
      const definitionOfDone =
        options.dodFile !== undefined
          ? parseDodFile(await readTextFile(options.dodFile, runtime.cwd, '--dod-file'))
          : options.dod;
      const description =
        options.descriptionFile !== undefined
          ? await readTextFile(options.descriptionFile, runtime.cwd, '--description-file')
          : options.description;
      const content = {
        ...(options.title === undefined ? {} : { title: options.title }),
        ...(description === undefined ? {} : { description }),
        ...(definitionOfDone === undefined ? {} : { definitionOfDone }),
      };
      const storyPoints =
        options.storyPoints === undefined
          ? undefined
          : options.storyPoints === false
            ? null
            : parseNumber(options.storyPoints);
      const edit: TaskEdit = {
        ...(Object.keys(content).length === 0 ? {} : { content }),
        ...(options.type === undefined ? {} : { type: options.type }),
        ...(options.team === undefined ? {} : { team: options.team }),
        ...(options.priority === undefined ? {} : { priority: options.priority }),
        ...(storyPoints === undefined ? {} : { storyPoints }),
      };
      if (Object.keys(edit).length === 0) {
        throw new UsageError(
          'usage',
          'Nothing to change: give --title, --description, --dod, --type, --team, --priority or --story-points.',
        );
      }

      const svc = await getServices();
      const ref = resolveTaskRef(input, await followed(svc));
      // One forge write per part: a refusal stops there, and names the parts already written.
      const result = await svc.taskWrites.editTask(ref, edit);
      if (!result.ok) refuse(result);
      emitTask(
        options,
        result,
        `Updated ${result.task.ref}: ${result.changed.join(', ')}.
`,
      );
    });
  exclusiveNegation(editCommand, 'story-points');

  command(program, 'todo <ref>', 'move a task back to To do').action(
    async (input: string, options: JsonOption) => {
      const svc = await getServices();
      const result = await svc.taskWorkflow.moveToTodo(resolveTaskRef(input, await followed(svc)));
      if (!result.ok) refuse(result);
      emitTask(options, result, `Moved ${result.task.ref} to To do.\n`);
    },
  );

  command(
    program,
    'done <ref>',
    'mark a task Done by closing its issue, for a task finished without a pull request',
  ).action(async (input: string, options: JsonOption) => {
    const svc = await getServices();
    const result = await svc.taskWorkflow.markDone(resolveTaskRef(input, await followed(svc)));
    if (!result.ok) refuse(result);
    emitTask(options, result, `Marked ${result.task.ref} Done.\n`);
  });

  command(program, 'reopen <ref>', 'reopen a Done or Abandoned task').action(
    async (input: string, options: JsonOption) => {
      const svc = await getServices();
      const result = await svc.taskWorkflow.reopen(resolveTaskRef(input, await followed(svc)));
      if (!result.ok) refuse(result);
      emitTask(
        options,
        result,
        `Reopened ${result.task.ref} (${statusDisplayName(result.task.status)}).\n`,
      );
    },
  );

  command(program, 'abandon <ref>', 'abandon a task, with the reason: its issue is closed')
    .requiredOption('--reason <text>', 'why the task is abandoned')
    .action(async (input: string, options: JsonOption & { reason: string }) => {
      const svc = await getServices();
      const ref = resolveTaskRef(input, await followed(svc));
      const result = await svc.taskWorkflow.abandon(ref, options.reason);
      if (!result.ok) refuse(result);
      emitTask(options, result, `Abandoned ${result.task.ref}: ${options.reason.trim()}\n`);
    });

  command(
    program,
    'assign <ref> [login]',
    'assign a task to a user, to you with --me, or to nobody with --none',
  )
    .option('--me', 'assign it to you')
    .option('--none', 'remove every assignee')
    .action(
      async (
        input: string,
        login: string | undefined,
        options: JsonOption & { me?: boolean; none?: boolean },
      ) => {
        const given = [login !== undefined, options.me === true, options.none === true];
        if (given.filter(Boolean).length !== 1) {
          throw new UsageError('usage', 'Give exactly one of <login>, --me or --none.');
        }
        const svc = await getServices();
        const ref = resolveTaskRef(input, await followed(svc));
        const result =
          options.me === true
            ? await svc.taskWorkflow.assignMe(ref)
            : await svc.taskWorkflow.assign(
                ref,
                login === undefined ? null : login.replace(/^@/, ''),
              );
        if (!result.ok) refuse(result);
        const { task } = result;
        emitTask(
          options,
          result,
          task.assignee === null
            ? `Unassigned ${task.ref}.\n`
            : `Assigned ${task.ref} to @${task.assignee.login}.\n`,
        );
      },
    );

  // --- Sprints --------------------------------------------------------------------------------

  registerSprintCommands(program, { runtime, getServices, followed, emit, command });

  // --- Web UI ---------------------------------------------------------------------------------

  command(program, 'serve', 'start the web UI on 127.0.0.1 and open it in the browser')
    .option('--port <port>', 'port, 0 for any free one', parsePort, DEFAULT_PORT)
    .option('--no-open', 'do not open the browser')
    .action(async (options: JsonOption & { port: number; open: boolean }) => {
      const services = await (
        runtime.serverServices ?? (() => createServicesFromEnv(runtime.env))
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

/** Repeatable option, values kept as given (a criterion may contain commas). */
function append(value: string, previous: string[] | undefined): string[] {
  return [...(previous ?? []), value];
}

/** A plain decimal number (`3`, `0.5`, `-1`): `Number` alone would take `Infinity` or `0x10`. */
function parseNumber(text: string): number {
  if (!/^-?\d+(?:\.\d+)?$/.test(text.trim())) {
    throw new UsageError('usage', `--story-points must be a number, not "${text}".`);
  }
  return Number(text);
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
