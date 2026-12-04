/**
 * A forge host as KanbAI accepts it: a DNS name or an IPv4 address (labels of letters, digits and
 * hyphens, separated by dots), or a bracketed IPv6 address, with an optional port
 * (`gitlab.example.com:8443`). Nothing else: no user info (`@`), path, query, fragment or space,
 * which would let a token reach another origin than the one the host names.
 */
const FORGE_HOST =
  /^(?:(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*|\[[0-9a-f:.]+\])(?::\d{1,5})?$/i;

/** Whether `host` is a plain host name with an optional port, as `FORGE_HOST` describes it. */
export function isForgeHost(host: string): boolean {
  if (!FORGE_HOST.test(host)) return false;
  const port = /:(\d+)$/.exec(host)?.[1];
  return port === undefined || (Number(port) >= 1 && Number(port) <= 65535);
}

/**
 * `host` as an error message may show it: anything up to the last `@` (user info, which may
 * carry a token) is replaced with `***`.
 */
export function redactHost(host: string): string {
  const at = host.lastIndexOf('@');
  return at === -1 ? host : `***${host.slice(at)}`;
}

/** Message of a refused host, for every layer that checks it. Never shows user info. */
export function invalidHostMessage(host: string): string {
  return `"${redactHost(host)}" is not a forge host: expected a host name with an optional port, such as gitlab.example.com or gitlab.example.com:8443.`;
}
