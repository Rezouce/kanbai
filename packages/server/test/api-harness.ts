import {
  formatIssueBody,
  type FakeForgeSeed,
  type UserConfig,
  type UserConfigStore,
} from '@kanbai/core';
import { createApp } from '../src/app.js';
import type { ErrorBody } from '../src/errors.js';
import { createServices, type Services } from '../src/services.js';

/** Base URL and origin the app accepts. */
export const BASE = 'http://127.0.0.1:4242';
export const ORIGIN = BASE;

export const HOST = 'gitlab.example.com';
/** A nested GitLab group: the task URLs must keep it intact. */
export const REPO_PATH = 'group/sub/web';
export const REPO = { forge: 'gitlab', host: HOST, path: REPO_PATH } as const;
/** URL prefix of the tasks of `REPO`. */
export const TASKS = `/api/tasks/${HOST}/${REPO_PATH}`;

export const RULES_YAML = `version: 1
types:
  bugfix: { approvals: 0, storyPoints: optional }
  feature-development: { approvals: 1, storyPoints: required }
`;

export const body = (criteria: readonly string[] = ['It works']) =>
  formatIssueBody({ description: 'Some context.', definitionOfDone: criteria });

/** One GitLab host, with a followable repository, one without rules, and a few issues. */
export const SEED: FakeForgeSeed = {
  forge: 'gitlab',
  host: HOST,
  currentUser: { login: 'me', name: 'Me', avatarUrl: 'https://example.com/me.png' },
  repos: [
    {
      path: REPO_PATH,
      files: { '.kanbai.yaml': RULES_YAML },
      milestones: [{ title: 'Sprint 4' }],
      issues: [
        {
          number: 1,
          title: 'Fix the login',
          body: body(),
          labels: ['type:bugfix', 'priority:high'],
          createdAt: '2026-11-01T09:00:00Z',
        },
        {
          number: 2,
          title: 'Add the export',
          body: body(),
          labels: ['type:feature-development', 'sp:3'],
          assignees: ['alice'],
          milestone: 'Sprint 4',
          createdAt: '2026-11-02T09:00:00Z',
        },
        {
          number: 3,
          title: 'Untyped',
          body: 'No template.',
          labels: ['blocked'],
          createdAt: '2026-11-03T09:00:00Z',
        },
      ],
    },
    { path: 'group/no-rules' },
  ],
};

export function memoryConfig(repos: UserConfig['repos'] = []): UserConfigStore {
  let config: UserConfig = { version: 1, repos };
  return {
    read: () => Promise.resolve(config),
    write: (next) => {
      config = next;
      return Promise.resolve();
    },
  };
}

export interface TestApi {
  readonly services: Services;
  readonly app: ReturnType<typeof createApp>;
  readonly logs: string[];
  /** A request with the JSON body, and the origin the app requires for writes. */
  send(method: string, path: string, json?: unknown): Promise<Response>;
  get(path: string): Promise<Response>;
}

/** The app on the fake forge of `SEED`. `followed`: `REPO` is in the configuration. */
export async function testApi(
  options: { followed?: boolean; seed?: FakeForgeSeed } = {},
): Promise<TestApi> {
  const config = memoryConfig(options.followed === false ? [] : [REPO]);
  const services = await createServices({
    forge: 'fake',
    seed: options.seed ?? SEED,
    config,
    env: {},
  });
  const logs: string[] = [];
  const app = createApp({ services, log: (message) => logs.push(message) });
  return {
    services,
    app,
    logs,
    send: (method, path, json) =>
      Promise.resolve(
        app.request(`${BASE}${path}`, {
          method,
          headers: { origin: ORIGIN, 'content-type': 'application/json' },
          ...(json === undefined ? {} : { body: JSON.stringify(json) }),
        }),
      ),
    get: (path) => Promise.resolve(app.request(`${BASE}${path}`)),
  };
}

export async function errorOf(response: Response): Promise<ErrorBody['error']> {
  return ((await response.json()) as ErrorBody).error;
}

/** Body of a successful response, typed loosely for assertions. */
export async function jsonOf<T = Record<string, unknown>>(response: Response): Promise<T> {
  return (await response.json()) as T;
}
