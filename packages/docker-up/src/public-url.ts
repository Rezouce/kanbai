import { isIPv4 } from 'node:net';
import type { NetworkInterfaceInfo } from 'node:os';

export interface AddressSources {
  readonly env: Readonly<Record<string, string | undefined>>;
  readonly platform: NodeJS.Platform;
  readonly networkInterfaces: () => NodeJS.Dict<NetworkInterfaceInfo[]>;
  /** The IPv4 address Windows reaches its default gateway with, null when PowerShell gives none. */
  readonly windowsLanAddress: () => Promise<string | null>;
}

/** Bridges, tunnels and VPNs of Docker, VMs and overlays: the team does not reach them. */
const VIRTUAL_INTERFACE =
  /^(?:docker|br-|veth|virbr|vboxnet|vmnet|bridge|cni|flannel|cali|weave|tun|tap|utun|wg|tailscale|zt)/i;

/**
 * The origin the team opens the room at: `POKER_PUBLIC_URL` when set, else the LAN address of
 * this machine with the poker port. Docker Desktop on Windows and WSL publishes ports on Windows,
 * so there the address comes from Windows. Refuses rather than guess between several addresses.
 */
export async function resolvePublicUrl(sources: AddressSources, port: number): Promise<string> {
  const explicit = sources.env.POKER_PUBLIC_URL?.trim();
  if (explicit) return validOrigin(explicit);

  const onWindows = sources.platform === 'win32' || Boolean(sources.env.WSL_DISTRO_NAME);
  const addresses = onWindows
    ? [await sources.windowsLanAddress()].filter(
        (address): address is string => address !== null && isIPv4(address),
      )
    : lanAddresses(sources.networkInterfaces());
  const [address] = addresses;
  if (address !== undefined && addresses.length === 1) return `http://${address}:${String(port)}`;

  const found =
    addresses.length === 0
      ? `No LAN address of this machine was found${onWindows ? ' through Windows PowerShell' : ''}.`
      : `This machine has several LAN addresses (${addresses.join(', ')}).`;
  throw new Error(
    `${found} Set POKER_PUBLIC_URL to the origin the team opens, ` +
      `e.g. POKER_PUBLIC_URL=http://${address ?? '192.168.1.20'}:${String(port)} ./docker-up.sh`,
  );
}

function lanAddresses(interfaces: NodeJS.Dict<NetworkInterfaceInfo[]>): string[] {
  const addresses = Object.entries(interfaces)
    .filter(([name]) => !VIRTUAL_INTERFACE.test(name))
    .flatMap(([, entries]) => entries ?? [])
    .filter((entry) => entry.family === 'IPv4' && !entry.internal)
    .map((entry) => entry.address)
    .filter((address) => !address.startsWith('169.254.'));
  return [...new Set(addresses)];
}

function validOrigin(raw: string): string {
  const url = parseUrl(raw);
  const originOnly =
    url !== null &&
    (url.protocol === 'http:' || url.protocol === 'https:') &&
    url.username === '' &&
    url.password === '' &&
    url.pathname === '/' &&
    url.search === '' &&
    url.hash === '';
  if (!originOnly) {
    throw new Error(
      `POKER_PUBLIC_URL must be an http:// or https:// origin, such as http://192.168.1.20:4343, got "${raw}".`,
    );
  }
  return url.origin;
}

/** `URL.parse` without it: the host's node may be older than 22. */
function parseUrl(raw: string): URL | null {
  try {
    return new URL(raw);
  } catch {
    return null;
  }
}

/** Parses a port variable (`POKER_PORT`, `KANBAI_PORT`) as compose and the servers take it. */
export function portFromEnv(
  env: Readonly<Record<string, string | undefined>>,
  name: string,
  fallback: number,
): number {
  const raw = env[name]?.trim() || String(fallback);
  const port = Number(raw);
  if (!/^\d+$/.test(raw) || port < 1 || port > 65535) {
    throw new Error(`${name} must be a port from 1 to 65535, got "${raw}".`);
  }
  return port;
}
