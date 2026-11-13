<script setup lang="ts">
import { computed } from 'vue'

/**
 * TASK 151: the avatar and the name of a developer, used wherever a developer is shown. The avatar URL
 * comes from the API (versioned with ?v=) and is used as is. Without avatar, the initials are shown.
 */
const props = defineProps<{
  developer: { id?: number; name: string; avatar: string | null }
}>()

const initials = computed(() =>
  props.developer.name
    .split(/\s+/)
    .filter((word) => word !== '')
    .slice(0, 2)
    .map((word) => Array.from(word)[0].toUpperCase())
    .join(''),
)
</script>

<template>
  <span class="developer-badge" data-testid="developer-badge">
    <img
      v-if="developer.avatar"
      class="developer-badge__avatar"
      data-testid="developer-badge-avatar"
      :src="developer.avatar"
      alt=""
      width="24"
      height="24"
    />
    <span v-else class="developer-badge__avatar developer-badge__initials" data-testid="developer-badge-initials" aria-hidden="true">{{ initials }}</span>
    <span data-testid="developer-badge-name">{{ developer.name }}</span>
  </span>
</template>

<style scoped>
.developer-badge {
  display: inline-flex;
  align-items: center;
  gap: 0.35em;
}
.developer-badge__avatar {
  width: 24px;
  height: 24px;
  border-radius: 50%;
  object-fit: cover;
}
.developer-badge__initials {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: #d9d9d9;
  font-size: 0.7em;
  font-weight: 600;
}
</style>
