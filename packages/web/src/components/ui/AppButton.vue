<script setup lang="ts">
import { computed } from 'vue';
import AppIcon from './AppIcon.vue';
import type { IconName } from './icons.js';

/** Button of the v1 look. `default` is outlined, `primary` filled with the accent color. */
const props = withDefaults(
  defineProps<{
    variant?: 'default' | 'primary' | 'ghost' | 'danger';
    size?: 'md' | 'sm';
    type?: 'button' | 'submit' | 'reset';
    icon?: IconName | undefined;
    disabled?: boolean;
  }>(),
  { variant: 'default', size: 'md', type: 'button', icon: undefined, disabled: false },
);

const VARIANTS = {
  default: 'border-border-strong bg-surface text-text enabled:hover:bg-surface-hover',
  primary: 'border-accent bg-accent text-on-accent enabled:hover:bg-accent-hover',
  ghost: 'border-transparent bg-transparent text-text enabled:hover:bg-surface-hover',
  danger: 'border-danger-border bg-surface text-danger-text enabled:hover:bg-danger-soft',
} as const;

const SIZES = {
  md: 'min-h-8 px-3 text-[13px]',
  sm: 'min-h-6.5 px-2 text-xs',
} as const;

const classes = computed(() => [VARIANTS[props.variant], SIZES[props.size]]);
</script>

<template>
  <button
    :type="type"
    :disabled="disabled"
    class="inline-flex cursor-pointer items-center justify-center gap-1.5 rounded-control border font-medium transition-colors duration-100 enabled:active:scale-[0.98] disabled:cursor-not-allowed disabled:opacity-50"
    :class="classes"
  >
    <AppIcon v-if="icon" :name="icon" />
    <slot />
  </button>
</template>
