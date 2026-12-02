<script setup lang="ts">
import { ref, watch } from 'vue';
import { ApiError } from '../../api.js';
import { useApi } from '../../composables/useApi.js';
import AppButton from '../ui/AppButton.vue';
import {
  reportFiltersToQuery,
  sprintEndpoint,
  type ExportColumn,
  type ReportFilters,
} from './sprints.js';

/**
 * "Copy for Confluence": puts the meeting report on the clipboard as an HTML table, with the
 * filters and the sort of the screen. Pasted in a Confluence page (Cloud or Data Center), it
 * becomes a native table. Plain text targets get the same table, tab-separated.
 */
const props = defineProps<{
  number: number;
  filters: ReportFilters;
  sort: { column: ExportColumn; descending: boolean } | null;
  disabled?: boolean;
}>();

const { send, loading } = useApi();
const status = ref<'idle' | 'copied' | 'failed'>('idle');
const failure = ref('');

watch(
  () => [props.number, props.filters, props.sort],
  () => {
    status.value = 'idle';
  },
);

async function exportHtml(): Promise<string> {
  const body = await send((api) =>
    sprintEndpoint(api).report.confluence.$get({
      param: { number: String(props.number) },
      query: {
        ...reportFiltersToQuery(props.filters),
        ...(props.sort === null
          ? {}
          : { sort: props.sort.column, order: props.sort.descending ? 'desc' : 'asc' }),
      },
    }),
  );
  return body.html;
}

/** The table as text: one line per row, cells separated by tabs. */
function tableText(html: string): string {
  const table = new DOMParser().parseFromString(html, 'text/html');
  // A line break of a comment reads as a space, not as two words stuck together.
  for (const lineBreak of table.querySelectorAll('br')) lineBreak.replaceWith(' ');
  return [...table.querySelectorAll('tr')]
    .map((row) =>
      [...row.querySelectorAll('th, td')]
        .map((cell) =>
          [...cell.childNodes]
            .map((node) => node.textContent ?? '')
            .join(' ')
            .replace(/\s+/g, ' ')
            .trim(),
        )
        .join('\t'),
    )
    .join('\n');
}

async function copy(): Promise<void> {
  status.value = 'idle';
  // The clipboard write starts in the click, the content follows: browsers that require a user
  // gesture (Safari) keep it while the report is read.
  const html = exportHtml();
  try {
    if (typeof ClipboardItem === 'undefined') throw new Error('No ClipboardItem');
    await navigator.clipboard.write([
      new ClipboardItem({
        'text/html': html.then((text) => new Blob([text], { type: 'text/html' })),
        'text/plain': html.then((text) => new Blob([tableText(text)], { type: 'text/plain' })),
      }),
    ]);
    status.value = 'copied';
  } catch (error) {
    const apiError = await html.then(
      () => null,
      (reason: unknown) => ApiError.from(reason),
    );
    failure.value =
      apiError?.message ??
      (error instanceof Error && error.name === 'NotAllowedError'
        ? 'The browser refused the clipboard.'
        : 'The clipboard is not available in this browser.');
    status.value = 'failed';
  }
}
</script>

<template>
  <span class="inline-flex items-center gap-2">
    <span
      class="text-xs"
      :class="status === 'failed' ? 'text-danger-text' : 'text-success-text'"
      role="status"
      data-testid="confluence-status"
    >
      <template v-if="status === 'copied'">Copied: paste it in a Confluence page.</template>
      <template v-else-if="status === 'failed'">{{ failure }}</template>
    </span>
    <AppButton
      size="sm"
      class="whitespace-nowrap"
      icon="copy"
      :disabled="disabled || loading"
      data-testid="confluence-copy"
      @click="copy"
      >Copy for Confluence</AppButton
    >
  </span>
</template>
