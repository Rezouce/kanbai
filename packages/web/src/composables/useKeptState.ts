import { inject, onBeforeUnmount, provide, ref, watch, type InjectionKey, type Ref } from 'vue';
import { START_LOCATION, useRoute, useRouter } from 'vue-router';
import { z } from 'zod';

/** State of the current screen that Refresh and a reload of the tab keep, by key. */
type KeptStore = Map<string, Ref<unknown>>;

const KEY: InjectionKey<KeptStore> = Symbol('kept-state');

/** Prefix of the `sessionStorage` keys of `useKeptState`. */
const SESSION_PREFIX = 'kanbai:kept:';

/** What `useKeptState` saves: the value and the path of the screen it belongs to. */
const savedSchema = z.object({ path: z.string(), value: z.unknown() });

/** Removes every kept state saved in the tab. The storage may be unavailable: nothing to do. */
function clearSession(): void {
  try {
    const keys = Array.from({ length: sessionStorage.length }, (_, index) =>
      sessionStorage.key(index),
    );
    for (const key of keys) if (key?.startsWith(SESSION_PREFIX)) sessionStorage.removeItem(key);
  } catch {
    // Storage blocked: nothing was saved.
  }
}

/**
 * Set up by the shell: the kept state of the current screen. It is held in memory, so that
 * Refresh keeps it even when the browser blocks the storage, and saved in `sessionStorage` for a
 * reload of the tab. Leaving for another path drops it. The first navigation of a reloaded tab
 * keeps what was saved: a saved state names its path, so another screen ignores it.
 */
export function provideKeptState(): void {
  const store: KeptStore = new Map();
  provide(KEY, store);
  const removeHook = useRouter().afterEach((to, from, failure) => {
    if (failure !== undefined || to.path === from.path || from === START_LOCATION) return;
    store.clear();
    clearSession();
  });
  onBeforeUnmount(removeHook);
}

/**
 * A state of the current screen that Refresh and a reload of the tab keep: the screen mounted
 * again gets the same ref for the same key. With `read`, the value is also saved in
 * `sessionStorage` with the path of the screen and validated on reload.
 * Without the shell, a plain ref.
 */
export function useKeptState<T>(
  key: string,
  initial: () => T,
  read?: (saved: unknown) => T | undefined,
): Ref<T> {
  const store = inject(KEY, undefined);
  if (store === undefined) return ref(initial()) as Ref<T>;
  const path = useRoute().path;
  const storageKey = `${SESSION_PREFIX}${key}`;
  let kept = store.get(key) as Ref<T> | undefined;
  if (kept === undefined) {
    const saved = read === undefined ? undefined : readSaved(storageKey, path, read);
    kept = ref(saved ?? initial()) as Ref<T>;
    store.set(key, kept);
  }
  if (read === undefined) return kept;
  watch(
    kept,
    (value) => {
      try {
        sessionStorage.setItem(storageKey, JSON.stringify({ path, value }));
      } catch {
        // Storage blocked or full: Refresh still keeps the value, a reload does not.
      }
    },
    { deep: true },
  );
  return kept;
}

/** The value saved for this screen, or undefined when none, another screen's, or unreadable. */
function readSaved<T>(
  storageKey: string,
  path: string,
  read: (saved: unknown) => T | undefined,
): T | undefined {
  try {
    const text = sessionStorage.getItem(storageKey);
    if (text === null) return undefined;
    const saved = savedSchema.safeParse(JSON.parse(text));
    if (!saved.success || saved.data.path !== path) return undefined;
    return read(saved.data.value);
  } catch {
    return undefined;
  }
}
