import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, ref } from 'vue';
import AppDialog from './AppDialog.vue';

/** A page with an opener button and a dialog holding a field and three buttons. */
const Page = defineComponent(() => {
  const open = ref(false);
  return () => [
    h('button', { id: 'opener', onClick: () => (open.value = true) }, 'Open'),
    h('button', { id: 'outside' }, 'Outside'),
    h(
      AppDialog,
      { open: open.value, title: 'Abandon the task', onClose: () => (open.value = false) },
      {
        default: () => h('input', { id: 'reason' }),
        actions: () => [
          h('button', { id: 'cancel', onClick: () => (open.value = false) }, 'Cancel'),
          h('button', { id: 'disabled', disabled: true }, 'Disabled'),
          h('button', { id: 'ok' }, 'Abandon'),
        ],
      },
    ),
  ];
});

async function openDialog() {
  const wrapper = mount(Page, { attachTo: document.body });
  const opener = document.getElementById('opener')!;
  opener.focus();
  opener.click();
  await nextTick();
  await nextTick();
  return { wrapper, opener };
}

function press(key: string, shiftKey = false): void {
  document.activeElement!.dispatchEvent(
    new KeyboardEvent('keydown', { key, shiftKey, bubbles: true, cancelable: true }),
  );
}

const focused = () => document.activeElement?.id;

describe('AppDialog', () => {
  afterEach(() => {
    document.body.innerHTML = '';
  });

  it('is a labelled modal dialog that takes the focus when it opens', async () => {
    await openDialog();

    const dialog = document.querySelector('[role="dialog"]')!;
    expect(dialog.getAttribute('aria-modal')).toBe('true');
    const title = document.getElementById(dialog.getAttribute('aria-labelledby')!);
    expect(title?.textContent).toBe('Abandon the task');
    expect(focused()).toBe('reason');
  });

  it('keeps Tab and Shift+Tab inside the dialog, skipping disabled controls', async () => {
    await openDialog();

    document.getElementById('ok')!.focus();
    press('Tab');
    expect(focused()).toBe('reason');

    press('Tab', true);
    expect(focused()).toBe('ok');
  });

  it('brings back the focus when it moves outside', async () => {
    await openDialog();

    document.getElementById('outside')!.focus();

    expect(focused()).toBe('reason');
  });

  it('closes on Escape and gives the focus back to the opener', async () => {
    const { wrapper } = await openDialog();

    press('Escape');
    await nextTick();

    expect(document.querySelector('[role="dialog"]')).toBeNull();
    expect(focused()).toBe('opener');
    wrapper.unmount();
  });

  it('stays open on Escape and backdrop clicks when not dismissible', async () => {
    const wrapper = mount(AppDialog, {
      props: { open: true, title: 'Saving', dismissible: false },
      attachTo: document.body,
    });
    await nextTick();

    press('Escape');
    document
      .querySelector('[data-testid="dialog-backdrop"]')!
      .dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));

    expect(wrapper.emitted('close')).toBeUndefined();
  });

  it('lets a dialog opened from another one take over, then hands the focus back', async () => {
    const Nested = defineComponent(() => {
      const outer = ref(true);
      const inner = ref(false);
      return () => [
        h(
          AppDialog,
          { open: outer.value, title: 'Edit', onClose: () => (outer.value = false) },
          {
            default: () =>
              h('button', { id: 'open-inner', onClick: () => (inner.value = true) }, 'Delete'),
          },
        ),
        h(
          AppDialog,
          { open: inner.value, title: 'Delete?', onClose: () => (inner.value = false) },
          { default: () => h('button', { id: 'inner-ok' }, 'Delete') },
        ),
      ];
    });
    mount(Nested, { attachTo: document.body });
    await nextTick();
    await nextTick();
    expect(focused()).toBe('open-inner');

    document.getElementById('open-inner')!.click();
    await nextTick();
    await nextTick();
    expect(focused()).toBe('inner-ok');

    // Focus moving out of the inner dialog comes back to it, without the outer one fighting.
    document.getElementById('open-inner')!.focus();
    expect(focused()).toBe('inner-ok');

    press('Escape');
    await nextTick();
    expect(document.querySelectorAll('[role="dialog"]')).toHaveLength(1);
    expect(focused()).toBe('open-inner');

    press('Escape');
    await nextTick();
    expect(document.querySelector('[role="dialog"]')).toBeNull();
  });

  it('gives the focus back to the page when a dialog and the one opened from it close together', async () => {
    const outer = ref(false);
    const inner = ref(false);
    const Page = defineComponent(() => () => [
      h('button', { id: 'page-opener', onClick: () => (outer.value = true) }, 'Edit'),
      h(
        AppDialog,
        { open: outer.value, title: 'Edit', onClose: () => (outer.value = false) },
        {
          default: () =>
            h('button', { id: 'open-inner', onClick: () => (inner.value = true) }, 'Save'),
        },
      ),
      h(
        AppDialog,
        { open: inner.value, title: 'Save?', onClose: () => (inner.value = false) },
        { default: () => h('button', { id: 'inner-ok' }, 'Save') },
      ),
    ]);
    mount(Page, { attachTo: document.body });
    const opener = document.getElementById('page-opener')!;
    opener.focus();
    opener.click();
    await nextTick();
    await nextTick();
    document.getElementById('open-inner')!.click();
    await nextTick();
    await nextTick();
    expect(focused()).toBe('inner-ok');

    // A confirmation whose `done` closes the form too.
    outer.value = false;
    inner.value = false;
    await nextTick();

    expect(document.querySelector('[role="dialog"]')).toBeNull();
    expect(focused()).toBe('page-opener');
  });

  it('leaves no focus listener behind when it closes before the next tick', async () => {
    const addSpy = vi.spyOn(document, 'addEventListener');
    const removeSpy = vi.spyOn(document, 'removeEventListener');
    /** The focusin listeners still on the document, replaying the calls in their order. */
    const focusListeners = () => {
      const calls = [
        ...addSpy.mock.calls.map((args, i) => ({
          add: true,
          args,
          order: addSpy.mock.invocationCallOrder[i] ?? 0,
        })),
        ...removeSpy.mock.calls.map((args, i) => ({
          add: false,
          args,
          order: removeSpy.mock.invocationCallOrder[i] ?? 0,
        })),
      ].sort((a, b) => a.order - b.order);
      const listeners = new Set<unknown>();
      for (const { add, args } of calls) {
        if (args[0] !== 'focusin') continue;
        if (add) listeners.add(args[1]);
        else listeners.delete(args[1]);
      }
      return listeners.size;
    };
    try {
      // Unmounted in the tick it opened in.
      mount(AppDialog, {
        props: { open: true, title: 'Rules' },
        attachTo: document.body,
      }).unmount();
      await nextTick();
      await nextTick();

      expect(focusListeners()).toBe(0);
    } finally {
      addSpy.mockRestore();
      removeSpy.mockRestore();
    }
  });

  it('is 480px wide, or 720px when wide', async () => {
    const width = async (wide: boolean) => {
      const wrapper = mount(AppDialog, {
        props: { open: true, title: 'Rules', wide },
        attachTo: document.body,
      });
      await nextTick();
      const classes = document.querySelector('[role="dialog"]')!.className;
      wrapper.unmount();
      return classes;
    };
    expect(await width(false)).toContain('w-[min(480px,calc(100vw-32px))]');
    expect(await width(true)).toContain('w-[min(720px,calc(100vw-32px))]');
  });
});
