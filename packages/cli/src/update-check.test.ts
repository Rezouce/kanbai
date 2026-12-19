import { describe, expect, it, vi } from 'vitest';
import { checkForUpdate, formatUpdateNotice } from './update-check.js';

const DOWNLOAD = 'https://github.com/Rezouce/kanbai/releases/download';

/** What `GET /repos/Rezouce/kanbai/releases/latest` answers with, trimmed. */
function release(tag: string, assets = [`kanbai-${tag.slice(1)}.tgz`, 'kanbai.tgz']) {
  return {
    url: 'https://api.github.com/repos/Rezouce/kanbai/releases/1',
    html_url: `https://github.com/Rezouce/kanbai/releases/tag/${tag}`,
    tag_name: tag,
    name: tag,
    draft: false,
    prerelease: false,
    assets: assets.map((name) => ({
      name,
      content_type: 'application/gzip',
      browser_download_url: `${DOWNLOAD}/${tag}/${name}`,
    })),
  };
}

function answering(status: number, body: unknown) {
  return vi.fn<typeof fetch>(() => Promise.resolve(Response.json(body, { status })));
}

describe('checkForUpdate', () => {
  it('returns the versioned package of a newer release', async () => {
    const fetchMock = answering(200, release('v0.2.0'));
    expect(await checkForUpdate('0.1.0', fetchMock)).toEqual({
      current: '0.1.0',
      latest: '0.2.0',
      url: `${DOWNLOAD}/v0.2.0/kanbai-0.2.0.tgz`,
      tarball: true,
    });
    const [url, init] = fetchMock.mock.calls[0] ?? [];
    expect(url).toBe('https://api.github.com/repos/Rezouce/kanbai/releases/latest');
    const headers = new Headers(init?.headers);
    expect(headers.get('user-agent')).toBe('kanbai/0.1.0');
    expect(headers.get('x-github-api-version')).toBe('2022-11-28');
  });

  it('compares each of the three numbers, as numbers', async () => {
    const newer = async (current: string, tag: string) =>
      (await checkForUpdate(current, answering(200, release(tag))))?.latest ?? null;
    expect(await newer('0.1.0', 'v0.1.1')).toBe('0.1.1');
    expect(await newer('0.1.9', 'v0.2.0')).toBe('0.2.0');
    expect(await newer('0.9.0', 'v0.10.0')).toBe('0.10.0');
    expect(await newer('0.10.0', 'v1.0.0')).toBe('1.0.0');
    expect(await newer('0.2.0', 'v0.2.0')).toBeNull();
    expect(await newer('0.1.2', 'v0.1.1')).toBeNull();
    expect(await newer('1.0.0', 'v0.10.0')).toBeNull();
  });

  it('falls back on the unversioned copy, and on nothing else', async () => {
    const copy = release('v0.2.0', ['checksums.txt', 'sources.tgz', 'kanbai.tgz']);
    expect(await checkForUpdate('0.1.0', answering(200, copy))).toMatchObject({
      url: `${DOWNLOAD}/v0.2.0/kanbai.tgz`,
      tarball: true,
    });
  });

  it('points at the release page when no KanbAI package is attached', async () => {
    const other = release('v0.2.0', ['sources.tgz', 'kanbai-debug-symbols.tgz']);
    expect(await checkForUpdate('0.1.0', answering(200, other))).toEqual({
      current: '0.1.0',
      latest: '0.2.0',
      url: 'https://github.com/Rezouce/kanbai/releases/tag/v0.2.0',
      tarball: false,
    });
  });

  it('builds the URLs from the repository, not from the answer', async () => {
    const elsewhere = release('v0.2.0');
    for (const asset of elsewhere.assets) {
      asset.browser_download_url = `https://example.com/${asset.name}`;
    }
    elsewhere.html_url = 'https://example.com/release';
    expect(await checkForUpdate('0.1.0', answering(200, elsewhere))).toMatchObject({
      url: `${DOWNLOAD}/v0.2.0/kanbai-0.2.0.tgz`,
    });
  });

  it('returns null without asking when the running version is not a release one', async () => {
    const fetchMock = answering(200, release('v0.2.0'));
    expect(await checkForUpdate('0.2.0-dev', fetchMock)).toBeNull();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('ignores a tag that is not x.y.z or has a number too large to be exact', async () => {
    for (const tag of ['nightly', 'v0.3.0-beta.1', 'v0.9007199254740993.0']) {
      expect(await checkForUpdate('0.2.0', answering(200, release(tag)))).toBeNull();
    }
  });

  it('returns null when GitHub has no release, refuses or answers something else', async () => {
    const notFound = { message: 'Not Found', status: '404' };
    expect(await checkForUpdate('0.1.0', answering(404, notFound))).toBeNull();
    const limited = { message: 'API rate limit exceeded' };
    expect(await checkForUpdate('0.1.0', answering(403, limited))).toBeNull();
    expect(await checkForUpdate('0.1.0', answering(200, { tag: 'v0.2.0' }))).toBeNull();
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
  it('gives the npm command that installs the package', () => {
    const url = `${DOWNLOAD}/v0.2.0/kanbai-0.2.0.tgz`;
    expect(formatUpdateNotice({ current: '0.1.0', latest: '0.2.0', url, tarball: true })).toBe(
      `A new version of KanbAI is available: 0.2.0 (you have 0.1.0).\nInstall it with: npm install --global ${url}\n`,
    );
  });

  it('gives the release page when no package is attached', () => {
    const page = 'https://github.com/Rezouce/kanbai/releases/tag/v0.2.0';
    expect(
      formatUpdateNotice({ current: '0.1.0', latest: '0.2.0', url: page, tarball: false }),
    ).toBe(
      `A new version of KanbAI is available: 0.2.0 (you have 0.1.0).\nIts package is not attached yet: download it from ${page}\n`,
    );
  });
});
