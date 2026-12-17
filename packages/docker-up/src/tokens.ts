import type { ForgeKind, UserConfig } from '@kanbai/core';
import { ForgeAuthError, tokenEnvVarName, type TokenProvider } from '@kanbai/forges';

export interface ForgeTokens {
  readonly variables: ReadonlyMap<string, string>;
  readonly warnings: readonly string[];
}

const FIRST_START_HOST = 'github.com';

export async function collectForgeTokens(
  config: UserConfig,
  provider: TokenProvider,
): Promise<ForgeTokens> {
  const targets = new Map<string, { forge: ForgeKind; host: string; followed: boolean }>([
    [
      tokenEnvVarName(FIRST_START_HOST),
      { forge: 'github', host: FIRST_START_HOST, followed: false },
    ],
  ]);
  for (const { forge, host } of config.repos) {
    const name = tokenEnvVarName(host);
    if (targets.get(name)?.followed !== true) targets.set(name, { forge, host, followed: true });
  }

  const variables = new Map<string, string>();
  const warnings: string[] = [];
  for (const [name, { forge, host, followed }] of targets) {
    try {
      variables.set(name, await provider.getToken(forge, host));
    } catch (error) {
      if (!(error instanceof ForgeAuthError)) throw error;
      if (followed) warnings.push(error.message);
    }
  }
  return { variables, warnings };
}
