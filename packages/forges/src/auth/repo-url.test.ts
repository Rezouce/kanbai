import { describe, expect, it } from 'vitest';
import { InvalidRepoUrlError, parseRepoUrl } from './repo-url.js';

describe('parseRepoUrl', () => {
  it.each([
    ['https://github.com/acme/api', 'github.com', 'acme/api'],
    ['https://github.com/acme/api.git', 'github.com', 'acme/api'],
    ['https://github.com/acme/api/', 'github.com', 'acme/api'],
    ['https://github.com/acme/api.git/', 'github.com', 'acme/api'],
    ['http://github.com/acme/api', 'github.com', 'acme/api'],
    ['https://user:secret@github.com/acme/api?tab=readme#top', 'github.com', 'acme/api'],
    ['https://github.com/acme/api/issues/12', 'github.com', 'acme/api'],
    ['  https://GitHub.com/Acme/API  ', 'github.com', 'Acme/API'],
  ])('parses the HTTPS URL %s', (input, host, path) => {
    expect(parseRepoUrl(input)).toEqual({ host, path });
  });

  it.each([
    ['git@github.com:acme/api.git', 'github.com', 'acme/api'],
    ['git@github.com:acme/api', 'github.com', 'acme/api'],
    ['git@gitlab.example.com:group/sub/web.git', 'gitlab.example.com', 'group/sub/web'],
    ['ssh://git@gitlab.example.com:2222/group/sub/web.git', 'gitlab.example.com', 'group/sub/web'],
    ['ssh://git@github.com/acme/api.git/', 'github.com', 'acme/api'],
  ])('parses the SSH URL %s', (input, host, path) => {
    expect(parseRepoUrl(input)).toEqual({ host, path });
  });

  it.each([
    ['https://gitlab.example.com/group/sub/web', 'gitlab.example.com', 'group/sub/web'],
    ['https://gitlab.com/a/b/c/d/web.git', 'gitlab.com', 'a/b/c/d/web'],
    ['https://gitlab.example.com/group/sub/web/-/issues/7', 'gitlab.example.com', 'group/sub/web'],
    ['https://gitlab.example.com:8443/group/web', 'gitlab.example.com:8443', 'group/web'],
  ])('keeps nested GitLab groups in %s', (input, host, path) => {
    expect(parseRepoUrl(input)).toEqual({ host, path });
  });

  it.each([
    ['gitlab.example.com/group/sub/web', 'gitlab.example.com', 'group/sub/web'],
    ['github.com/acme/api.git/', 'github.com', 'acme/api'],
  ])('parses %s without a scheme', (input, host, path) => {
    expect(parseRepoUrl(input)).toEqual({ host, path });
  });

  it.each([
    '',
    'acme/api',
    'https://github.com/acme',
    'https://github.com/',
    'ftp://github.com/acme/api',
    'https://github.com/acme/.git',
    'https://gitlab.example.com/group/my web',
    'https://github.com/acme/100%',
    'not a url',
    // The host must be a host name: `@` in the host would send the token to another origin.
    'git@gitlab.com@evil.example:acme/api',
    'git@gitlab.com@evil.example:acme/api.git',
    'git@gitlab.example.com?x:group/web',
    'git@gitlab_example.com:group/web',
  ])('rejects %j', (input) => {
    expect(() => parseRepoUrl(input)).toThrow(InvalidRepoUrlError);
  });

  it('takes the host after the user info of an HTTPS URL, never the user info', () => {
    expect(parseRepoUrl('https://oauth2:glpat-s3cr3t@gitlab.com/acme/api')).toEqual({
      host: 'gitlab.com',
      path: 'acme/api',
    });
    expect(parseRepoUrl('https://gitlab.com@evil.example/acme/api')).toEqual({
      host: 'evil.example',
      path: 'acme/api',
    });
  });

  it('keeps the user info of an scp-like URL out of the error', () => {
    expect(() => parseRepoUrl('git@gitlab.com@evil.example:acme/api')).toThrow(
      'Not a repository URL: "***@evil.example:acme/api".',
    );
  });

  it('explains the expected format', () => {
    expect(() => parseRepoUrl('acme/api')).toThrow(
      'Not a repository URL: "acme/api". Expected e.g. https://github.com/acme/api',
    );
  });

  it.each([
    [
      'https://oauth2:glpat-s3cr3t@gitlab.example.com/group',
      'https://***@gitlab.example.com/group',
    ],
    ['https://glpat-s3cr3t@gitlab.example.com/group', 'https://***@gitlab.example.com/group'],
    ['oauth2:glpat-s3cr3t@gitlab.example.com/group', '***@gitlab.example.com/group'],
    ['oauth2:glpat-s3cr3t@gitlab.example.com:group', '***@gitlab.example.com:group'],
    [
      ' \n https://oauth2:glpat-s3cr3t@gitlab.example.com/group \n',
      'https://***@gitlab.example.com/group',
    ],
    ['  oauth2:glpat-s3cr3t@gitlab.example.com/group', '***@gitlab.example.com/group'],
    ['git@gitlab.example.com:group', 'git@gitlab.example.com:group'],
  ])('keeps credentials out of the error for %s', (input, shown) => {
    const error = (() => {
      try {
        parseRepoUrl(input);
      } catch (e) {
        return e;
      }
      return expect.unreachable('expected an error');
    })();

    expect(error).toBeInstanceOf(InvalidRepoUrlError);
    const { message, input: kept } = error as InvalidRepoUrlError;
    expect(message).toContain(`"${shown}"`);
    expect(kept).toBe(shown);
    expect([message, JSON.stringify(error)].join('\n')).not.toContain('s3cr3t');
  });
});
