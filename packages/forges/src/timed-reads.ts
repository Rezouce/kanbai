/**
 * Reads kept a while: the same read asked again before `ttlMs` gets the same promise. A failed
 * read is not kept, so the next one asks again. Expired reads are dropped as new ones come, so
 * that a long session keeps only the reads of the last `ttlMs`.
 */
export interface TimedReads<T> {
  /** The read of `key` kept from earlier, else the one `load` starts. */
  read(key: string, load: () => Promise<T>): Promise<T>;
  /** Starts the read of `key` with `load` and keeps it, whatever was kept before. */
  renew(key: string, load: () => Promise<T>): Promise<T>;
  /** The answer of the kept read of `key`, once it came; undefined before, or with none kept. */
  answer(key: string): { readonly value: T } | undefined;
  /** Drops the read of `key`, after a write that changes it. */
  forget(key: string): void;
  /** How many reads are kept. */
  readonly size: number;
}

export function createTimedReads<T>(ttlMs: number, now: () => number = Date.now): TimedReads<T> {
  // In the order they were started, so that the expired ones are the first.
  /** A read kept until `until`, with its answer once it came. */
  interface Kept {
    readonly until: number;
    readonly read: Promise<T>;
    answer?: { readonly value: T };
  }
  const reads = new Map<string, Kept>();
  const dropExpired = (at: number): void => {
    for (const [key, entry] of reads) {
      if (entry.until > at) return;
      reads.delete(key);
    }
  };
  const renew = (key: string, load: () => Promise<T>): Promise<T> => {
    const at = now();
    dropExpired(at);
    reads.delete(key);
    const read = load();
    const entry: Kept = { until: at + ttlMs, read };
    reads.set(key, entry);
    read.then(
      (value) => {
        entry.answer = { value };
      },
      () => {
        if (reads.get(key) === entry) reads.delete(key);
      },
    );
    return read;
  };
  return {
    read(key, load) {
      const kept = reads.get(key);
      if (kept !== undefined && now() < kept.until) return kept.read;
      return renew(key, load);
    },
    renew,
    answer(key) {
      const kept = reads.get(key);
      return kept !== undefined && now() < kept.until ? kept.answer : undefined;
    },
    forget(key) {
      reads.delete(key);
    },
    get size() {
      return reads.size;
    },
  };
}
