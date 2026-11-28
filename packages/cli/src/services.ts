import {
  createTaskReadService,
  createTaskWorkflowService,
  createTaskWriteService,
  type ForgeProvider,
  type RepositoryService,
  type TaskReadService,
  type TaskWorkflowService,
  type TaskWriteService,
  type UserConfigStore,
} from '@kanbai/core';
import { createServices, type ForgeMode, type Services } from '@kanbai/server';
import { UsageError } from './errors.js';

/** What the commands use. */
export interface CliServices {
  readonly config: UserConfigStore;
  readonly repositories: RepositoryService;
  readonly taskReads: TaskReadService;
  readonly taskWrites: TaskWriteService;
  readonly workflow: TaskWorkflowService;
}

export interface CliServicesBase {
  readonly config: UserConfigStore;
  readonly forgeProvider: ForgeProvider;
  readonly repositories: RepositoryService;
}

/** Adds the task services of `@kanbai/core` to the configuration, forges and repositories. */
export function createCliServices(base: CliServicesBase): CliServices {
  const { config, forgeProvider, repositories } = base;
  const taskReads = createTaskReadService({ config, forgeProvider, repositories });
  const access = { config, forgeProvider, repositories, taskReads };
  return {
    config,
    repositories,
    taskReads,
    taskWrites: createTaskWriteService(access),
    workflow: createTaskWorkflowService(access),
  };
}

/**
 * The services of one CLI run. `KANBAI_FORGE=fake` uses the in-memory fake forge loaded from
 * `KANBAI_FAKE_SEED` (writes last as long as the command); otherwise the real forges, with
 * tokens from `KANBAI_TOKEN_<HOST>` or `gh` / `glab`. `KANBAI_CONFIG` points at the configuration.
 */
export async function createServicesFromEnv(
  env: Readonly<Record<string, string | undefined>>,
): Promise<CliServices> {
  return createCliServices(await createServerServicesFromEnv(env));
}

/**
 * The services of `kanbai serve`, from the same environment variables as the other commands. A
 * fake forge lasts as long as the server.
 */
export async function createServerServicesFromEnv(
  env: Readonly<Record<string, string | undefined>>,
): Promise<Services> {
  const forge = forgeMode(env);
  try {
    return await createServices({ forge, env });
  } catch (error) {
    if (forge !== 'fake') throw error;
    // In fake mode, only the seed is read up front: a missing file, bad JSON or an invalid seed.
    const message = error instanceof Error ? error.message : String(error);
    throw new UsageError('invalid-fake-seed', message, {
      file: env.KANBAI_FAKE_SEED ?? null,
    });
  }
}

function forgeMode(env: Readonly<Record<string, string | undefined>>): ForgeMode {
  const value = env.KANBAI_FORGE?.trim().toLowerCase() ?? '';
  if (value === '' || value === 'real') return 'real';
  if (value === 'fake') return 'fake';
  throw new UsageError(
    'invalid-forge-mode',
    `KANBAI_FORGE must be "fake" or "real", not "${env.KANBAI_FORGE ?? ''}".`,
  );
}
