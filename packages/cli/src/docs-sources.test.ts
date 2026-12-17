import { readFile, readdir } from 'node:fs/promises';
import { emptyUserConfig } from '@kanbai/core';
import { createServices } from '@kanbai/forges';
import { createApp } from '@kanbai/server';
import { beforeAll, describe, expect, it } from 'vitest';

/*
 * The environment variables the CLI, the KanbAI server and the poker room read, and the routes of
 * the KanbAI API, against the docs that list them.
 */

const ROOT = new URL('../../../', import.meta.url);

/** Where the CLI, the server and the poker room read the environment, their dev servers included. */
const ENV_SOURCES = [
  'packages/cli/src',
  'packages/core/src',
  'packages/forges/src',
  'packages/server/src',
  'packages/server/dev',
  'packages/poker-server/src',
  'packages/poker-server/dev',
  'packages/web/vite.config.ts',
  'packages/poker-web/vite.config.ts',
];

/** Reads whose name is computed, by file, and the name the docs give it. */
const COMPUTED_NAMES: Readonly<Record<string, string>> = {
  'packages/forges/src/auth/token.ts': 'KANBAI_TOKEN_<HOST>',
  // `portFromEnv(name)`: its callers name the variable, read below.
  'packages/poker-server/src/server.ts': '',
};

const NAME = '([A-Z][A-Z0-9_]*)';
const LITERAL_READS = [
  // `process.env.NAME`, `env.NAME` (an environment passed in, such as the CLI runtime's).
  new RegExp(`\\benv\\??\\.${NAME}\\b`, 'g'),
  // `process.env['NAME']`, `env["NAME"]`.
  new RegExp(`\\benv\\??\\.?\\[\\s*['"\`]${NAME}['"\`]\\s*\\]`, 'g'),
  // `portFromEnv('NAME', 4343)`, `portFromEnv(env, 'NAME', 4242)`.
  new RegExp(`\\bportFromEnv\\(\\s*(?:\\w+\\s*,\\s*)?['"]${NAME}['"]`, 'g'),
];
const COMPUTED_READ = /\benv\??\.?\[\s*(?!['"`])/;

async function sourceFiles(path: string): Promise<string[]> {
  if (/\.[cm]?[jt]s$/.test(path)) return [path];
  const entries = await readdir(new URL(path, ROOT), { recursive: true });
  return entries
    .filter((entry) => /\.[cm]?ts$/.test(entry) && !/\.(test|d)\.[cm]?ts$/.test(entry))
    .map((entry) => `${path}/${entry.split('\\').join('/')}`);
}

const read = (path: string) => readFile(new URL(path, ROOT), 'utf8');

/** `\`METHOD /api/…\`` in a heading or in the first cell of a table row of docs/api.md. */
function documentedRoutes(markdown: string): Set<string> {
  const routes = new Set<string>();
  for (const line of markdown.split('\n')) {
    const declared = /^#{2,4} /.test(line)
      ? line
      : /^\| *`[A-Z]+ \//.test(line)
        ? line.split('|')[1]
        : '';
    for (const match of (declared ?? '').matchAll(
      /`(GET|POST|PUT|PATCH|DELETE) (\/api\/[^`\s?]*)`/g,
    )) {
      routes.add(`${match[1] ?? ''} ${match[2] ?? ''}`);
    }
  }
  return routes;
}

describe('environment variables', () => {
  let files: string[];
  let docs: string;

  beforeAll(async () => {
    files = (await Promise.all(ENV_SOURCES.map(sourceFiles))).flat();
    docs = (await read('docs/cli.md')) + (await read('docs/architecture.md'));
  });

  it('reads every name it can, and names each computed read', async () => {
    const unknown: string[] = [];
    for (const file of files) {
      const text = await read(file);
      if (COMPUTED_READ.test(text) && !(file in COMPUTED_NAMES)) unknown.push(file);
    }
    expect(files.length).toBeGreaterThan(50);
    expect(
      unknown,
      'a computed environment read: add its documented name to COMPUTED_NAMES',
    ).toEqual([]);
  });

  it('documents every variable in docs/cli.md or docs/architecture.md', async () => {
    const names = new Map<string, string>();
    for (const file of files) {
      const text = await read(file);
      for (const pattern of LITERAL_READS) {
        for (const match of text.matchAll(pattern)) names.set(match[1] ?? '', file);
      }
      const computed = COMPUTED_NAMES[file];
      if (computed !== undefined && computed !== '') names.set(computed, file);
    }
    expect([...names.keys()]).toEqual(
      expect.arrayContaining(['KANBAI_CONFIG', 'KANBAI_POKER_URL', 'POKER_HOST_KEY', 'POKER_PORT']),
    );
    const missing = [...names]
      .filter(([name]) => !docs.includes(name))
      .map(([name, file]) => `${name} (${file})`);
    expect(missing).toEqual([]);
  });
});

describe('docs/api.md', () => {
  let routes: Set<string>;
  let documented: Set<string>;

  beforeAll(async () => {
    const app = createApp({
      services: await createServices({
        forge: 'fake',
        env: {},
        config: { read: () => Promise.resolve(emptyUserConfig()), write: () => Promise.resolve() },
      }),
      poker: { url: 'http://127.0.0.1:4343', key: 'k'.repeat(32) },
    });
    routes = new Set(
      app.routes
        .filter((route) => route.method !== 'ALL' && route.path.startsWith('/api/'))
        // `/api/fake/…`: test-only routes of the fake forge, in docs/architecture.md.
        .filter((route) => !route.path.startsWith('/api/fake/'))
        // `:path{.+}` is `:path` in the docs.
        .map((route) => `${route.method} ${route.path.replace(/\{[^}]*\}/g, '')}`),
    );
    documented = documentedRoutes(await read('docs/api.md'));
  });

  it('documents every route of the API', () => {
    expect(routes.size).toBeGreaterThan(40);
    expect([...routes].filter((route) => !documented.has(route))).toEqual([]);
  });

  it('documents no route the API does not have', () => {
    expect([...documented].filter((route) => !routes.has(route))).toEqual([]);
  });

  it('mentions the test-only fake forge routes in docs/architecture.md', async () => {
    expect(await read('docs/architecture.md')).toContain('`/api/fake`');
  });
});
