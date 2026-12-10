import { inject, onBeforeUnmount, onMounted, provide, type InjectionKey } from 'vue';
import { useRouter } from 'vue-router';

/** Question asked before what the user typed is thrown away. */
export const DISCARD_QUESTION = 'Discard what you typed? It has not been saved.';

/** Input of a form not saved yet. */
interface UnsavedSource {
  readonly dirty: () => boolean;
  /** The input lives in `useKeptState`, so Refresh and a reload of the tab do not lose it. */
  readonly keptOnRefresh: boolean;
  /** Question asked before it is thrown away. */
  readonly question: string;
}

/** The forms of the current screen that hold input not saved yet. */
interface UnsavedChanges {
  readonly sources: Set<UnsavedSource>;
}

const KEY: InjectionKey<UnsavedChanges> = Symbol('unsaved-changes');

/** The first source that would lose input, if any. */
function unsaved(state: UnsavedChanges, refresh: boolean): UnsavedSource | undefined {
  return [...state.sources].find((source) => !(refresh && source.keptOnRefresh) && source.dirty());
}

function confirmDiscard(state: UnsavedChanges | undefined, refresh = false): boolean {
  const source = state === undefined ? undefined : unsaved(state, refresh);
  return source === undefined || window.confirm(source.question);
}

/**
 * Set up by the shell: asks before leaving a screen for another path, and makes the browser ask
 * before closing or reloading the tab, while a form says it holds unsaved input. A change of the
 * query only (the filters of a screen) keeps the screen, so it does not ask.
 */
export function provideUnsavedChanges(): void {
  const state: UnsavedChanges = { sources: new Set() };
  provide(KEY, state);
  const router = useRouter();
  const removeGuard = router.beforeEach((to, from) =>
    to.path === from.path ? true : confirmDiscard(state),
  );
  function onBeforeUnload(event: BeforeUnloadEvent): void {
    // A reload keeps the input of `useKeptState`, saved in the tab.
    if (unsaved(state, true) === undefined) return;
    event.preventDefault();
    // Older browsers ask only when a return value is set.
    event.returnValue = '';
  }
  onMounted(() => window.addEventListener('beforeunload', onBeforeUnload));
  onBeforeUnmount(() => {
    removeGuard();
    window.removeEventListener('beforeunload', onBeforeUnload);
  });
}

/**
 * Declares input a form would lose: `dirty` says whether it holds something typed and not saved.
 * With `keptOnRefresh`, the input is in `useKeptState` and only leaving the screen asks.
 * `question` replaces the default one (`DISCARD_QUESTION`), for input that is not typed text.
 * Without the shell (a component mounted on its own), nothing asks.
 */
export function useUnsavedChanges(
  dirty: () => boolean,
  options: { keptOnRefresh?: boolean; question?: string } = {},
): void {
  const state = inject(KEY, undefined);
  if (state === undefined) return;
  const source: UnsavedSource = {
    dirty,
    keptOnRefresh: options.keptOnRefresh ?? false,
    question: options.question ?? DISCARD_QUESTION,
  };
  state.sources.add(source);
  onBeforeUnmount(() => state.sources.delete(source));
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
