import { mount, type VueWrapper } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { nextTick } from 'vue';
import type { DodCriterion } from '../../markdown/dod.js';
import DodEditor from './DodEditor.vue';

/** Mounts the editor bound to a value, as a parent using `v-model` would. */
function mountDod(initial: DodCriterion[]) {
  const state = { value: initial };
  const wrapper: VueWrapper = mount(DodEditor, {
    props: {
      modelValue: initial,
      'onUpdate:modelValue': (next: DodCriterion[]) => {
        state.value = next;
        void wrapper.setProps({ modelValue: next });
      },
    },
    attachTo: document.body,
  });
  return { wrapper, state };
}

const criteria = (...items: [string, boolean][]): DodCriterion[] =>
  items.map(([text, checked]) => ({ text, checked }));

const texts = (wrapper: VueWrapper) =>
  wrapper.findAll<HTMLInputElement>('[data-testid="dod-text"]').map((input) => input.element.value);

const button = (wrapper: VueWrapper, testId: string, row: number) =>
  wrapper.findAll(`[data-testid="${testId}"]`)[row]!;

describe('DodEditor', () => {
  it('adds a criterion at the end and focuses it', async () => {
    const { wrapper, state } = mountDod(criteria(['First', false]));

    await wrapper.get('[data-testid="dod-add"]').trigger('click');
    const inputs = wrapper.findAll<HTMLInputElement>('[data-testid="dod-text"]');
    expect(document.activeElement).toBe(inputs[1]!.element);
    await inputs[1]!.setValue('Second');

    expect(state.value).toEqual(criteria(['First', false], ['Second', false]));
    wrapper.unmount();
  });

  it('adds a criterion after the current one on Enter', async () => {
    const { wrapper, state } = mountDod(criteria(['First', false], ['Third', false]));

    await wrapper.findAll('[data-testid="dod-text"]')[0]!.trigger('keydown', { key: 'Enter' });
    await wrapper.findAll('[data-testid="dod-text"]')[1]!.setValue('Second');

    expect(state.value.map((item) => item.text)).toEqual(['First', 'Second', 'Third']);
    wrapper.unmount();
  });

  it('removes a criterion', async () => {
    const { wrapper, state } = mountDod(criteria(['A', false], ['B', true], ['C', false]));

    await button(wrapper, 'dod-remove', 1).trigger('click');

    expect(state.value).toEqual(criteria(['A', false], ['C', false]));
    expect(texts(wrapper)).toEqual(['A', 'C']);
    wrapper.unmount();
  });

  it('shows an empty state once every criterion is removed', async () => {
    const { wrapper, state } = mountDod(criteria(['Only', false]));

    await button(wrapper, 'dod-remove', 0).trigger('click');

    expect(state.value).toEqual([]);
    expect(wrapper.find('[data-testid="dod-empty"]').exists()).toBe(true);
    wrapper.unmount();
  });

  it('reorders criteria, keeping their checked state', async () => {
    const { wrapper, state } = mountDod(criteria(['A', false], ['B', true], ['C', false]));

    await button(wrapper, 'dod-up', 1).trigger('click');
    expect(state.value).toEqual(criteria(['B', true], ['A', false], ['C', false]));

    await button(wrapper, 'dod-down', 1).trigger('click');
    expect(state.value).toEqual(criteria(['B', true], ['C', false], ['A', false]));
    expect(texts(wrapper)).toEqual(['B', 'C', 'A']);

    wrapper.unmount();
  });

  it('cannot move the first criterion up or the last one down', () => {
    const { wrapper } = mountDod(criteria(['A', false], ['B', false]));

    expect(button(wrapper, 'dod-up', 0).attributes('disabled')).toBeDefined();
    expect(button(wrapper, 'dod-down', 1).attributes('disabled')).toBeDefined();
    expect(button(wrapper, 'dod-down', 0).attributes('disabled')).toBeUndefined();
    wrapper.unmount();
  });

  it('edits the text without changing the checked state', async () => {
    const { wrapper, state } = mountDod(criteria(['Tested', true]));

    await wrapper.get('[data-testid="dod-text"]').setValue('Tested on both forges');

    expect(state.value).toEqual(criteria(['Tested on both forges', true]));
    wrapper.unmount();
  });

  it('shows no checkbox, even for a checked criterion', () => {
    const { wrapper } = mountDod(criteria(['A', true], ['B', false]));

    expect(wrapper.find('input[type="checkbox"]').exists()).toBe(false);
    wrapper.unmount();
  });

  it('edits the criteria as raw Markdown, and back as a list', async () => {
    const { wrapper, state } = mountDod(criteria(['A', true], ['B', false]));

    await wrapper.get('[data-testid="dod-raw-toggle"]').trigger('click');
    const raw = wrapper.get<HTMLTextAreaElement>('[data-testid="markdown-input"]');
    expect(raw.element.value).toBe('- A\n- B');

    await raw.setValue('- A\n- B\n* [X] C\nD\n\n- [ ]  ');
    expect(state.value).toEqual(criteria(['A', true], ['B', false], ['C', false], ['D', false]));

    await wrapper.get('[data-testid="dod-raw-toggle"]').trigger('click');
    expect(texts(wrapper)).toEqual(['A', 'B', 'C', 'D']);
    wrapper.unmount();
  });

  it('follows a value replaced by the parent', async () => {
    const { wrapper } = mountDod(criteria(['A', false]));

    await wrapper.setProps({ modelValue: criteria(['X', false], ['Y', false]) });

    expect(texts(wrapper)).toEqual(['X', 'Y']);
    wrapper.unmount();
  });

  it('keeps the focus on a moved criterion, for the next move', async () => {
    const { wrapper } = mountDod(criteria(['A', false], ['B', false], ['C', false]));

    await button(wrapper, 'dod-up', 2).trigger('click');
    await nextTick();
    expect(document.activeElement).toBe(button(wrapper, 'dod-up', 1).element);

    await button(wrapper, 'dod-up', 1).trigger('click');
    await nextTick();
    // Already first: its Up button is disabled, so the focus goes to Down.
    expect(texts(wrapper)).toEqual(['C', 'A', 'B']);
    expect(document.activeElement).toBe(button(wrapper, 'dod-down', 0).element);
    wrapper.unmount();
  });

  it('does not add a criterion on the Enter that confirms an input method composition', async () => {
    const { wrapper, state } = mountDod(criteria(['日本', false]));

    const input = wrapper.get('[data-testid="dod-text"]');
    await input.trigger('keydown', { key: 'Enter', isComposing: true });
    // Safari: not flagged as composing, but with the composition key code.
    await input.trigger('keydown', { key: 'Enter', keyCode: 229 });

    expect(state.value).toEqual(criteria(['日本', false]));
    expect(texts(wrapper)).toEqual(['日本']);
    wrapper.unmount();
  });

  describe('keeps checked criteria checked while editing as Markdown', () => {
    async function editCheckedAC(...steps: string[]) {
      const { wrapper, state } = mountDod(criteria(['A', true], ['B', false], ['C', true]));
      await wrapper.get('[data-testid="dod-raw-toggle"]').trigger('click');
      for (const step of steps) {
        await wrapper.get('[data-testid="markdown-input"]').setValue(step);
      }
      wrapper.unmount();
      return state.value;
    }

    it.each<[string, string[], [string, boolean][]]>([
      [
        'a text edited',
        ['- A2\n- B\n- C', '- A2\n- B2\n- C'],
        [
          ['A2', true],
          ['B2', false],
          ['C', true],
        ],
      ],
      [
        'a text emptied then typed again',
        ['- \n- B\n- C', '- N\n- B\n- C', '- New\n- B\n- C'],
        [
          ['New', true],
          ['B', false],
          ['C', true],
        ],
      ],
      [
        'a line added before and one removed',
        ['\n- A\n- B\n- C', '- N\n- A\n- B\n- C', '- N\n- A\n- C'],
        [
          ['N', false],
          ['A', true],
          ['C', true],
        ],
      ],
      [
        'a line split in two',
        ['- A one two\n- B\n- C', '- A one\n- two\n- B\n- C'],
        [
          ['A one', true],
          ['two', false],
          ['B', false],
          ['C', true],
        ],
      ],
      [
        'a line cut then pasted on a new line',
        ['- B\n- C', '- B\n- C\n', '- B\n- C\n- A'],
        [
          ['B', false],
          ['C', true],
          ['A', true],
        ],
      ],
      [
        'everything deleted, then the deletion undone',
        ['', '- A\n- B\n- C'],
        [
          ['A', true],
          ['B', false],
          ['C', true],
        ],
      ],
      [
        'the lines pasted over in another order',
        ['- C\n- B\n- A'],
        [
          ['C', true],
          ['B', false],
          ['A', true],
        ],
      ],
      [
        'a new criterion whose text starts like a checked one',
        ['- A\n- B\n- C\n', '- A\n- B\n- C\n- A', '- A\n- B\n- C\n- All'],
        [
          ['A', true],
          ['B', false],
          ['C', true],
          ['All', false],
        ],
      ],
    ])('%s', async (_, steps, expected) => {
      expect(await editCheckedAC(...steps)).toEqual(criteria(...expected));
    });

    it.each<[string, string, [string, boolean][]]>([
      [
        'a new line and a new wording pasted over a checked criterion',
        '- Docs updated\n- Login works with SSO\n- Tests pass',
        [
          ['Docs updated', false],
          ['Login works with SSO', true],
          ['Tests pass', false],
        ],
      ],
      [
        'both criteria pasted over, reworded and in another order',
        '- All tests pass\n- The login works',
        [
          ['All tests pass', false],
          ['The login works', true],
        ],
      ],
    ])('%s', async (_, text, expected) => {
      const { wrapper, state } = mountDod(criteria(['Login works', true], ['Tests pass', false]));
      await wrapper.get('[data-testid="dod-raw-toggle"]').trigger('click');
      await wrapper.get('[data-testid="markdown-input"]').setValue(text);

      expect(state.value).toEqual(criteria(...expected));
      wrapper.unmount();
    });

    it('two criteria with the same text, one of them edited', async () => {
      const { wrapper, state } = mountDod(criteria(['A', true], ['A', false]));
      await wrapper.get('[data-testid="dod-raw-toggle"]').trigger('click');
      await wrapper.get('[data-testid="markdown-input"]').setValue('- A2\n- A');

      expect(state.value).toEqual(criteria(['A2', true], ['A', false]));
      wrapper.unmount();
    });
  });

  it('follows a value replaced by the parent while editing as Markdown', async () => {
    const { wrapper, state } = mountDod(criteria(['A', false]));
    await wrapper.get('[data-testid="dod-raw-toggle"]').trigger('click');

    await wrapper.setProps({ modelValue: criteria(['X', true]) });
    const raw = wrapper.get<HTMLTextAreaElement>('[data-testid="markdown-input"]');
    expect(raw.element.value).toBe('- X');

    await raw.setValue('- X\n- Y');
    expect(state.value).toEqual(criteria(['X', true], ['Y', false]));
    wrapper.unmount();
  });
});
