import { afterEach, describe, expect, it, vi } from 'vitest';
import { parseReleaseVersion, updateNotice } from './update-check.js';

const RELEASES = 'https://github.com/Rezouce/kanbai/releases';

interface Asset {
  readonly name: string;
  readonly state?: string;
}

/** What `GET /repos/Rezouce/kanbai/releases/latest` answers with, trimmed. */
function release(tag: string, assets: readonly Asset[] = [{ name: 'kanbai.tgz' }]) {
  return {
    url: 'https://api.github.com/repos/Rezouce/kanbai/releases/1',
    html_url: `https://example.com/elsewhere/${tag}`,
    tag_name: tag,
    name: tag,
    draft: false,
    prerelease: false,
    assets: assets.map(({ name, state = 'uploaded' }) => ({
      name,
      state,
      size: state === 'uploaded' ? 123_456 : 0,
      content_type: 'application/gzip',
      browser_download_url: `https://example.com/elsewhere/${name}`,
    })),
  };
}

function answering(status: number, body: unknown) {
  return vi.fn<typeof fetch>(() => Promise.resolve(Response.json(body, { status })));
}

function notice(latest: string, current: string, how: string): string {
  return `A new version of KanbAI is available: ${latest} (you have ${current}).\n${how}\n`;
}

afterEach(() => {
  vi.restoreAllMocks();
});

describe('updateNotice', () => {
  it('gives the npm command that installs the package of a newer release', async () => {
    const fetchMock = answering(200, release('v0.2.0'));
    expect(await updateNotice('0.1.0', fetchMock)).toBe(
      notice(
        '0.2.0',
        '0.1.0',
        `Install it with: npm install --global ${RELEASES}/download/v0.2.0/kanbai.tgz`,
      ),
    );
    const [url, init] = fetchMock.mock.calls[0] ?? [];
    expect(url).toBe('https://api.github.com/repos/Rezouce/kanbai/releases/latest');
    const headers = new Headers(init?.headers);
    expect(headers.get('user-agent')).toBe('kanbai/0.1.0');
    expect(headers.get('x-github-api-version')).toBe('2022-11-28');
    expect(init?.redirect).toBe('error');
  });

  it('compares each of the three numbers, as numbers', async () => {
    const newer = async (current: string, tag: string) =>
      (await updateNotice(current, answering(200, release(tag)))) !== null;
    expect(await newer('0.1.0', 'v0.1.1')).toBe(true);
    expect(await newer('0.1.9', 'v0.2.0')).toBe(true);
    expect(await newer('0.9.0', 'v0.10.0')).toBe(true);
    expect(await newer('0.10.0', 'v1.0.0')).toBe(true);
    expect(await newer('0.2.0', 'v0.2.0')).toBe(false);
    expect(await newer('0.1.2', 'v0.1.1')).toBe(false);
    expect(await newer('1.0.0', 'v0.10.0')).toBe(false);
  });

  it('links to the tag of the release as GitHub gives it', async () => {
    expect(await updateNotice('0.1.0', answering(200, release('0.2.0')))).toContain(
      `${RELEASES}/download/0.2.0/kanbai.tgz`,
    );
  });

  it('builds the URLs from the repository, not from the answer', async () => {
    const text = await updateNotice('0.1.0', answering(200, release('v0.2.0')));
    expect(text).not.toContain('example.com');
  });

  it('gives the release page and the sources when the package is missing or not uploaded', async () => {
    const missing = notice(
      '0.2.0',
      '0.1.0',
      `Its package is not attached yet: see ${RELEASES}/tag/v0.2.0, or build it from the sources (https://github.com/Rezouce/kanbai#install).`,
    );
    for (const assets of [
      [],
      [{ name: 'sources.tgz' }, { name: 'kanbai-0.2.0.tgz' }],
      [{ name: 'kanbai.tgz', state: 'starter' }],
    ]) {
      expect(await updateNotice('0.1.0', answering(200, release('v0.2.0', assets)))).toBe(missing);
    }
  });

  it('returns null without asking when the running version is not a release one', async () => {
    const fetchMock = answering(200, release('v0.2.0'));
    expect(await updateNotice('0.2.0-dev', fetchMock)).toBeNull();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('ignores a tag that is not x.y.z or has a number too large to be exact', async () => {
    for (const tag of ['nightly', 'v0.3.0-beta.1', 'v0.9007199254740993.0']) {
      expect(await updateNotice('0.2.0', answering(200, release(tag)))).toBeNull();
    }
  });

  it('returns null when GitHub has no release, refuses or answers something else', async () => {
    const notFound = { message: 'Not Found', status: '404' };
    expect(await updateNotice('0.1.0', answering(404, notFound))).toBeNull();
    const limited = { message: 'API rate limit exceeded' };
    expect(await updateNotice('0.1.0', answering(403, limited))).toBeNull();
    expect(await updateNotice('0.1.0', answering(200, { tag: 'v0.2.0' }))).toBeNull();
  });

  it('returns null on a body cut short', async () => {
    const cut = vi.fn<typeof fetch>(() =>
      Promise.resolve(new Response('{"tag_name":"v0.2.0","ass', { status: 200 })),
    );
    expect(await updateNotice('0.1.0', cut)).toBeNull();
  });

  it('returns null when the network fails', async () => {
    const offline = vi.fn<typeof fetch>(() => Promise.reject(new TypeError('fetch failed')));
    expect(await updateNotice('0.1.0', offline)).toBeNull();
  });

  it('gives up after 3 seconds by default', async () => {
    const timeout = vi.spyOn(AbortSignal, 'timeout').mockImplementation(() => {
      const controller = new AbortController();
      controller.abort(new DOMException('The operation timed out.', 'TimeoutError'));
      return controller.signal;
    });
    const hanging = vi.fn<typeof fetch>(
      (_url, init) =>
        new Promise((_resolve, reject) => {
          if (init?.signal?.aborted === true) reject(init.signal.reason as Error);
        }),
    );
    expect(await updateNotice('0.1.0', hanging)).toBeNull();
    expect(timeout).toHaveBeenCalledExactlyOnceWith(3000);
  });
});

describe('parseReleaseVersion', () => {
  it('reads x.y.z, with or without v, and nothing else', () => {
    expect(parseReleaseVersion('v1.2.3')).toEqual([1, 2, 3]);
    expect(parseReleaseVersion('1.2.3')).toEqual([1, 2, 3]);
    for (const text of ['1.2', '1.2.3-rc.1', 'v1.2.3.4', '0.9007199254740993.0']) {
      expect(parseReleaseVersion(text)).toBeNull();
    }
  });
});
