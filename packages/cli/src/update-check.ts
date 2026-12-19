import { fetchLatestRelease } from '@kanbai/forges';
import { parseReleaseVersion, type ReleaseVersion } from './version.js';

const RELEASES_REPO = 'Rezouce/kanbai';
const UPDATE_CHECK_TIMEOUT_MS = 3000;
/** The one package each release attaches (`scripts/smoke.js` makes it). */
const PACKAGE_ASSET = 'kanbai.tgz';

/**
 * The notice `kanbai serve` prints when the latest release of `kanbai` is newer than `current`,
 * or null (also when GitHub cannot tell, see `fetchLatestRelease`). The URLs are built from
 * `RELEASES_REPO` and the tag, never taken from the answer, so the install command always points
 * at this repository's own package.
 */
export async function updateNotice(
  current: string,
  fetchImpl: typeof fetch = fetch,
): Promise<string | null> {
  const running = parseReleaseVersion(current);
  if (running === null) return null;
  const release = await fetchLatestRelease(RELEASES_REPO, {
    fetch: fetchImpl,
    timeoutMs: UPDATE_CHECK_TIMEOUT_MS,
    userAgent: `kanbai/${current}`,
  });
  if (release === null) return null;
  const latest = parseReleaseVersion(release.tag);
  if (latest === null || compareVersions(latest, running) <= 0) return null;

  const base = `https://github.com/${RELEASES_REPO}/releases`;
  const tag = encodeURIComponent(release.tag);
  const uploaded = release.assets.some(
    ({ name, state }) => name === PACKAGE_ASSET && state === 'uploaded',
  );
  const how = uploaded
    ? `Install it with: npm install --global ${base}/download/${tag}/${PACKAGE_ASSET}`
    : `Its package is not attached yet: see ${base}/tag/${tag}, or build that version from the sources: git clone --branch ${release.tag} https://github.com/${RELEASES_REPO}.git, then the build steps of its README.`;
  return `A new version of KanbAI is available: ${latest.join('.')} (you have ${current}).\n${how}\n`;
}

function compareVersions(a: ReleaseVersion, b: ReleaseVersion): number {
  return a[0] - b[0] || a[1] - b[1] || a[2] - b[2];
}
