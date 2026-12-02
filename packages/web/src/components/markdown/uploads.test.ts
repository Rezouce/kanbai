import { describe, expect, it } from 'vitest';
import { insertOnOwnLine, replacePlaceholder, uploadPlaceholder } from './uploads.js';

describe('upload text edits', () => {
  it('escapes the brackets of a file name in the placeholder', () => {
    expect(uploadPlaceholder('shot [1].png')).toBe('[Uploading shot \\[1\\].png…]()');
  });

  it('inserts on a line of its own, over the selection, and puts the cursor after it', () => {
    expect(insertOnOwnLine('ab', 1, 1, 'X')).toEqual({ text: 'a\nX\nb', cursor: 4 });
    expect(insertOnOwnLine('a\n\nb', 2, 2, 'X')).toEqual({ text: 'a\nX\nb', cursor: 3 });
    expect(insertOnOwnLine('', 0, 0, 'X')).toEqual({ text: 'X\n', cursor: 2 });
    expect(insertOnOwnLine('a old b', 2, 5, 'X')).toEqual({ text: 'a \nX\n b', cursor: 5 });
  });

  it('replaces the placeholder, removes it with its line break, or leaves text it is gone from', () => {
    const placeholder = uploadPlaceholder('a.png');
    expect(replacePlaceholder(`x\n${placeholder}\ny`, placeholder, '![a](/u/a.png)')).toBe(
      'x\n![a](/u/a.png)\ny',
    );
    expect(replacePlaceholder(`x\n${placeholder}\ny`, placeholder, '')).toBe('x\ny');
    expect(replacePlaceholder('edited meanwhile', placeholder, '![a](/u/a.png)')).toBe(
      'edited meanwhile',
    );
  });
});
