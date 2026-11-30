import type { KanbaiServices } from '@kanbai/core';
import { createServices, type ForgeMode, type Services } from '@kanbai/forges';
import { UsageError } from './errors.js';

/**
 * What the commands use: the services of `@kanbai/core`, called directly. No server runs, so
 * the CLI works for users who never open the web UI.
 */
export type CliServices = KanbaiServices;

/**
 * The services of one CLI run, `kanbai serve` included. `KANBAI_FORGE=fake` uses the in-memory
 * fake forge loaded from `KANBAI_FAKE_SEED` (writes last as long as the command, or the server);
 * otherwise the real forges, with tokens from `KANBAI_TOKEN_<HOST>` or `gh` / `glab`.
 * `KANBAI_CONFIG` points at the configuration.
 */
export async function createServicesFromEnv(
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
