import { inject, onBeforeUnmount, onMounted, provide, type InjectionKey } from 'vue';
import { useRouter, type LocationQuery } from 'vue-router';

/** Question asked before what the user typed is thrown away. */
export const DISCARD_QUESTION = 'Discard what you typed? It has not been saved.';

/** Input of a form not saved yet. */
interface UnsavedSource {
  readonly dirty: () => boolean;
  /** The input lives in `useKeptState`, so Refresh and a reload of the tab do not lose it. */
  readonly keptOnRefresh: boolean;
  /** Question asked before it is thrown away. */
  readonly question: string;
  /** Which same-screen query changes discard this input. */
  readonly discardOnQueryChange?: (query: LocationQuery) => boolean;
}

/** The forms of the current screen that hold input not saved yet. */
interface UnsavedChanges {
  readonly sources: Set<UnsavedSource>;
}

const KEY: InjectionKey<UnsavedChanges> = Symbol('unsaved-changes');

/** The first source that would lose input, if any. */
function unsaved(
  state: UnsavedChanges | undefined,
  applies: (source: UnsavedSource) => boolean,
): UnsavedSource | undefined {
  if (state === undefined) return undefined;
  return [...state.sources].find((source) => applies(source) && source.dirty());
}

function confirmDiscard(source: UnsavedSource | undefined): boolean {
  return source === undefined || window.confirm(source.question);
}

/**
 * Set up by the shell: asks before leaving a screen for another path, and makes the browser ask
 * before closing or reloading the tab, while a form says it holds unsaved input. A change of the
 * query only asks sources that declare it would discard their input.
 */
export function provideUnsavedChanges(): void {
  const state: UnsavedChanges = { sources: new Set() };
  provide(KEY, state);
  const router = useRouter();
  const removeGuard = router.beforeEach((to, from) =>
    confirmDiscard(
      unsaved(
        state,
        (source) => to.path !== from.path || source.discardOnQueryChange?.(to.query) === true,
      ),
    ),
  );
  function onBeforeUnload(event: BeforeUnloadEvent): void {
    // A reload keeps the input of `useKeptState`, saved in the tab.
    if (unsaved(state, (source) => !source.keptOnRefresh) === undefined) return;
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
 * With `keptOnRefresh`, Refresh and a reload keep the input.
 * With `discardOnQueryChange`, a matching query asks before discarding input on the same screen.
 * `question` replaces the default one (`DISCARD_QUESTION`), for input that is not typed text.
 * Without the shell (a component mounted on its own), nothing asks.
 */
export function useUnsavedChanges(
  dirty: () => boolean,
  options: {
    keptOnRefresh?: boolean;
    question?: string;
    discardOnQueryChange?: (query: LocationQuery) => boolean;
  } = {},
): void {
  const state = inject(KEY, undefined);
  if (state === undefined) return;
  const source: UnsavedSource = {
    ...options,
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
  return () =>
    confirmDiscard(unsaved(state, (source) => !options.refresh || !source.keptOnRefresh));
}
