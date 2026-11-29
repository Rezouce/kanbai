import {
  createFakeForge,
  createFileUserConfigStore,
  createRepositoryService,
  createSprintService,
  createTaskReadService,
  createTaskWorkflowService,
  createTaskWriteService,
  loadFakeForgeSeed,
  resolveUserConfigPath,
  type FakeForge,
  type FakeForgeSeed,
  type ForgeKind,
  type ForgeProvider,
  type RepositoryService,
  type SprintService,
  type TaskReadService,
  type TaskWorkflowService,
  type TaskWriteService,
  type UserConfigStore,
} from '@kanbai/core';
import {
  createForgeProvider,
  createTokenProvider,
  normalizeHost,
  type FetchLike,
  type TokenProvider,
} from '@kanbai/forges';

/** `real` talks to GitHub and GitLab with the user's tokens; `fake` to in-memory forges. */
export type ForgeMode = 'real' | 'fake';

/** Everything the routes use. Built once per server by `createServices`. */
export interface Services {
  readonly mode: ForgeMode;
  /** The followed repositories. */
  readonly config: UserConfigStore;
  /** The forge client of a host. */
  readonly forgeProvider: ForgeProvider;
  readonly repositories: RepositoryService;
  /** Backlog and task details, cached per repository. */
  readonly taskReads: TaskReadService;
  /** Task creation and content, type, priority and story points changes. */
  readonly taskWrites: TaskWriteService;
  /** Status, assignment, blocking, abandoning and comments. */
  readonly taskWorkflow: TaskWorkflowService;
  /** Sprint discovery, start, addition, closing, capacity and meeting report. */
  readonly sprints: SprintService;
  /**
   * Fake mode only, undefined in real mode: the fake forge of a host, for the test-only routes
   * under `/api/fake` (what other users do on the forge: 👍, comments).
   */
  readonly fakeForges?: (forge: ForgeKind, host: string) => FakeForge;
  /**
   * Clears every in-memory cache of forge reads, so the next reads go to the forge: the task
   * reads, the rules cache, the tokens, and in real mode the forge clients with their caches (milestone numbers,
   * user ids). In fake mode the fake forges are kept: they are the forge.
   */
  refresh(): void;
}

export interface CreateServicesOptions {
  readonly forge: ForgeMode;
  /**
   * Fake mode only: JSON seed of the fake forge (`FakeForgeSeed`). Default: env
   * `KANBAI_FAKE_SEED`. Without either, the fake forge starts empty.
   */
  readonly seedFile?: string;
  /** Fake mode only: the seed itself, instead of a file. Wins over `seedFile`. */
  readonly seed?: FakeForgeSeed;
  /** Default: the configuration file at `resolveUserConfigPath()` (`KANBAI_CONFIG` overrides it). */
  readonly config?: UserConfigStore;
  /** Default `process.env`. */
  readonly env?: Readonly<Record<string, string | undefined>>;
  /** Real mode only: the `fetch` of the forge clients. Default: the global `fetch`. */
  readonly fetch?: FetchLike;
  /** Real mode only. Default: `createTokenProvider({ env })`. */
  readonly tokenProvider?: TokenProvider;
}

/**
 * Composition root of the server. In real mode, forge clients come from `@kanbai/forges`, with
 * tokens from `KANBAI_TOKEN_<HOST>` or `gh` / `glab`. In fake mode, one fake forge is loaded from
 * the seed and serves the seed's host; any other host gets an empty fake forge, so following a
 * repository there is refused as not found instead of reaching the network.
 */
export async function createServices(options: CreateServicesOptions): Promise<Services> {
  const env = options.env ?? process.env;
  const config = options.config ?? createFileUserConfigStore(resolveUserConfigPath({ env }));

  let forgeProvider: ForgeProvider;
  let fakeForges: ((forge: ForgeKind, host: string) => FakeForge) | undefined;
  let resetClients = (): void => undefined;
  if (options.forge === 'fake') {
    const seedFile = options.seedFile ?? (env.KANBAI_FAKE_SEED?.trim() || undefined);
    const seed = options.seed ?? (seedFile === undefined ? {} : await loadFakeForgeSeed(seedFile));
    fakeForges = createFakeForgeProvider(seed);
    forgeProvider = fakeForges;
  } else {
    const tokenProvider = options.tokenProvider ?? createTokenProvider({ env });
    const fetch = options.fetch === undefined ? {} : { fetch: options.fetch };
    let clients = createForgeProvider({ tokenProvider, ...fetch });
    forgeProvider = (forge, host) => clients(forge, host);
    resetClients = () => {
      // A user who logged in again while the server runs gets the new token.
      tokenProvider.clearCache();
      clients = createForgeProvider({ tokenProvider, ...fetch });
    };
  }

  const repositories = createRepositoryService({ config, forgeProvider });
  const taskReads = createTaskReadService({ config, forgeProvider, repositories });
  const taskAccess = { config, repositories, forgeProvider, taskReads };
  const sprints = createSprintService(taskAccess);
  return {
    mode: options.forge,
    config,
    forgeProvider,
    repositories,
    taskReads,
    taskWrites: createTaskWriteService(taskAccess),
    taskWorkflow: createTaskWorkflowService(taskAccess),
    sprints,
    ...(fakeForges === undefined ? {} : { fakeForges }),
    refresh() {
      // Clears the rules cache of `repositories` too.
      taskReads.refreshAll();
      resetClients();
    },
  };
}

/** One fake forge for the seed's host, an empty one for every other host. */
function createFakeForgeProvider(
  seed: FakeForgeSeed,
): (forge: ForgeKind, host: string) => FakeForge {
  const seeded = createFakeForge(seed);
  const seededHost = normalizeHost(seeded.host);
  const others = new Map<string, FakeForge>();
  return (forge: ForgeKind, rawHost: string) => {
    const host = normalizeHost(rawHost);
    if (forge === seeded.forge && host === seededHost) {
      return seeded;
    }
    const key = `${forge} ${host}`;
    let other = others.get(key);
    if (other === undefined) {
      other = createFakeForge({ forge, host });
      others.set(key, other);
    }
    return other;
  };
}
