import { computed, nextTick, ref, watch, type Ref, type WritableComputedRef } from 'vue';
import type { BacklogItem, SprintTasks } from './backlog.js';
import { withoutActiveSprint } from './sprint-actions.js';

export interface ListedTasksOptions {
  /** The backlog read, null until the first read answered. */
  readonly items: Ref<readonly BacklogItem[] | null>;
  /** Whether the tasks of the active sprint are hidden or shown (the URL query). */
  readonly sprintTasks: WritableComputedRef<SprintTasks>;
  /** The active sprint whose tasks can be hidden, null when none (or while planning). */
  readonly hidableSprint: Readonly<Ref<string | null>>;
  /** Number of the active sprint, null when none; undefined until the sprints are read. */
  readonly activeSprint: Readonly<Ref<number | null | undefined>>;
  /** Why the sprints cannot be read, null when they can. */
  readonly sprintsError: Readonly<Ref<unknown>>;
}

/**
 * The rows the Backlog lists: the backlog read without the tasks of the active sprint, unless
 * they are shown. The list waits for the sprints read while they are hidden, so that no row
 * shows and goes. Keeps the keyboard focus when a row it had leaves the list, and gives it to
 * the list that "Show them" brings.
 */
export function useListedTasks(options: ListedTasksOptions) {
  const { items, sprintTasks, hidableSprint, activeSprint, sprintsError } = options;

  /**
   * The tasks of the active sprint are to be hidden, but the sprints are not read yet: listing
   * the backlog now would show them, then take them away under the user's eyes. A failed read
   * hides nothing.
   */
  const waitingForSprint = computed(
    () =>
      sprintTasks.value === 'hidden' &&
      activeSprint.value === undefined &&
      sprintsError.value === null,
  );

  /** The rows listed, and how many tasks of the active sprint are hidden. Null while waiting. */
  const listed = computed(() => {
    if (items.value === null || waitingForSprint.value) return null;
    return withoutActiveSprint(
      items.value,
      sprintTasks.value === 'shown' ? null : hidableSprint.value,
    );
  });

  /** The list section and the list, to move the focus when the row that had it goes away. */
  const listSection = ref<HTMLElement | null>(null);
  const listElement = ref<HTMLElement | null>(null);

  /** "Show them" was pressed: the list gets the focus once it shows the sprint's tasks. */
  let focusListOnShow = false;

  function showSprintTasks(): void {
    focusListOnShow = true;
    sprintTasks.value = 'shown';
  }

  watch(
    listed,
    (now) => {
      if (!focusListOnShow || now === null || now.items.length === 0) return;
      focusListOnShow = false;
      listElement.value?.focus();
    },
    { flush: 'post' },
  );

  /** The row whose sprint menu opened last, and its place in the list. */
  let menuRow: { ref: string; index: number } | null = null;

  /** A row's sprint menu opens: remember the row, whose menu button will get the focus back. */
  function menuOpened(item: BacklogItem): void {
    menuRow = { ref: item.ref, index: listed.value?.items.indexOf(item) ?? 0 };
  }

  /**
   * A sprint change of the menu's row went through: `reload` reads the backlog again. When the
   * row left the list and the focus went with it, the focus goes to the row now at its place
   * (the one before it when it was the last), else to the empty state. A focus the user moved
   * elsewhere meanwhile stays where it is.
   */
  async function afterMenuChange(reload: () => Promise<void>): Promise<void> {
    const row = menuRow;
    await reload();
    if (row === null) return;
    await nextTick();
    const rows = listed.value?.items ?? [];
    if (rows.some((item) => item.ref === row.ref)) return;
    const focused = document.activeElement;
    if (focused !== null && focused !== document.body && focused.isConnected) return;
    const next = rows[Math.min(row.index, rows.length - 1)];
    const target =
      next === undefined
        ? (listSection.value?.querySelector<HTMLElement>(
            '[data-testid="backlog-empty-show-sprint"]',
          ) ?? listSection.value)
        : listSection.value?.querySelector<HTMLElement>(
            `[data-testid="backlog-row"][data-ref="${next.ref}"] [data-testid="row-menu"]`,
          );
    target?.focus();
  }

  return {
    waitingForSprint,
    listed,
    listSection,
    listElement,
    showSprintTasks,
    menuOpened,
    afterMenuChange,
  };
}
