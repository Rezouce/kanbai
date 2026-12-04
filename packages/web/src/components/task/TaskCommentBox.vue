<script setup lang="ts">
import { ref } from 'vue';
import { useApi } from '../../composables/useApi.js';
import { isBlank } from '../../markdown/dod.js';
import MarkdownEditor from '../markdown/MarkdownEditor.vue';
import AppButton from '../ui/AppButton.vue';
import ErrorBanner from '../ui/ErrorBanner.vue';
import { taskEndpoint, taskParam, type TaskBody, type TaskDetail } from './task.js';

/** Posts a Markdown comment on the issue, exactly as written. */
const props = defineProps<{ task: TaskDetail }>();
const emit = defineEmits<{ updated: [body: TaskBody] }>();

const { send, loading, error } = useApi();
const text = ref('');

async function post(): Promise<void> {
  const body = text.value;
  try {
    const result = await send((api) =>
      taskEndpoint(api).comments.$post({ param: taskParam(props.task), json: { body } }),
    );
    text.value = '';
    emit('updated', result);
  } catch {
    // Shown by the error banner; the text stays.
  }
}
</script>

<template>
  <form class="flex flex-col gap-2" data-testid="comment-box" @submit.prevent="post">
    <MarkdownEditor
      v-model="text"
      label="New comment"
      placeholder="Write a comment (Markdown)"
      :rows="4"
      :base-url="task.url"
      :uploads-url="task.uploadsUrl ?? undefined"
      :disabled="loading"
    />
    <ErrorBanner v-if="error" :error="error" title="The comment was not posted." />
    <div class="flex justify-end">
      <AppButton
        type="submit"
        variant="primary"
        :disabled="loading || isBlank(text)"
        data-testid="comment-post"
      >
        Comment
      </AppButton>
    </div>
  </form>
</template>
