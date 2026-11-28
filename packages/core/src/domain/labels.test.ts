import { describe, expect, it } from 'vitest';
import {
  isStoryPointsLabel,
  LABEL_COLORS,
  parsePriorityLabel,
  parseTypeLabel,
  priorityLabel,
  storyPointsLabel,
  typeLabel,
} from './labels.js';
import { PRIORITIES } from './types.js';

describe('type labels', () => {
  it('writes and reads a type label', () => {
    expect(typeLabel('feature-development')).toBe('type:feature-development');
    expect(parseTypeLabel('type:feature-development')).toBe('feature-development');
  });

  it.each(['', 'Bugfix', 'tech debt', 'bug_fix', '-bug', 'bug-', 'bug--fix'])(
    'refuses to write the invalid key "%s"',
    (key) => {
      expect(() => typeLabel(key)).toThrow(RangeError);
    },
  );

  it('reads a type label with an invalid key as written, so it shows as unknown', () => {
    expect(parseTypeLabel('type:Tech Debt')).toBe('Tech Debt');
  });

  it('ignores other labels', () => {
    expect(parseTypeLabel('type:')).toBeNull();
    expect(parseTypeLabel('bugfix')).toBeNull();
    expect(parseTypeLabel('Type:bugfix')).toBeNull();
  });
});

describe('priority labels', () => {
  it('round-trips every priority', () => {
    for (const priority of PRIORITIES) {
      expect(priorityLabel(priority)).toBe(`priority:${priority}`);
      expect(parsePriorityLabel(priorityLabel(priority))).toBe(priority);
    }
  });

  it('ignores unknown priorities and other labels', () => {
    expect(parsePriorityLabel('priority:urgent')).toBeNull();
    expect(parsePriorityLabel('priority:')).toBeNull();
    expect(parsePriorityLabel('high')).toBeNull();
  });
});

describe('story points labels', () => {
  it('writes the canonical label', () => {
    expect(storyPointsLabel(3)).toBe('sp:3');
    expect(storyPointsLabel(0.5)).toBe('sp:0.5');
  });

  it('recognises any sp:* label, valid or not', () => {
    expect(isStoryPointsLabel('sp:03')).toBe(true);
    expect(isStoryPointsLabel('sp:3')).toBe(true);
    expect(isStoryPointsLabel('type:sp')).toBe(false);
  });
});

describe('label colors', () => {
  it('uses #rrggbb colors', () => {
    const colors = [
      LABEL_COLORS.type,
      LABEL_COLORS.storyPoints,
      LABEL_COLORS.inProgress,
      LABEL_COLORS.ready,
      LABEL_COLORS.blocked,
      LABEL_COLORS.abandoned,
      ...Object.values(LABEL_COLORS.priority),
    ];
    for (const color of colors) expect(color).toMatch(/^#[0-9a-f]{6}$/);
  });
});
