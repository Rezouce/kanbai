/*
 * Development server, started by `pnpm dev` at the root next to the Vite dev server of the web
 * app, which proxies `/api` here. Runs from the TypeScript sources (tsx, `@kanbai/source`).
 *
 * Defaults: `KANBAI_FORGE=fake` with the basic seed of `@kanbai/core`, and, unless
 * `KANBAI_CONFIG` is set, an in-memory configuration that follows every repository of the seed.
 * Nothing reaches the network and the user's own configuration file is left alone.
 */
import { fileURLToPath } from 'node:url';
import {
  createFakeForge,
  loadFakeForgeSeed,
  type UserConfig,
  type UserConfigStore,
} from '@kanbai/core';
import { createServices, startServer, type ForgeMode } from '../src/index.js';

/** Port the Vite dev server proxies `/api` to (`packages/web/vite.config.ts`). */
const DEV_PORT = 4242;
const BASIC_SEED = fileURLToPath(
  new URL('../../core/test/fixtures/basic-seed.json', import.meta.url),
);

const forge: ForgeMode = process.env.KANBAI_FORGE === 'real' ? 'real' : 'fake';
const seedFile = process.env.KANBAI_FAKE_SEED?.trim() || BASIC_SEED;
const configFile = process.env.KANBAI_CONFIG?.trim();

const services = await createServices({
  forge,
  seedFile,
  ...(configFile || forge === 'real' ? {} : { config: await seedConfig(seedFile) }),
});
const server = await startServer({ services, port: DEV_PORT });
console.log(`KanbAI dev API on ${server.url} (forge: ${forge}, seed: ${seedFile})`);

/** An in-memory configuration following every repository of the seed. */
async function seedConfig(file: string): Promise<UserConfigStore> {
  const seed = await loadFakeForgeSeed(file);
  // The fake forge gives the seed's defaults (forge kind, host) when the seed leaves them out.
  const { forge: seedForge, host } = createFakeForge(seed);
  let config: UserConfig = {
    version: 1,
    repos: (seed.repos ?? []).map((repo) => ({ forge: seedForge, host, path: repo.path })),
  };
  return {
    read: () => Promise.resolve(config),
    write: (next) => {
      config = next;
      return Promise.resolve();
    },
  };
}
