import { onBeforeUnmount, ref, type Ref } from 'vue';

export interface LatestRequest {
  /**
   * Starts a request and returns its check: true while no newer request started and nothing
   * invalidated it. An answer whose check is false is stale: drop it.
   */
  begin(): () => boolean;
  /** Makes every request on its way stale. */
  invalidate(): void;
  /** Runs `run` after `delay` ms, replacing the run scheduled before. */
  schedule(run: () => void, delay: number): void;
  /** Drops the scheduled run. */
  cancel(): void;
  /** A run is scheduled and has not started yet. */
  readonly scheduled: Readonly<Ref<boolean>>;
}

/**
 * Latest-wins requests, optionally debounced: only the answer of the latest request applies.
 * For a screen that asks the server again while the user types or changes a filter. Leaving the
 * screen cancels the scheduled run and makes the requests on their way stale.
 */
export function useLatestRequest(): LatestRequest {
  let latest = 0;
  let timer: ReturnType<typeof setTimeout> | undefined;
  const scheduled = ref(false);

  const cancel = (): void => {
    if (timer !== undefined) clearTimeout(timer);
    timer = undefined;
    scheduled.value = false;
  };

  const invalidate = (): void => {
    latest += 1;
  };

  onBeforeUnmount(() => {
    cancel();
    invalidate();
  });

  return {
    begin() {
      const id = ++latest;
      return () => id === latest;
    },
    invalidate,
    schedule(run, delay) {
      cancel();
      scheduled.value = true;
      timer = setTimeout(() => {
        timer = undefined;
        scheduled.value = false;
        run();
      }, delay);
    },
    cancel,
    scheduled,
  };
}
