import { describe, expect, it } from 'vitest';
import { valueTones } from './sprints.js';

describe('valueTones', () => {
  it('gives the tints in alphabetical order of the values, whatever their order', () => {
    const tone = valueTones(['web', 'api', 'web', 'mobile']);

    expect(['api', 'mobile', 'web'].map(tone)).toEqual(['violet', 'aqua', 'orange']);
  });

  it('starts again from the first tint past the sixth value', () => {
    const tone = valueTones(['g', 'c', 'a', 'e', 'b', 'f', 'd']);

    expect(['a', 'b', 'c', 'd', 'e', 'f', 'g'].map(tone)).toEqual([
      'violet',
      'aqua',
      'orange',
      'magenta',
      'yellow',
      'blue',
      'violet',
    ]);
  });

  it('is neutral for a value it was not given', () => {
    expect(valueTones(['api'])('web')).toBe('neutral');
  });
});
