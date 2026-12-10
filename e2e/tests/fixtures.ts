import { spawn, type ChildProcess } from 'node:child_process';
import { writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { test as base, expect, type Page } from '@playwright/test';
import type { FakeForgeSeed, ForgeKind } from '@kanbai/core';
import { BACKLOG_SEED, HOST, REPO } from './seeds.js';

/** The CLI built by `pnpm build`, with the web app in `dist/web`. */
const BIN = fileURLToPath(new URL('../../packages/cli/dist/bin.js', import.meta.url));
const START_TIMEOUT_MS = 20_000;

/** A running `kanbai serve` on the fake forge of one test. */
export interface Kanbai {
  readonly url: string;
  /** Changes the labels of an issue of `REPO` as `user`, through the test-only fake route. */
  editLabels(
    issue: number,
    user: string,
    labels: { readonly add?: readonly string[]; readonly remove?: readonly string[] },
  ): Promise<void>;
}

/** A followed repository on another forge or host than the seed's. */
export interface FollowedRepo {
  readonly forge: ForgeKind;
  readonly host: string;
  readonly path: string;
}

interface Options {
  /** Seed of the fake forge. Default `BACKLOG_SEED`. */
  readonly seed: FakeForgeSeed;
  /** Repositories in the configuration file, on the seed's host. Default: `REPO`. */
  readonly followed: readonly string[];
  /**
   * More repositories in the configuration file, on other hosts: the fake forge of another host
   * is empty. Default: none.
   */
  readonly followedElsewhere: readonly FollowedRepo[];
  /** Forge kind of the followed repositories, on the seed's host. Default `github`. */
  readonly forge: ForgeKind;
}

export const test = base.extend<Options & { kanbai: Kanbai }>({
  seed: [BACKLOG_SEED, { option: true }],
  followed: [[REPO], { option: true }],
  followedElsewhere: [[], { option: true }],
  forge: ['github', { option: true }],

  kanbai: async ({ seed, followed, followedElsewhere, forge }, use, testInfo) => {
    const host = seed.host ?? HOST;
    const seedFile = testInfo.outputPath('seed.json');
    const configFile = testInfo.outputPath('config.json');
    await writeFile(seedFile, JSON.stringify(seed));
    await writeFile(
      configFile,
      JSON.stringify({
        version: 1,
        repos: [...followed.map((path) => ({ forge, host, path })), ...followedElsewhere],
      }),
    );

    const child = spawn(process.execPath, [BIN, 'serve', '--no-open', '--port', '0'], {
      env: {
        ...process.env,
        TZ: 'UTC',
        KANBAI_FORGE: 'fake',
        KANBAI_FAKE_SEED: seedFile,
        KANBAI_CONFIG: configFile,
      },
      stdio: ['ignore', 'pipe', 'pipe'],
      windowsHide: true,
    });
    const output: string[] = [];
    child.stderr?.on('data', (chunk: Buffer) => output.push(chunk.toString()));
    try {
      const url = await serverUrl(child, output);
      await use({
        url,
        async editLabels(issue, user, labels) {
          const response = await fetch(
            `${url}/api/fake/tasks/${host}/${REPO}/${String(issue)}/labels`,
            {
              method: 'POST',
              headers: { origin: url, 'content-type': 'application/json' },
              body: JSON.stringify({ user, ...labels }),
            },
          );
          expect(response.status, await response.text()).toBe(200);
        },
      });
    } finally {
      child.kill();
      if (testInfo.status !== testInfo.expectedStatus) {
        await testInfo.attach('kanbai serve output', { body: output.join('') });
      }
    }
  },

  baseURL: async ({ kanbai }, use) => {
    await use(kanbai.url);
  },
  timezoneId: 'UTC',
});

export { expect };

/** Resolves with the URL `kanbai serve` prints once it listens. */
function serverUrl(child: ChildProcess, output: string[]): Promise<string> {
  return new Promise((resolve, reject) => {
    const timer = setTimeout(() => {
      reject(new Error(`kanbai serve did not start:\n${output.join('')}`));
    }, START_TIMEOUT_MS);
    child.stdout?.on('data', (chunk: Buffer) => {
      const text = chunk.toString();
      output.push(text);
      const match = /http:\/\/127\.0\.0\.1:\d+/.exec(output.join(''));
      if (match !== null) {
        clearTimeout(timer);
        resolve(match[0]);
      }
    });
    child.once('exit', (code) => {
      clearTimeout(timer);
      reject(new Error(`kanbai serve exited with ${String(code)}:\n${output.join('')}`));
    });
  });
}

/** The backlog row of an issue of `REPO`. */
export function backlogRow(page: Page, issue: number) {
  return page.locator(`[data-testid="backlog-row"][data-ref="${REPO}#${String(issue)}"]`);
}

/** Opens the task screen of an issue of `REPO`. */
export async function openTask(page: Page, issue: number): Promise<void> {
  await page.goto(`/tasks/${REPO}${encodeURIComponent('#')}${String(issue)}`);
  await expect(page.getByTestId('task-title')).toBeVisible();
}
