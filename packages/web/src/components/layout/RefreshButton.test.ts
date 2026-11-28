import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import type { ApiError } from '../../api.js';
import { fakeApi } from '../../testing/fake-api.js';
import RefreshButton from './RefreshButton.vue';

describe('RefreshButton', () => {
  it('sends POST /api/refresh once, busy until it answers, and reports success', async () => {
    let answer: (response: Response) => void = () => undefined;
    const api = fakeApi({
      'POST /api/refresh': () => new Promise<Response>((resolve) => (answer = resolve)),
    });
    const wrapper = mount(RefreshButton, { global: { provide: api.provide } });
    const button = wrapper.get('button');

    await button.trigger('click');
    expect(button.text()).toBe('Refreshing…');
    expect(button.attributes('disabled')).toBeDefined();
    await button.trigger('click');

    answer(Response.json({ ok: true }));
    await flushPromises();

    expect(api.requests).toEqual(['POST /api/refresh']);
    expect(wrapper.emitted('refreshed')).toHaveLength(1);
    expect(button.text()).toBe('Refresh');
  });

  it('reports the typed error of a failed refresh', async () => {
    const api = fakeApi({
      'POST /api/refresh': () =>
        Response.json(
          { error: { code: 'forbidden-origin', message: 'Cross-origin requests are refused.' } },
          { status: 403 },
        ),
    });
    const wrapper = mount(RefreshButton, { global: { provide: api.provide } });

    await wrapper.get('button').trigger('click');
    await flushPromises();

    const [[error]] = wrapper.emitted('failed') as [[ApiError]];
    expect([error.status, error.code, error.message]).toEqual([
      403,
      'forbidden-origin',
      'Cross-origin requests are refused.',
    ]);
    expect(wrapper.emitted('refreshed')).toBeUndefined();
  });
});
