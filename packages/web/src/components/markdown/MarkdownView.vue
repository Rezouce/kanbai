<script setup lang="ts">
import { computed } from 'vue';
import { isBlank } from '../../markdown/dod.js';
import { renderMarkdown } from '../../markdown/render.js';

/** Markdown from the forge (description, comment), rendered and sanitized. */
const props = withDefaults(defineProps<{ source: string; emptyText?: string }>(), {
  emptyText: 'Nothing to show.',
});

const blank = computed(() => isBlank(props.source));
const html = computed(() => (blank.value ? '' : renderMarkdown(props.source)));
</script>

<template>
  <p v-if="blank" class="m-0 text-[13px] text-text-muted italic" data-testid="markdown-empty">
    {{ emptyText }}
  </p>
  <!-- eslint-disable-next-line vue/no-v-html -- sanitized by renderMarkdown. -->
  <div v-else class="markdown" data-testid="markdown-view" v-html="html" />
</template>
