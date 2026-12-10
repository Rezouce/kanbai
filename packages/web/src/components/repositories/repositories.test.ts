import { describe, expect, it } from 'vitest';
import { hostOf, splitRulesErrors } from './repositories.js';

describe('hostOf', () => {
  it.each([
    ['https://github.com/acme/api', 'github.com'],
    ['  https://GitLab.com/group/sub/web/-/issues ', 'gitlab.com'],
    ['git@github.com:acme/api.git', 'github.com'],
    ['ssh://git@gitlab.example.com:2222/group/web.git', 'gitlab.example.com'],
    ['https://gitlab.example.com:8443/group/web', 'gitlab.example.com:8443'],
    ['gitlab.example.com/group/sub/web', 'gitlab.example.com'],
    ['ghe.corp', 'ghe.corp'],
  ])('reads the host of %s', (input, host) => {
    expect(hostOf(input)).toBe(host);
  });

  it.each(['', '   ', 'acme', 'acme/api', 'https://'])('names no host for "%s"', (input) => {
    expect(hostOf(input)).toBeNull();
  });
});

describe('splitRulesErrors', () => {
  it('splits each error into the YAML path and the problem', () => {
    expect(
      splitRulesErrors([
        'types.bugfix.storyPoints: expected required or optional',
        'types.Bad_Key: unknown key',
        '(root): version is required',
        'invalid YAML at line 3, column 2: bad indentation',
      ]),
    ).toEqual([
      { path: 'types.bugfix.storyPoints', message: 'expected required or optional' },
      { path: 'types.Bad_Key', message: 'unknown key' },
      { path: '(root)', message: 'version is required' },
      { path: null, message: 'invalid YAML at line 3, column 2: bad indentation' },
    ]);
  });
});
