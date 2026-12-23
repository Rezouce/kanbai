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

  describe('the checked state while editing as Markdown', () => {
    const OPENED: [string, boolean][] = [
      ['Login works', true],
      ['Docs updated', false],
      ['Tests pass', true],
    ];

    async function typeInMarkdown(opened: [string, boolean][], ...texts: string[]) {
      const { wrapper, state } = mountDod(criteria(...opened));
      await wrapper.get('[data-testid="dod-raw-toggle"]').trigger('click');
      for (const text of texts) {
        await wrapper.get('[data-testid="markdown-input"]').setValue(text);
      }
      wrapper.unmount();
      return state.value.map(({ text, checked }) => `[${checked ? 'x' : ' '}] ${text}`);
    }

    it.each<[string, string[], string[]]>([
      [
        'stays on a criterion moved, and on those around a line added and a line removed',
        ['- Logs written\n- Tests pass\n- Login works'],
        ['[ ] Logs written', '[x] Tests pass', '[x] Login works'],
      ],
      [
        'is lost by a criterion reworded, even slightly',
        ['- The LOGIN works with SSO\n- Docs updated\n- Tests pas'],
        ['[ ] The LOGIN works with SSO', '[ ] Docs updated', '[ ] Tests pas'],
      ],
      [
        'does not go to an unrelated criterion typed in place of a checked one',
        ['- The API is documented\n- Docs updated\n- Tests pass'],
        ['[ ] The API is documented', '[ ] Docs updated', '[x] Tests pass'],
      ],
      [
        'comes back when a deletion is undone',
        ['', '- Login works\n- Docs updated\n- Tests pass'],
        ['[x] Login works', '[ ] Docs updated', '[x] Tests pass'],
      ],
      [
        'comes back when a reworded criterion gets its text back',
        [
          '- Login works with SSO\n- Docs updated\n- Tests pass',
          '- Login works\n- Docs updated\n- Tests pass',
        ],
        ['[x] Login works', '[ ] Docs updated', '[x] Tests pass'],
      ],
      [
        'follows a criterion cut, then pasted over another one',
        ['- Docs updated\n- Tests pass', '- Login works\n- Tests pass'],
        ['[x] Login works', '[x] Tests pass'],
      ],
      [
        'does not stay on the emptied line of a criterion moved elsewhere',
        [
          '- \n- Docs updated\n- Tests pass\n- Login works',
          '- Audit log\n- Docs updated\n- Tests pass\n- Login works',
        ],
        ['[ ] Audit log', '[ ] Docs updated', '[x] Tests pass', '[x] Login works'],
      ],
      [
        'does not go to a variant added next to its criterion',
        ['- Login works with SSO\n- Login works\n- Docs updated\n- Tests pass'],
        ['[ ] Login works with SSO', '[x] Login works', '[ ] Docs updated', '[x] Tests pass'],
      ],
      [
        'stays on one line only when a checked criterion is moved and duplicated',
        ['- Docs updated\n- Tests pass\n- Tests pass'],
        ['[ ] Docs updated', '[x] Tests pass', '[ ] Tests pass'],
      ],
      [
        'is not set by a checkbox typed in the text',
        ['- Login works\n- [x] Docs updated\n- Tests pass'],
        ['[x] Login works', '[ ] Docs updated', '[x] Tests pass'],
      ],
    ])('%s', async (_, texts, expected) => {
      expect(await typeInMarkdown(OPENED, ...texts)).toEqual(expected);
    });

    it.each<[string, string, string[]]>([
      [
        'the checked one reworded',
        '- API\n- All tests pass\n- Web\n- Tests pass',
        ['[ ] API', '[ ] All tests pass', '[ ] Web', '[ ] Tests pass'],
      ],
      [
        'the unchecked one reworded',
        '- API\n- Tests pass\n- Web\n- All tests pass',
        ['[ ] API', '[x] Tests pass', '[ ] Web', '[ ] All tests pass'],
      ],
      [
        'the checked one deleted, and a line added at the end',
        '- API\n- Web\n- Tests pass\n- Changelog',
        ['[ ] API', '[ ] Web', '[ ] Tests pass', '[ ] Changelog'],
      ],
      [
        'the unchecked one deleted',
        '- API\n- Tests pass\n- Web',
        ['[ ] API', '[x] Tests pass', '[ ] Web'],
      ],
      [
        'lines added above and below',
        '- General\n- Docs\n- API\n- Tests pass\n- Web\n- Tests pass\n- Changelog',
        [
          '[ ] General',
          '[ ] Docs',
          '[ ] API',
          '[x] Tests pass',
          '[ ] Web',
          '[ ] Tests pass',
          '[ ] Changelog',
        ],
      ],
    ])(
      'stays on the right one of two criteria with the same text: %s',
      async (_, text, expected) => {
        const opened: [string, boolean][] = [
          ['API', false],
          ['Tests pass', true],
          ['Web', false],
          ['Tests pass', false],
        ];
        expect(await typeInMarkdown(opened, text)).toEqual(expected);
      },
    );

    it.each<[string, [string, boolean][], string[]]>([
      [
        'the checked one',
        [
          ['Tests pass', true],
          ['Tests pass', false],
        ],
        ['[ ] All tests pass', '[ ] Tests pass'],
      ],
      [
        'the unchecked one',
        [
          ['Tests pass', false],
          ['Tests pass', true],
        ],
        ['[ ] All tests pass', '[x] Tests pass'],
      ],
    ])(
      'stays on its own one of two criteria with the same text side by side, the first reworded: %s',
      async (_, opened, expected) => {
        expect(await typeInMarkdown(opened, '- All tests pass\n- Tests pass')).toEqual(expected);
      },
    );

    it('keeps the tick of a criterion typed with spaces around it in the list', async () => {
      const opened: [string, boolean][] = [
        [' Login works ', true],
        ['Docs updated', false],
      ];
      expect(await typeInMarkdown(opened, '- Login works\n- Docs are updated')).toEqual([
        '[x] Login works',
        '[ ] Docs are updated',
      ]);
    });

    it('forgets a checked criterion removed from the list before the mode opens again', async () => {
      const { wrapper, state } = mountDod(criteria(...OPENED));
      const toggle = () => wrapper.get('[data-testid="dod-raw-toggle"]').trigger('click');
      await toggle();
      await toggle();
      await button(wrapper, 'dod-remove', 0).trigger('click');
      await toggle();
      await wrapper
        .get('[data-testid="markdown-input"]')
        .setValue('- Docs updated\n- Tests pass\n- Login works');

      expect(state.value).toEqual(
        criteria(['Docs updated', false], ['Tests pass', true], ['Login works', false]),
      );
      wrapper.unmount();
    });
  });

  it('previews the Markdown as a plain list, without the checkboxes typed in it', async () => {
    const { wrapper } = mountDod(criteria(['A', false]));
    await wrapper.get('[data-testid="dod-raw-toggle"]').trigger('click');
    await wrapper.get('[data-testid="markdown-input"]').setValue('- A\n- [x] B');
    await wrapper.get('[data-testid="markdown-tab-preview"]').trigger('click');

    const preview = wrapper.get('[data-testid="markdown-preview"]');
    expect(preview.findAll('li').map((item) => item.text())).toEqual(['A', 'B']);
    expect(preview.find('input').exists()).toBe(false);
    wrapper.unmount();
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
