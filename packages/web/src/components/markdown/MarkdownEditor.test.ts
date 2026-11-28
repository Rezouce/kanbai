import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { ref } from 'vue';
import MarkdownEditor from './MarkdownEditor.vue';

/** Mounts the editor bound to a ref, as a parent using `v-model` would. */
function mountEditor(initial: string) {
  const value = ref(initial);
  const wrapper = mount(MarkdownEditor, {
    props: {
      label: 'Description',
      placeholder: 'Describe the task',
      modelValue: value.value,
      'onUpdate:modelValue': (next: string) => {
        value.value = next;
        void wrapper.setProps({ modelValue: next });
      },
    },
    attachTo: document.body,
  });
  return { wrapper, value };
}

const textarea = (wrapper: ReturnType<typeof mountEditor>['wrapper']) =>
  wrapper.get<HTMLTextAreaElement>('[data-testid="markdown-input"]');

describe('MarkdownEditor', () => {
  it('shows the text and the placeholder in the Write tab', () => {
    const { wrapper } = mountEditor('Initial');

    expect(textarea(wrapper).element.value).toBe('Initial');
    expect(textarea(wrapper).attributes('placeholder')).toBe('Describe the task');
    expect(textarea(wrapper).attributes('aria-label')).toBe('Description');
    expect(wrapper.get('[data-testid="markdown-tab-write"]').attributes('aria-selected')).toBe(
      'true',
    );
    wrapper.unmount();
  });

  it('emits the text exactly as typed, without trimming or reformatting', async () => {
    const { wrapper, value } = mountEditor('');
    const typed = '  **Bold**  \n\n\t- [ ] item  \n\n';

    await textarea(wrapper).setValue(typed);

    expect(value.value).toBe(typed);
    wrapper.unmount();
  });

  it('keeps the text when switching to Preview and back', async () => {
    const { wrapper, value } = mountEditor('');
    await textarea(wrapper).setValue('# Title\n\n- [x] done');

    await wrapper.get('[data-testid="markdown-tab-preview"]').trigger('click');
    const preview = wrapper.get('[data-testid="markdown-preview"]');
    expect(preview.get('h1').text()).toBe('Title');
    expect(preview.get<HTMLInputElement>('input[type="checkbox"]').element.checked).toBe(true);
    expect(textarea(wrapper).isVisible()).toBe(false);

    await wrapper.get('[data-testid="markdown-tab-write"]').trigger('click');
    expect(wrapper.find('[data-testid="markdown-preview"]').exists()).toBe(false);
    expect(textarea(wrapper).isVisible()).toBe(true);
    expect(textarea(wrapper).element.value).toBe('# Title\n\n- [x] done');
    expect(value.value).toBe('# Title\n\n- [x] done');
    wrapper.unmount();
  });

  it('says when there is nothing to preview', async () => {
    const { wrapper } = mountEditor('   ');

    await wrapper.get('[data-testid="markdown-tab-preview"]').trigger('click');

    expect(wrapper.get('[data-testid="markdown-preview"]').text()).toBe('Nothing to preview.');
    wrapper.unmount();
  });

  it('moves between tabs with the arrow keys', async () => {
    const { wrapper } = mountEditor('text');
    const write = wrapper.get('[data-testid="markdown-tab-write"]');

    await write.trigger('keydown', { key: 'ArrowRight' });

    const preview = wrapper.get('[data-testid="markdown-tab-preview"]');
    expect(preview.attributes('aria-selected')).toBe('true');
    expect(document.activeElement).toBe(preview.element);
    await preview.trigger('keydown', { key: 'ArrowRight' });
    expect(write.attributes('aria-selected')).toBe('true');
    wrapper.unmount();
  });
});
