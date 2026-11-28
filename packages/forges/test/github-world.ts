import { readFileSync } from 'node:fs';
import { createGitHubForge } from '../src/github/index.js';
import { fixtureFetch, interactionsOf, type Interaction } from './fixture-fetch.js';

/** The recorded GitHub responses for the forge contract world. */
export const githubWorld: readonly Interaction[] = interactionsOf(
  JSON.parse(
    readFileSync(new URL('./fixtures/github/contract-world.json', import.meta.url), 'utf8'),
  ),
);

export const TEST_TOKEN = 'ghp_test-token-never-in-messages';

/**
 * A github.com client served by the contract world, with `extra` interactions tried first. Returns
 * the requests it sent too.
 */
export function githubForgeWith(extra: readonly Interaction[] = []) {
  const mock = fixtureFetch([...extra, ...githubWorld]);
  const client = createGitHubForge({ host: 'github.com', token: TEST_TOKEN, fetch: mock.fetch });
  return { client, requests: mock.requests };
}
