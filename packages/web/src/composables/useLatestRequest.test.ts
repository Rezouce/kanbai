import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent } from 'vue';
import { useLatestRequest, type LatestRequest } from './useLatestRequest.js';

/** Runs `useLatestRequest()` inside a component, as screens do. */
function withLatest() {
  let state!: LatestRequest;
  const wrapper = mount(
    defineComponent(() => {
      state = useLatestRequest();
      return () => null;
    }),
  );
  return { state, wrapper };
}

describe('useLatestRequest', () => {
  beforeEach(() => {
    vi.useFakeTimers();
  });
  afterEach(() => {
    vi.useRealTimers();
  });

  it('keeps only the latest request', () => {
    const { state } = withLatest();
    const first = state.begin();
    expect(first()).toBe(true);
    const second = state.begin();
    expect(first()).toBe(false);
    expect(second()).toBe(true);
    state.invalidate();
    expect(second()).toBe(false);
  });

  it('runs the last scheduled run once the delay is over', () => {
    const { state } = withLatest();
    const runs: string[] = [];
    state.schedule(() => runs.push('first'), 300);
    vi.advanceTimersByTime(200);
    state.schedule(() => runs.push('second'), 300);
    expect(state.scheduled.value).toBe(true);
    vi.advanceTimersByTime(299);
    expect(runs).toEqual([]);
    vi.advanceTimersByTime(1);
    expect(runs).toEqual(['second']);
    expect(state.scheduled.value).toBe(false);
  });

  it('drops a cancelled run', () => {
    const { state } = withLatest();
    const run = vi.fn();
    state.schedule(run, 100);
    state.cancel();
    expect(state.scheduled.value).toBe(false);
    vi.advanceTimersByTime(100);
    expect(run).not.toHaveBeenCalled();
  });

  it('drops the scheduled run and the requests on their way when the screen goes away', () => {
    const { state, wrapper } = withLatest();
    const run = vi.fn();
    const pending = state.begin();
    state.schedule(run, 100);
    wrapper.unmount();
    vi.advanceTimersByTime(100);
    expect(run).not.toHaveBeenCalled();
    expect(pending()).toBe(false);
  });
});
