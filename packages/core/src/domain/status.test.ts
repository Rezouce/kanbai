import { describe, expect, it } from 'vitest';
import { parseStatusDisplayName, statusDisplayName, type SprintTaskStatus } from './status.js';

describe('status display names', () => {
  it.each([
    ['todo', 'To do'],
    ['in-progress', 'In progress'],
    ['done', 'Done'],
    ['abandoned', 'Abandoned'],
    ['not-planned', 'Not planned'],
  ] as const)('%s is written "%s" and read back', (status: SprintTaskStatus, name) => {
    expect(statusDisplayName(status)).toBe(name);
    expect(parseStatusDisplayName(name)).toBe(status);
  });

  it('reads nothing else', () => {
    expect(parseStatusDisplayName('done')).toBeNull();
    expect(parseStatusDisplayName('To Do')).toBeNull();
    expect(parseStatusDisplayName('-')).toBeNull();
  });
});
