import {
  inject,
  onBeforeUnmount,
  onMounted,
  provide,
  ref,
  watch,
  type InjectionKey,
  type Ref,
} from 'vue';
import { START_LOCATION, useRoute, useRouter } from 'vue-router';
import { z } from 'zod';

/** Question asked before what the user typed is thrown away. */
export const DISCARD_QUESTION = 'Discard what you typed? It has not been saved.';

/** Input of a form not saved yet. */
interface UnsavedSource {
  readonly dirty: () => boolean;
  /** The input lives in `useKeptState`, so Refresh and a reload of the tab do not lose it. */
  readonly keptOnRefresh: boolean;
}

/** The forms of the current screen that hold input not saved yet. */
interface UnsavedChanges {
  readonly sources: Set<UnsavedSource>;
  /** State of the current screen that Refresh keeps (`useKeptState`), by key. */
  readonly kept: Map<string, Ref<unknown>>;
}

const KEY: InjectionKey<UnsavedChanges> = Symbol('unsaved-changes');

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

function hasUnsaved(state: UnsavedChanges, refresh: boolean): boolean {
  return [...state.sources].some((source) => !(refresh && source.keptOnRefresh) && source.dirty());
}

function confirmDiscard(state: UnsavedChanges | undefined, refresh = false): boolean {
  if (state === undefined || !hasUnsaved(state, refresh)) return true;
  return window.confirm(DISCARD_QUESTION);
}

/**
 * Set up by the shell: asks before leaving a screen for another path, and makes the browser ask
 * before closing or reloading the tab, while a form says it holds unsaved input. A change of the
 * query only (the filters of a screen) keeps the screen, so it does not ask.
 */
export function provideUnsavedChanges(): void {
  const state: UnsavedChanges = { sources: new Set(), kept: new Map() };
  provide(KEY, state);
  const router = useRouter();
  const removeGuard = router.beforeEach((to, from) =>
    to.path === from.path ? true : confirmDiscard(state),
  );
  // The kept state belongs to a screen: another path starts from scratch. The first navigation
  // of a reloaded tab keeps what was saved; a saved state names its path, so another screen
  // ignores it.
  const removeHook = router.afterEach((to, from, failure) => {
    if (failure !== undefined || to.path === from.path || from === START_LOCATION) return;
    state.kept.clear();
    clearSession();
  });
  function onBeforeUnload(event: BeforeUnloadEvent): void {
    // A reload keeps the input of `useKeptState`, saved in the tab.
    if (!hasUnsaved(state, true)) return;
    event.preventDefault();
    // Older browsers ask only when a return value is set.
    event.returnValue = '';
  }
  onMounted(() => window.addEventListener('beforeunload', onBeforeUnload));
  onBeforeUnmount(() => {
    removeGuard();
    removeHook();
    window.removeEventListener('beforeunload', onBeforeUnload);
  });
}

/**
 * Declares input a form would lose: `dirty` says whether it holds something typed and not saved.
 * With `keptOnRefresh`, the input is in `useKeptState` and only leaving the screen asks.
 * Without the shell (a component mounted on its own), nothing asks.
 */
export function useUnsavedChanges(
  dirty: () => boolean,
  options: { keptOnRefresh?: boolean } = {},
): void {
  const state = inject(KEY, undefined);
  if (state === undefined) return;
  const source: UnsavedSource = { dirty, keptOnRefresh: options.keptOnRefresh ?? false };
  state.sources.add(source);
  onBeforeUnmount(() => state.sources.delete(source));
}

/**
 * A state of the current screen that Refresh and a reload of the tab keep: the screen mounted
 * again gets the same ref for the same key, and the value is saved in `sessionStorage` with the
 * path of the screen, read back through `read` after a reload (undefined when it cannot be).
 * Leaving for another path drops it. Without the shell, a plain ref. When the storage is
 * blocked, only Refresh keeps it.
 */
export function useKeptState<T>(
  key: string,
  initial: () => T,
  read: (saved: unknown) => T | undefined,
): Ref<T> {
  const state = inject(KEY, undefined);
  if (state === undefined) return ref(initial()) as Ref<T>;
  const path = useRoute().path;
  const storageKey = `${SESSION_PREFIX}${key}`;
  let kept = state.kept.get(key) as Ref<T> | undefined;
  if (kept === undefined) {
    kept = ref(readSaved(storageKey, path, read) ?? initial()) as Ref<T>;
    state.kept.set(key, kept);
  }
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

/**
 * Asks before an action that throws away unsaved input. `refresh` is for Refresh, which mounts
 * the screen again and keeps what `useKeptState` holds. Returns true when there is nothing to
 * lose or the user agreed.
 */
export function useConfirmDiscard(options: { refresh?: boolean } = {}): () => boolean {
  const state = inject(KEY, undefined);
  return () => confirmDiscard(state, options.refresh ?? false);
}
