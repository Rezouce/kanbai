import type { ForgeKind, UserConfig } from '@kanbai/core';
import { ForgeAuthError, tokenEnvVarName, type TokenProvider } from '@kanbai/forges';

export interface ForgeTokens {
  /** `KANBAI_TOKEN_<HOST>` → token, what the container's KanbAI reads first. Never print it. */
  readonly variables: ReadonlyMap<string, string>;
  /** Why a followed host has no token, one line each, without the token. */
  readonly warnings: readonly string[];
}

/**
 * The token of every forge host followed in `config`, and of github.com, which the first start
 * needs before any repository is followed. A host without a token is reported only when followed.
 */
export async function collectForgeTokens(
  config: UserConfig,
  provider: TokenProvider,
): Promise<ForgeTokens> {
  const targets = new Map<string, { forge: ForgeKind; host: string; followed: boolean }>([
    [tokenEnvVarName('github.com'), { forge: 'github', host: 'github.com', followed: false }],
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
