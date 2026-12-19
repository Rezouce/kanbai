import { describe, expect, it, vi } from 'vitest';
import { checkForUpdate, formatUpdateNotice } from './update-check.js';

const TARBALL = 'https://github.com/Rezouce/kanbai/releases/download/v0.2.0/kanbai-0.2.0.tgz';

/** The fields `GET /repos/Rezouce/kanbai/releases/latest` answers with, trimmed. */
function release(tag: string, assets = [{ name: `kanbai-${tag.slice(1)}.tgz` }]) {
  return {
    url: `https://api.github.com/repos/Rezouce/kanbai/releases/1`,
    html_url: `https://github.com/Rezouce/kanbai/releases/tag/${tag}`,
    tag_name: tag,
    name: tag,
    draft: false,
    prerelease: false,
    assets: assets.map(({ name }) => ({
      name,
      content_type: 'application/gzip',
      browser_download_url: `https://github.com/Rezouce/kanbai/releases/download/${tag}/${name}`,
    })),
  };
}

function answering(status: number, body: unknown) {
  return vi.fn<typeof fetch>(() => Promise.resolve(Response.json(body, { status })));
}

describe('checkForUpdate', () => {
  it('returns the tarball of a newer release', async () => {
    const fetchMock = answering(200, release('v0.2.0'));
    expect(await checkForUpdate('0.1.0', fetchMock)).toEqual({
      current: '0.1.0',
      latest: '0.2.0',
      url: TARBALL,
      tarball: true,
    });
    const [url, init] = fetchMock.mock.calls[0] ?? [];
    expect(url).toBe('https://api.github.com/repos/Rezouce/kanbai/releases/latest');
    expect(new Headers(init?.headers).get('user-agent')).toBe('kanbai/0.1.0');
  });

  it('compares the versions as numbers', async () => {
    expect(await checkForUpdate('0.9.0', answering(200, release('v0.10.0')))).toMatchObject({
      latest: '0.10.0',
    });
    expect(await checkForUpdate('1.0.0', answering(200, release('v0.10.0')))).toBeNull();
  });

  it('returns null when the running version is the latest one', async () => {
    expect(await checkForUpdate('0.2.0', answering(200, release('v0.2.0')))).toBeNull();
  });

  it('prefers the versioned tarball over its unversioned copy', async () => {
    const both = release('v0.2.0', [{ name: 'kanbai.tgz' }, { name: 'kanbai-0.2.0.tgz' }]);
    expect(await checkForUpdate('0.1.0', answering(200, both))).toMatchObject({ url: TARBALL });
  });

  it('points at the release page when the release has no tarball', async () => {
    expect(await checkForUpdate('0.1.0', answering(200, release('v0.2.0', [])))).toEqual({
      current: '0.1.0',
      latest: '0.2.0',
      url: 'https://github.com/Rezouce/kanbai/releases/tag/v0.2.0',
      tarball: false,
    });
  });

  it('returns null without asking when the running version is not a release one', async () => {
    const fetchMock = answering(200, release('v0.2.0'));
    expect(await checkForUpdate('0.2.0-dev', fetchMock)).toBeNull();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('returns null when GitHub has no release, refuses or answers something else', async () => {
    const notFound = { message: 'Not Found', status: '404' };
    expect(await checkForUpdate('0.1.0', answering(404, notFound))).toBeNull();
    const limited = { message: 'API rate limit exceeded' };
    expect(await checkForUpdate('0.1.0', answering(403, limited))).toBeNull();
    expect(await checkForUpdate('0.1.0', answering(200, { tag: 'v0.2.0' }))).toBeNull();
    expect(await checkForUpdate('0.1.0', answering(200, release('nightly')))).toBeNull();
  });

  it('returns null when the network fails', async () => {
    const offline = vi.fn<typeof fetch>(() => Promise.reject(new TypeError('fetch failed')));
    expect(await checkForUpdate('0.1.0', offline)).toBeNull();
  });

  it('gives up after the timeout', async () => {
    const hanging = vi.fn<typeof fetch>(
      (_url, init) =>
        new Promise((_resolve, reject) => {
          init?.signal?.addEventListener('abort', () => reject(init.signal?.reason as Error));
        }),
    );
    expect(await checkForUpdate('0.1.0', hanging, 10)).toBeNull();
  });
});

describe('formatUpdateNotice', () => {
  it('gives the npm command that installs the tarball', () => {
    expect(
      formatUpdateNotice({ current: '0.1.0', latest: '0.2.0', url: TARBALL, tarball: true }),
    ).toBe(
      `A new version of KanbAI is available: 0.2.0 (you have 0.1.0).\nInstall it with: npm install --global ${TARBALL}\n`,
    );
  });

  it('gives the release page when there is no tarball', () => {
    const page = 'https://github.com/Rezouce/kanbai/releases/tag/v0.2.0';
    expect(
      formatUpdateNotice({ current: '0.1.0', latest: '0.2.0', url: page, tarball: false }),
    ).toBe(
      `A new version of KanbAI is available: 0.2.0 (you have 0.1.0).\nDownload it from ${page}\n`,
    );
  });
});
