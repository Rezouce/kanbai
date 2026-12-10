<script setup lang="ts">
import AppIcon from './AppIcon.vue';

/**
 * A link to a page of a forge (an issue, a repository), opened in a new tab: the forge's icon,
 * the slot, then the external link icon, in the accent colour. Classes, title and aria-label given
 * by the caller are added to the link.
 */
withDefaults(defineProps<{ href: string; forge: 'github' | 'gitlab'; iconSize?: number }>(), {
  iconSize: 13,
});
</script>

<template>
  <a
    :href="href"
    target="_blank"
    rel="noopener noreferrer"
    class="inline-flex items-center gap-1 text-accent-text no-underline hover:underline"
  >
    <AppIcon :name="forge" :size="iconSize" />
    <slot />
    <AppIcon name="external" :size="iconSize" />
  </a>
</template>
