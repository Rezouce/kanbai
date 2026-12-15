import { describe, expect, it, vi } from 'vitest';

import { createTimedReads } from './timed-reads.js';

describe('createTimedReads', () => {
  it('gives the same read until it expires, then reads again', async () => {
    let clock = 0;
    const reads = createTimedReads<number>(1_000, () => clock);
    const load = vi.fn(() => Promise.resolve(clock));
    expect(await reads.read('a', load)).toBe(0);
    clock = 999;
    expect(await reads.read('a', load)).toBe(0);
    clock = 1_000;
    expect(await reads.read('a', load)).toBe(1_000);
    expect(load).toHaveBeenCalledTimes(2);
  });

  it('reads again after a forget or a failure', async () => {
    const reads = createTimedReads<string>(1_000, () => 0);
    const failing = vi.fn(() => Promise.reject(new Error('down')));
    await expect(reads.read('a', failing)).rejects.toThrow('down');
    expect(await reads.read('a', () => Promise.resolve('up'))).toBe('up');
    reads.forget('a');
    expect(await reads.read('a', () => Promise.resolve('again'))).toBe('again');
  });

  it('renews a kept read, and gives the renewed one to the reads that follow', async () => {
    const reads = createTimedReads<string>(1_000, () => 0);
    await reads.read('a', () => Promise.resolve('old'));
    expect(await reads.renew('a', () => Promise.resolve('new'))).toBe('new');
    expect(await reads.read('a', () => Promise.resolve('other'))).toBe('new');
  });

  it('gives the answer of a kept read once it came, and none once it expired', async () => {
    let clock = 0;
    const reads = createTimedReads<string | null>(1_000, () => clock);
    const read = reads.read('a', () => Promise.resolve(null));
    expect(reads.answer('a')).toBeUndefined();
    await read;
    expect(reads.answer('a')).toEqual({ value: null });
    clock = 1_000;
    expect(reads.answer('a')).toBeUndefined();
  });

  it('drops the expired reads of other keys, so that a long session does not keep them', async () => {
    let clock = 0;
    const reads = createTimedReads<string>(1_000, () => clock);
    const loads: string[] = [];
    const load = (value: string) => () => {
      loads.push(value);
      return Promise.resolve(value);
    };
    await reads.read('a', load('a1'));
    clock = 500;
    await reads.read('b', load('b1'));
    clock = 1_200;
    // 'a' expired and is dropped when 'c' is read; 'b' is still kept.
    await reads.read('c', load('c1'));
    expect(reads.size).toBe(2);
    expect(await reads.read('b', load('b2'))).toBe('b1');
    expect(await reads.read('a', load('a2'))).toBe('a2');
    expect(loads).toEqual(['a1', 'b1', 'c1', 'a2']);
  });
});
