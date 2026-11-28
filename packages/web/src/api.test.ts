import { describe, expect, it } from 'vitest';
import { createApiClient } from './api.js';

describe('createApiClient', () => {
  it('calls the API routes of the server, with typed responses', async () => {
    const requests: Request[] = [];
    const api = createApiClient('http://127.0.0.1:4242', {
      fetch: (input, init) => {
        requests.push(new Request(input, init));
        return Promise.resolve(Response.json({ ok: true, name: 'KanbAI', mode: 'fake' }));
      },
    });

    const response = await api.api.health.$get();
    const health = await response.json();

    expect(requests.map((request) => `${request.method} ${request.url}`)).toEqual([
      'GET http://127.0.0.1:4242/api/health',
    ]);
    // Typed by AppType: `mode` is 'real' | 'fake'.
    const mode: 'real' | 'fake' = health.mode;
    expect(mode).toBe('fake');
  });

  it('sends POST /api/refresh', async () => {
    const methods: string[] = [];
    const api = createApiClient('http://127.0.0.1:4242', {
      fetch: (input, init) => {
        methods.push(`${new Request(input, init).method} ${new Request(input, init).url}`);
        return Promise.resolve(Response.json({ ok: true }));
      },
    });
    await api.api.refresh.$post();
    expect(methods).toEqual(['POST http://127.0.0.1:4242/api/refresh']);
  });
});
