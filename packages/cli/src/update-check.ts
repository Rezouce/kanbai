import { GITHUB_API_VERSION } from '@kanbai/forges';
import { z } from 'zod';

const RELEASES_REPO = 'Rezouce/kanbai';
const UPDATE_CHECK_TIMEOUT_MS = 3000;
/** The one package each release attaches (`scripts/smoke.js` makes it). */
const PACKAGE_ASSET = 'kanbai.tgz';

/** The fields read from `GET /repos/{owner}/{repo}/releases/latest`. */
const latestReleaseSchema = z.object({
  tag_name: z.string(),
  assets: z.array(z.object({ name: z.string(), state: z.string() })),
});

/**
 * Asks GitHub for the latest release of `kanbai` (drafts and pre-releases are never "latest")
 * and, when it is newer than `current`, returns the notice `kanbai serve` prints. Never throws:
 * no network, a timeout, a redirect, a rate limit, no release yet or an unreadable answer all
 * give `null`, since the check must never get in the way of the server.
 *
 * Only the tag and the asset names are read from the answer: the URLs are built from
 * `RELEASES_REPO`, so the install command always points at this repository's own package.
 */
export async function updateNotice(
  current: string,
  fetchImpl: typeof fetch = fetch,
  timeoutMs: number = UPDATE_CHECK_TIMEOUT_MS,
): Promise<string | null> {
  const running = parseReleaseVersion(current);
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
        redirect: 'error',
        signal: AbortSignal.timeout(timeoutMs),
      },
    );
    if (!response.ok) return null;
    const release = latestReleaseSchema.safeParse(await response.json());
    if (!release.success) return null;
    const { tag_name: tag, assets } = release.data;
    const latest = parseReleaseVersion(tag);
    if (latest === null || compareVersions(latest, running) <= 0) return null;

    const base = `https://github.com/${RELEASES_REPO}/releases`;
    const releaseTag = encodeURIComponent(tag);
    // An asset that failed to upload stays listed, in the state `starter`.
    const attached = assets.some(
      ({ name, state }) => name === PACKAGE_ASSET && state === 'uploaded',
    );
    const how = attached
      ? `Install it with: npm install --global ${base}/download/${releaseTag}/${PACKAGE_ASSET}`
      : `Its package is not attached yet: see ${base}/tag/${releaseTag}, or build it from the sources (https://github.com/${RELEASES_REPO}#install).`;
    return `A new version of KanbAI is available: ${latest.join('.')} (you have ${current}).\n${how}\n`;
  } catch {
    return null;
  }
}

type Version = readonly [number, number, number];

/**
 * `1.2.3` or `v1.2.3`, each number exact in JavaScript. Anything else, a pre-release
 * (`0.2.0-beta.1`) included, is not compared. The release workflow publishes only the versions
 * this accepts (`scripts/release-check.js`).
 */
export function parseReleaseVersion(text: string): Version | null {
  const match = /^v?(\d+)\.(\d+)\.(\d+)$/.exec(text.trim());
  if (match === null) return null;
  const version = [Number(match[1]), Number(match[2]), Number(match[3])] as const;
  return version.every((part) => Number.isSafeInteger(part)) ? version : null;
}

function compareVersions(a: Version, b: Version): number {
  return a[0] - b[0] || a[1] - b[1] || a[2] - b[2];
}
