import { inject, onBeforeUnmount, onMounted, provide, type InjectionKey } from 'vue';
import { useRouter } from 'vue-router';

/** Question asked before what the user typed is thrown away. */
export const DISCARD_QUESTION = 'Discard what you typed? It has not been saved.';

/** The forms of the current screen that hold input not saved yet. */
interface UnsavedChanges {
  readonly sources: Set<() => boolean>;
}

const KEY: InjectionKey<UnsavedChanges> = Symbol('unsaved-changes');

function hasUnsaved(state: UnsavedChanges): boolean {
  return [...state.sources].some((dirty) => dirty());
}

function confirmDiscard(state: UnsavedChanges | undefined): boolean {
  if (state === undefined || !hasUnsaved(state)) return true;
  return window.confirm(DISCARD_QUESTION);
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
    if (!hasUnsaved(state)) return;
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
 * Without the shell (a component mounted on its own), nothing asks.
 */
export function useUnsavedChanges(dirty: () => boolean): void {
  const state = inject(KEY, undefined);
  if (state === undefined) return;
  state.sources.add(dirty);
  onBeforeUnmount(() => state.sources.delete(dirty));
}

/**
 * Asks before an action that throws away unsaved input (Refresh mounts the screen again).
 * Returns true when there is nothing to lose or the user agreed.
 */
export function useConfirmDiscard(): () => boolean {
  const state = inject(KEY, undefined);
  return () => confirmDiscard(state);
}
