import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { ApiError } from '../../api.js';
import ConfirmDialog from './ConfirmDialog.vue';

function mountConfirm(action: () => unknown) {
  return mount(ConfirmDialog, {
    props: {
      triggerLabel: 'Abandon',
      title: 'Abandon acme/api#12?',
      consequences: ['The issue is closed.', 'The abandoned label is added.'],
      confirmLabel: 'Abandon the task',
      action,
    },
    attachTo: document.body,
  });
}

const dialog = () => document.querySelector<HTMLElement>('[role="dialog"]');
const click = (testId: string) =>
  document.querySelector<HTMLElement>(`[data-testid="${testId}"]`)!.click();

describe('ConfirmDialog', () => {
  afterEach(() => {
    document.body.innerHTML = '';
  });

  it('lists the consequences, and runs the action once on confirmation', async () => {
    const calls: string[] = [];
    const wrapper = mountConfirm(() => {
      calls.push('abandon');
      return Promise.resolve();
    });

    await wrapper.get('[data-testid="confirm-trigger"]').trigger('click');
    await flushPromises();
    expect(dialog()?.textContent).toContain('Abandon acme/api#12?');
    expect([...dialog()!.querySelectorAll('li')].map((li) => li.textContent)).toEqual([
      'The issue is closed.',
      'The abandoned label is added.',
    ]);
    expect(calls).toEqual([]);

    click('confirm-confirm');
    await flushPromises();

    expect(calls).toEqual(['abandon']);
    expect(dialog()).toBeNull();
    expect(wrapper.emitted('done')).toHaveLength(1);
  });

  it('runs nothing when cancelled', async () => {
    const calls: string[] = [];
    const wrapper = mountConfirm(() => calls.push('abandon'));

    await wrapper.get('[data-testid="confirm-trigger"]').trigger('click');
    await flushPromises();
    click('confirm-cancel');
    await flushPromises();

    expect(calls).toEqual([]);
    expect(dialog()).toBeNull();
  });

  it('keeps the prompt open with the error when the action fails', async () => {
    const wrapper = mountConfirm(() =>
      Promise.reject(new ApiError(409, 'task-closed', 'The task is already closed.')),
    );

    await wrapper.get('[data-testid="confirm-trigger"]').trigger('click');
    await flushPromises();
    click('confirm-confirm');
    await flushPromises();

    expect(dialog()?.querySelector('[role="alert"]')?.textContent).toContain(
      'The task is already closed.',
    );
    expect(wrapper.emitted('done')).toBeUndefined();
  });
});
