import { invalidHostMessage, isForgeHost, type ForgeKind } from '@kanbai/core';

/** API base URLs of a forge host. */
export interface ForgeEndpoints {
  /** REST API base, without a trailing slash. */
  restBaseUrl: string;
  /** GraphQL endpoint. GitHub only. */
  graphqlUrl?: string;
}

/**
 * Normalizes a host as typed by a user or read from a URL: trimmed, lower-cased, without a
 * trailing slash. A port is kept (`gitlab.example.com:8443`).
 */
export function normalizeHost(host: string): string {
  return host.trim().toLowerCase().replace(/\/+$/, '');
}

/** Resolves the API base URLs for a forge host, public or self-hosted. */
export function resolveHost(forge: ForgeKind, host: string): ForgeEndpoints {
  const normalized = normalizeHost(host);
  if (normalized === '') {
    throw new Error('The forge host is empty.');
  }
  // A host with user info or a path would send the token to another origin.
  if (!isForgeHost(normalized)) {
    throw new Error(invalidHostMessage(normalized));
  }
  if (forge === 'gitlab') {
    return { restBaseUrl: `https://${normalized}/api/v4` };
  }
  if (normalized === 'github.com') {
    return {
      restBaseUrl: 'https://api.github.com',
      graphqlUrl: 'https://api.github.com/graphql',
    };
  }
  // GitHub Enterprise Server.
  return {
    restBaseUrl: `https://${normalized}/api/v3`,
    graphqlUrl: `https://${normalized}/api/graphql`,
  };
}

/**
 * Detects the forge kind of the two public hosts. Returns `null` for any other host: the caller
 * must ask for the forge kind explicitly.
 */
export function detectForge(host: string): ForgeKind | null {
  switch (normalizeHost(host)) {
    case 'github.com':
      return 'github';
    case 'gitlab.com':
      return 'gitlab';
    default:
      return null;
  }
}
