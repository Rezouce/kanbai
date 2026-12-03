import { computed, onBeforeUnmount, ref, shallowRef, watch, type Ref } from 'vue';
import { ApiError } from '../api.js';

/** Where a field write stands: shown as nothing, a spinner, a check or a cross. */
export type SaveState = 'idle' | 'saving' | 'saved' | 'failed';

/** How long the check or the cross stays after a write, in milliseconds. */
export const SAVE_FEEDBACK_MS = 2000;

/**
 * A field written to the forge without waiting: `set(value)` shows `value` at once and runs
 * `save` meanwhile. `state` goes `saving`, then `saved` (or `failed`) for `SAVE_FEEDBACK_MS`,
 * then `idle`. When the write fails, the field goes back to `source` and `error` says why. A
 * newer `set` wins over a write still running.
 *
 * The value set stays shown after a success until `source` changes, so that the field does not
 * flash back to the old value before the caller has read the task again. Once `source` changes,
 * during the write or after it, the field shows `source`, even when the forge spells the value
 * differently from what was set.
 */
export function useOptimisticField<T>(
  source: () => T,
  save: (value: T) => Promise<unknown>,
): {
  readonly value: Readonly<Ref<T>>;
  readonly state: Readonly<Ref<SaveState>>;
  readonly error: Readonly<Ref<ApiError | null>>;
  set(value: T): Promise<void>;
} {
  const pending = shallowRef<{ value: T } | null>(null);
  const state = ref<SaveState>('idle');
  const error = shallowRef<ApiError | null>(null);
  let version = 0;
  let timer: ReturnType<typeof setTimeout> | undefined;

  // Whether `source` changed while the last write was running.
  let sourceChanged = false;

  const value = computed(() => (pending.value === null ? source() : pending.value.value));

  // Fresh data from the forge replaces what was set, once the write is over.
  watch(source, () => {
    if (state.value === 'saving') sourceChanged = true;
    else pending.value = null;
  });

  function settle(next: 'saved' | 'failed'): void {
    state.value = next;
    clearTimeout(timer);
    timer = setTimeout(() => (state.value = 'idle'), SAVE_FEEDBACK_MS);
  }

  async function set(next: T): Promise<void> {
    if (Object.is(next, value.value)) return;
    const current = ++version;
    pending.value = { value: next };
    sourceChanged = false;
    error.value = null;
    clearTimeout(timer);
    state.value = 'saving';
    try {
      await save(next);
    } catch (failure) {
      if (current !== version) return;
      pending.value = null;
      error.value = ApiError.from(failure);
      settle('failed');
      return;
    }
    if (current !== version) return;
    // The forge may answer the value in another form (a login with another case): show its own.
    if (sourceChanged || Object.is(source(), next)) pending.value = null;
    settle('saved');
  }

  onBeforeUnmount(() => clearTimeout(timer));

  return { value, state, error, set };
}
