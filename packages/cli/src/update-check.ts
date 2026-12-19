import { z } from 'zod';

/** The repository whose GitHub releases publish `kanbai`. */
export const RELEASES_REPO = 'Rezouce/kanbai';

/** The longest `kanbai serve` waits for GitHub before giving up on the check. */
export const UPDATE_CHECK_TIMEOUT_MS = 3000;

/** A release newer than the running `kanbai`. */
export interface UpdateAvailable {
  readonly current: string;
  readonly latest: string;
  /** The tarball attached to the release, or the release page when it has none. */
  readonly url: string;
  /** Whether `url` is the tarball, which `npm install --global <url>` installs. */
  readonly tarball: boolean;
}

/** The fields read from `GET /repos/{owner}/{repo}/releases/latest`. */
const latestReleaseSchema = z.object({
  tag_name: z.string(),
  html_url: z.string(),
  assets: z.array(z.object({ name: z.string(), browser_download_url: z.string() })),
});

/**
 * Asks GitHub for the latest release of `kanbai` (drafts and pre-releases are never "latest")
 * and returns it when it is newer than `current`. Never throws: no network, a timeout, a rate
 * limit, no release yet or an unreadable answer all give `null`, since the check must never get
 * in the way of the server.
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
          'X-GitHub-Api-Version': '2022-11-28',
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
    // The versioned tarball, which still names this release once a newer one is out; else the
    // unversioned copy (`kanbai.tgz`).
    const tarballs = release.data.assets.filter((candidate) => candidate.name.endsWith('.tgz'));
    const asset =
      tarballs.find((candidate) => candidate.name === `kanbai-${version}.tgz`) ?? tarballs[0];
    return asset === undefined
      ? { current, latest: version, url: release.data.html_url, tarball: false }
      : { current, latest: version, url: asset.browser_download_url, tarball: true };
  } catch {
    return null;
  }
}

/** What `kanbai serve` prints on stderr when a newer release exists. */
export function formatUpdateNotice(update: UpdateAvailable): string {
  const how = update.tarball
    ? `Install it with: npm install --global ${update.url}`
    : `Download it from ${update.url}`;
  return `A new version of KanbAI is available: ${update.latest} (you have ${update.current}).\n${how}\n`;
}

type Version = readonly [number, number, number];

/** `1.2.3` or `v1.2.3`; anything else (a pre-release, a build from the sources) is not compared. */
function parseVersion(text: string): Version | null {
  const match = /^v?(\d+)\.(\d+)\.(\d+)$/.exec(text.trim());
  if (match === null) return null;
  return [Number(match[1]), Number(match[2]), Number(match[3])];
}

function compareVersions(a: Version, b: Version): number {
  return a[0] - b[0] || a[1] - b[1] || a[2] - b[2];
}
