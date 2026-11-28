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
    'not a url',
  ])('rejects %j', (input) => {
    expect(() => parseRepoUrl(input)).toThrow(InvalidRepoUrlError);
  });

  it('explains the expected format', () => {
    expect(() => parseRepoUrl('acme/api')).toThrow(
      'Not a repository URL: "acme/api". Expected e.g. https://github.com/acme/api',
    );
  });
});
