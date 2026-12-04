import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, type WritableComputedRef } from 'vue';
import { createMemoryHistory, createRouter, type LocationQuery } from 'vue-router';
import { useQueryState } from './useQueryState.js';

const readTags = (query: LocationQuery): string[] =>
  [query['tag'] ?? []].flat().filter((tag): tag is string => tag !== null);

/** Runs `useQueryState()` inside a routed component, as screens do. */
async function withQueryState(onChange?: () => void) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/', component: { render: () => null } }],
  });
  await router.push('/?tag=a');
  let state!: WritableComputedRef<string[]>;
  mount(
    defineComponent(() => {
      state = useQueryState<string[]>({
        read: readTags,
        write: (tags) => ({ tag: tags }),
        onChange,
      });
      return () => null;
    }),
    { global: { plugins: [router] } },
  );
  return { router, state };
}

describe('useQueryState', () => {
  it('reads the state from the URL query', async () => {
    const { state } = await withQueryState();
    expect(state.value).toEqual(['a']);
  });

  it('writes a new state to the URL query, replacing the history entry', async () => {
    const { router, state } = await withQueryState();
    const replace = vi.spyOn(router, 'replace');
    state.value = ['b', 'c'];
    await flushPromises();
    expect(replace).toHaveBeenCalledWith({ query: { tag: ['b', 'c'] } });
    expect(router.currentRoute.value.fullPath).toBe('/?tag=b&tag=c');
    expect(state.value).toEqual(['b', 'c']);
  });

  it('calls onChange when the URL query changes, from the state or a navigation', async () => {
    const onChange = vi.fn();
    const { router, state } = await withQueryState(onChange);
    state.value = ['b'];
    await flushPromises();
    expect(onChange).toHaveBeenCalledTimes(1);
    await router.push('/?tag=d');
    await flushPromises();
    expect(onChange).toHaveBeenCalledTimes(2);
    expect(state.value).toEqual(['d']);
  });
});
