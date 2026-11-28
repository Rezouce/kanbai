<script setup lang="ts">
import { computed, ref, watch } from 'vue';

/** Round avatar of a forge user: their picture, or their initials when it cannot be loaded. */
const props = withDefaults(
  defineProps<{
    user: { readonly login: string; readonly name: string | null; readonly avatarUrl: string };
    /** Shown in the tooltip, for users of several hosts. */
    host?: string | undefined;
    size?: number;
  }>(),
  { host: undefined, size: 32 },
);

const failed = ref(false);
watch(
  () => props.user.avatarUrl,
  () => (failed.value = false),
);

const initials = computed(() => {
  const words = (props.user.name ?? props.user.login).split(/[\s._-]+/).filter((w) => w !== '');
  return words
    .slice(0, 2)
    .map((word) => word[0]?.toUpperCase() ?? '')
    .join('');
});
const label = computed(() => {
  const who =
    props.user.name === null ? props.user.login : `${props.user.name} (${props.user.login})`;
  return props.host === undefined ? who : `${who} on ${props.host}`;
});
</script>

<template>
  <span
    class="inline-flex flex-none items-center justify-center overflow-hidden rounded-full bg-tint-blue-bg text-xs font-semibold text-tint-blue-fg"
    :style="{ width: `${size}px`, height: `${size}px` }"
    :title="label"
    role="img"
    :aria-label="label"
  >
    <img
      v-if="!failed && user.avatarUrl"
      :src="user.avatarUrl"
      alt=""
      class="size-full object-cover"
      @error="failed = true"
    />
    <template v-else>{{ initials }}</template>
  </span>
</template>
