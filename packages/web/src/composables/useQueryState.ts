import { computed, watch, type WritableComputedRef } from 'vue';
import { useRoute, useRouter, type LocationQuery, type LocationQueryRaw } from 'vue-router';

export interface QueryStateOptions<T> {
  /** The state the URL query holds. */
  readonly read: (query: LocationQuery) => T;
  /** The whole URL query for a new state: it replaces the current one. */
  readonly write: (value: T) => LocationQueryRaw;
  /** Called when the URL query changes (a new state, the back button, a link). */
  readonly onChange?: (() => void) | undefined;
}

/**
 * A state kept in the URL query, so that a filtered screen can be shared, reloaded and navigated
 * with the back button. Setting it replaces the history entry.
 */
export function useQueryState<T>(options: QueryStateOptions<T>): WritableComputedRef<T> {
  const route = useRoute();
  const router = useRouter();
  const { onChange } = options;
  if (onChange !== undefined) {
    watch(
      () => route.query,
      () => onChange(),
    );
  }
  return computed<T>({
    get: () => options.read(route.query),
    set: (next) => void router.replace({ query: options.write(next) }),
  });
}
