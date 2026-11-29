<script setup lang="ts">
import { PILL_TONES, type PillTone as Tone } from './pill.js';

/** Small rounded label. The tints are the v1 pill colors (types, priorities, statuses…). */
export type PillTone = Tone;

withDefaults(defineProps<{ tone?: PillTone }>(), { tone: 'neutral' });
</script>

<template>
  <span
    class="inline-flex items-center gap-1 rounded-full px-2 text-[11px] leading-4.5 font-medium whitespace-nowrap"
    :class="PILL_TONES[tone]"
    :data-tone="tone"
  >
    <slot />
  </span>
</template>
