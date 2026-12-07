import { describe, expect, it } from 'vitest';
import {
  mergeLinkedChangeRequests,
  type LinkedChangeRequestRead,
} from './linked-change-requests.js';

const read = (
  number: number,
  state: 'open' | 'merged' | 'abandoned',
  path = 'acme/api',
): LinkedChangeRequestRead => ({
  url: `https://github.com/${path}/pull/${String(number)}`,
  path,
  number,
  title: `Pull request ${String(number)}`,
  merged: state === 'merged',
  abandoned: state === 'abandoned',
});

describe('mergeLinkedChangeRequests', () => {
  it('lists the closing requests first, then those that only mention the issue', () => {
    const merged = mergeLinkedChangeRequests(
      [read(9, 'open'), read(3, 'merged')],
      [read(2, 'open', 'acme/web'), read(11, 'merged')],
    );
    expect(
      merged.map(({ path, number, merged: done, closes }) => [path, number, done, closes]),
    ).toEqual([
      ['acme/api', 9, false, true],
      ['acme/api', 3, true, true],
      ['acme/web', 2, false, false],
      ['acme/api', 11, true, false],
    ]);
  });

  it('lists a closing request the forge also gives as a mention once, as closing', () => {
    const merged = mergeLinkedChangeRequests([read(9, 'open')], [read(9, 'open'), read(9, 'open')]);
    expect(merged).toEqual([
      {
        url: 'https://github.com/acme/api/pull/9',
        path: 'acme/api',
        number: 9,
        title: 'Pull request 9',
        merged: false,
        closes: true,
      },
    ]);
  });

  it('leaves out the requests closed without being merged, from either list', () => {
    expect(mergeLinkedChangeRequests([read(8, 'abandoned')], [read(12, 'abandoned')])).toEqual([]);
  });
});
