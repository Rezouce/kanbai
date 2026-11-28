<script setup lang="ts">
import { nextTick, ref, useId } from 'vue';
import MarkdownView from './MarkdownView.vue';

/**
 * Markdown textarea with Write and Preview tabs. The text is emitted exactly as typed: no trim,
 * no reformatting. The textarea stays mounted while the preview shows, so switching tabs keeps
 * the text, the cursor and the undo history.
 */
withDefaults(
  defineProps<{
    /** Accessible name of the textarea. */
    label: string;
    placeholder?: string;
    rows?: number;
    disabled?: boolean;
    /** Web URL of the repository, for relative links and images in the preview. */
    baseUrl?: string | undefined;
  }>(),
  { placeholder: '', rows: 6, disabled: false, baseUrl: undefined },
);
const model = defineModel<string>({ required: true });

type Tab = 'write' | 'preview';
const TABS: readonly { id: Tab; label: string }[] = [
  { id: 'write', label: 'Write' },
  { id: 'preview', label: 'Preview' },
];

const tab = ref<Tab>('write');
const id = useId();
const tabButtons = ref<HTMLButtonElement[]>([]);
const textarea = ref<HTMLTextAreaElement | null>(null);

function select(next: Tab): void {
  tab.value = next;
  if (next === 'write') void nextTick(() => textarea.value?.focus());
}

/** Arrow keys move between the tabs, as in a WAI-ARIA tab list. */
function onTabKeydown(event: KeyboardEvent): void {
  if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
  event.preventDefault();
  const index = TABS.findIndex((item) => item.id === tab.value);
  const next =
    event.key === 'Home'
      ? 0
      : event.key === 'End'
        ? TABS.length - 1
        : (index + (event.key === 'ArrowRight' ? 1 : -1) + TABS.length) % TABS.length;
  tab.value = TABS[next]?.id ?? 'write';
  tabButtons.value[next]?.focus();
}

function onInput(event: Event): void {
  model.value = (event.target as HTMLTextAreaElement).value;
}
</script>

<template>
  <div class="overflow-hidden rounded-control border border-border-strong bg-surface">
    <div
      role="tablist"
      class="flex gap-1 border-b border-border bg-surface-muted px-1.5 pt-1.5"
      :aria-label="`${label}: editor mode`"
    >
      <button
        v-for="item in TABS"
        :id="`${id}-${item.id}-tab`"
        ref="tabButtons"
        :key="item.id"
        type="button"
        role="tab"
        :aria-selected="tab === item.id"
        :aria-controls="`${id}-${item.id}-panel`"
        :tabindex="tab === item.id ? 0 : -1"
        :data-testid="`markdown-tab-${item.id}`"
        class="-mb-px cursor-pointer rounded-t-control border border-b-0 px-3 py-1 text-[13px] font-medium"
        :class="
          tab === item.id
            ? 'border-border bg-surface text-text'
            : 'border-transparent bg-transparent text-text-secondary hover:text-text'
        "
        @click="select(item.id)"
        @keydown="onTabKeydown"
      >
        {{ item.label }}
      </button>
    </div>
    <div
      v-show="tab === 'write'"
      :id="`${id}-write-panel`"
      role="tabpanel"
      :aria-labelledby="`${id}-write-tab`"
    >
      <textarea
        ref="textarea"
        :value="model"
        :aria-label="label"
        :placeholder="placeholder"
        :rows="rows"
        :disabled="disabled"
        spellcheck="true"
        data-testid="markdown-input"
        class="block w-full resize-y border-0 bg-surface px-3 py-2 font-mono text-[13px] text-text placeholder:text-text-muted focus-visible:-outline-offset-2 disabled:opacity-50"
        @input="onInput"
      />
    </div>
    <div
      v-if="tab === 'preview'"
      :id="`${id}-preview-panel`"
      role="tabpanel"
      tabindex="0"
      :aria-labelledby="`${id}-preview-tab`"
      class="min-h-24 px-3 py-2"
      data-testid="markdown-preview"
    >
      <MarkdownView :source="model" :base-url="baseUrl" empty-text="Nothing to preview." />
    </div>
  </div>
</template>
