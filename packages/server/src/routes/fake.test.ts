import { describe, expect, it } from 'vitest';
import {
  BASE,
  HOST,
  ORIGIN,
  REPO,
  REPO_PATH,
  TASKS,
  errorOf,
  jsonOf,
  memoryConfig,
  testApi,
} from '../../test/api-harness.js';
import { createApp } from '../app.js';
import { createServices } from '@kanbai/forges';

const LABELS = `/api/fake/tasks/${HOST}/${REPO_PATH}/2/labels`;

interface TaskBody {
  task: { blocked: boolean; priority: string };
}

describe('POST /api/fake/tasks/:host/:path/:number/labels', () => {
  it('changes the labels as another user, in fake mode', async () => {
    const api = await testApi();
    // Read once, so that the change must clear the read cache to show.
    expect((await jsonOf<TaskBody>(await api.get(`${TASKS}/2`))).task.blocked).toBe(false);

    const response = await api.send('POST', LABELS, {
      user: 'alice',
      add: ['blocked', 'priority:low'],
    });
    expect(response.status).toBe(200);

    const { task } = await jsonOf<TaskBody>(await api.get(`${TASKS}/2`));
    expect(task).toMatchObject({ blocked: true, priority: 'low' });
    const labelEvents = await api.services
      .fakeForges?.('gitlab', HOST)
      .listLabelEvents(REPO_PATH, 2);
    expect(labelEvents).toContainEqual(
      expect.objectContaining({ label: 'blocked', action: 'added', actor: 'alice' }),
    );
  });

  it('refuses a repository that is not followed with 409 not-followed', async () => {
    const api = await testApi({ followed: false });
    const response = await api.send('POST', LABELS, { user: 'alice', add: ['blocked'] });
    expect(response.status).toBe(409);
    expect((await errorOf(response)).code).toBe('not-followed');
  });

  it('is an unknown API route when KANBAI_FORGE is not fake', async () => {
    const requests: string[] = [];
    const services = await createServices({
      forge: 'real',
      config: memoryConfig([REPO]),
      env: {},
      fetch: (url) => {
        requests.push(url);
        return Promise.reject(new Error('no network in tests'));
      },
    });
    expect(services.fakeForges).toBeUndefined();
    const app = createApp({ services, log: () => undefined });

    const response = await app.request(`${BASE}${LABELS}`, {
      method: 'POST',
      headers: { origin: ORIGIN, 'content-type': 'application/json' },
      body: JSON.stringify({ user: 'alice', add: ['blocked'] }),
    });
    expect(response.status).toBe(404);
    expect((await errorOf(response)).code).toBe('not-found');
    expect(requests).toEqual([]);
  });
});
