import { GITHUB_API_VERSION } from '@kanbai/forges';
import { z } from 'zod';

/** The repository whose GitHub releases publish `kanbai`. */
const RELEASES_REPO = 'Rezouce/kanbai';

/** The longest `kanbai serve` waits for GitHub before giving up on the check. */
const UPDATE_CHECK_TIMEOUT_MS = 3000;

/** A release newer than the running `kanbai`. */
export interface UpdateAvailable {
  readonly current: string;
  readonly latest: string;
  /** The package attached to the release, or the release page when it has none. */
  readonly url: string;
  /** Whether `url` is the package, which `npm install --global <url>` installs. */
  readonly tarball: boolean;
}

/** The fields read from `GET /repos/{owner}/{repo}/releases/latest`. */
const latestReleaseSchema = z.object({
  tag_name: z.string(),
  assets: z.array(z.object({ name: z.string() })),
});

/**
 * Asks GitHub for the latest release of `kanbai` (drafts and pre-releases are never "latest")
 * and returns it when it is newer than `current`. Never throws: no network, a timeout, a rate
 * limit, no release yet or an unreadable answer all give `null`, since the check must never get
 * in the way of the server.
 *
 * Only the tag and the asset names are read from the answer: the URLs are built from
 * `RELEASES_REPO`, so the install command always points at this repository's own package.
 */
export async function checkForUpdate(
  current: string,
  fetchImpl: typeof fetch = fetch,
  timeoutMs: number = UPDATE_CHECK_TIMEOUT_MS,
): Promise<UpdateAvailable | null> {
  const running = parseVersion(current);
  if (running === null) return null;
  try {
    const response = await fetchImpl(
      `https://api.github.com/repos/${RELEASES_REPO}/releases/latest`,
      {
        headers: {
          Accept: 'application/vnd.github+json',
          'User-Agent': `kanbai/${current}`,
          'X-GitHub-Api-Version': GITHUB_API_VERSION,
        },
        signal: AbortSignal.timeout(timeoutMs),
      },
    );
    if (!response.ok) return null;
    const release = latestReleaseSchema.safeParse(await response.json());
    if (!release.success) return null;
    const latest = parseVersion(release.data.tag_name);
    if (latest === null || compareVersions(latest, running) <= 0) return null;
    const version = latest.join('.');
    const tag = `v${version}`;
    // The versioned package, which still names this release once a newer one is out, else its
    // unversioned copy. Any other file of the release is not KanbAI.
    const names = new Set(release.data.assets.map((asset) => asset.name));
    const asset = [`kanbai-${version}.tgz`, 'kanbai.tgz'].find((name) => names.has(name));
    return asset === undefined
      ? { current, latest: version, url: releasePage(tag), tarball: false }
      : { current, latest: version, url: releaseAsset(tag, asset), tarball: true };
  } catch {
    return null;
  }
}

/** What `kanbai serve` prints on stderr when a newer release exists. */
export function formatUpdateNotice(update: UpdateAvailable): string {
  const how = update.tarball
    ? `Install it with: npm install --global ${update.url}`
    : `Its package is not attached yet: download it from ${update.url}`;
  return `A new version of KanbAI is available: ${update.latest} (you have ${update.current}).\n${how}\n`;
}

function releasePage(tag: string): string {
  return `https://github.com/${RELEASES_REPO}/releases/tag/${tag}`;
}

function releaseAsset(tag: string, name: string): string {
  return `https://github.com/${RELEASES_REPO}/releases/download/${tag}/${name}`;
}

type Version = readonly [number, number, number];

/**
 * `1.2.3` or `v1.2.3`, each number exact in JavaScript. Anything else, a pre-release
 * (`0.2.0-beta.1`) included, is not compared.
 */
function parseVersion(text: string): Version | null {
  const match = /^v?(\d+)\.(\d+)\.(\d+)$/.exec(text.trim());
  if (match === null) return null;
  const version = [Number(match[1]), Number(match[2]), Number(match[3])] as const;
  return version.every((part) => Number.isSafeInteger(part)) ? version : null;
}

function compareVersions(a: Version, b: Version): number {
  return a[0] - b[0] || a[1] - b[1] || a[2] - b[2];
}
