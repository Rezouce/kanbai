import { formatIssueBody, type FakeForgeSeed, type UserConfig } from '@kanbai/core';
import { createServices } from '@kanbai/forges';
import { createApp } from '@kanbai/server';
import { describe, expect, it, vi } from 'vitest';
import { createPokerApp } from './app.js';
import { createKanbaiClient } from './kanbai.js';
import {
  AVATARS,
  EMOTES,
  THROWABLES,
  type ErrorBody,
  type RoomSnapshot,
  type TaskSummary,
} from './protocol.js';
import { Room } from './room.js';

const KANBAI = 'http://127.0.0.1:4242';
const POKER = 'http://192.168.1.20:4343';
const HOST_KEY = 'secret-host-key';

const SEED: FakeForgeSeed = {
  forge: 'github',
  host: 'github.com',
  currentUser: { login: 'me', name: 'Me', avatarUrl: 'https://example.com/me.png' },
  repos: [
    {
      path: 'acme/api',
      files: {
        '.kanbai.yaml': 'version: 1\ntypes:\n  feature-development: { storyPoints: required }\n',
      },
      issues: [
        {
          number: 1,
          title: 'Export the report',
          body: formatIssueBody({ description: 'Context.', definitionOfDone: ['It exports'] }),
          labels: ['type:feature-development'],
          createdAt: '2026-11-01T09:00:00Z',
        },
      ],
    },
  ],
};

/** `beforeWrite` runs while the poker server waits on a KanbAI write. */
async function setup(
  options: {
    beforeWrite?: (room: Room) => void;
    disconnectGraceMs?: number;
    now?: () => number;
  } = {},
) {
  let config: UserConfig = {
    version: 1,
    repos: [{ forge: 'github', host: 'github.com', path: 'acme/api' }],
  };
  const services = await createServices({
    forge: 'fake',
    seed: SEED,
    env: {},
    config: {
      read: () => Promise.resolve(config),
      write: (next) => {
        config = next;
        return Promise.resolve();
      },
    },
  });
  const kanbaiApp = createApp({
    services,
    pokerUrl: POKER,
    pokerKey: HOST_KEY,
    log: () => undefined,
  });
  const kanbai = createKanbaiClient({
    baseUrl: KANBAI,
    fetch: (input, init) => {
      // The client calls with a URL string; a refresh is a read past the cache, not a write.
      const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
      const write =
        init?.method !== undefined && init.method !== 'GET' && !url.endsWith('/refresh');
      if (write) options.beforeWrite?.(room);
      return Promise.resolve(kanbaiApp.request(input, init));
    },
  });
  const room = new Room({
    ...(options.disconnectGraceMs === undefined
      ? {}
      : { disconnectGraceMs: options.disconnectGraceMs }),
    ...(options.now === undefined ? {} : { now: options.now }),
  });
  room.open('Refinement');
  const app = createPokerApp({ room, kanbai, hostKey: HOST_KEY });

  const launch = await kanbaiApp.request(KANBAI + '/api/poker/launch', {
    method: 'POST',
    headers: { origin: KANBAI },
  });
  const ticket = new URL(launch.headers.get('location') ?? '').hash.slice('#launch='.length);
  /** A fresh ticket of KanbAI: an invitation ticket, or a facilitator launch one. */
  const kanbaiTicket = async (kind: 'invite' | 'launch' = 'invite') => {
    const response = await kanbaiApp.request(KANBAI + '/api/poker/' + kind, {
      method: 'POST',
      headers: { origin: KANBAI },
    });
    return kind === 'invite'
      ? ((await response.json()) as { ticket: string }).ticket
      : new URL(response.headers.get('location') ?? '').hash.slice('#launch='.length);
  };
  let invite = '';
  const send = (
    path: string,
    body: Record<string, unknown>,
    headers: Record<string, string> = {},
  ) =>
    Promise.resolve(
      app.request(POKER + path, {
        method: 'POST',
        headers: {
          'content-type': 'application/json',
          'x-poker-request': '1',
          origin: POKER,
          ...headers,
        },
        body: JSON.stringify({
          ...(path === '/api/join' ? { invite } : {}),
          ...(ROUND_PATHS.has(path) ? { round: room.snapshot().round } : {}),
          ...body,
        }),
      }),
    );
  const exchange = await send('/api/launch', { ticket });
  const hostCookie = exchange.headers.get('set-cookie')?.split(';')[0] ?? '';
  const host = (path: string, body: Record<string, unknown> = {}) =>
    send(path, body, { cookie: hostCookie });
  const info = await app.request(POKER + '/api/host/info', { headers: { cookie: hostCookie } });
  invite = new URL(((await info.json()) as { teamUrl: string }).teamUrl).hash.slice(
    '#invite='.length,
  );
  const join = async (name: string) =>
    (await send('/api/join', { name })).headers.get('set-cookie')?.split(';')[0] ?? '';
  const kanbaiTask = async () => {
    const response = await kanbaiApp.request(`${KANBAI}/api/tasks/github.com/acme/api/1`);
    return (
      (await response.json()) as {
        task: {
          title: string;
          estimate: number | null;
          priority: string;
          definitionOfDone: { text: string | null };
        };
      }
    ).task;
  };
  /** The fake forge itself: a change made there skips KanbAI and its read cache. */
  const forge = services.fakeForges?.('github', 'github.com');
  if (forge === undefined) throw new Error('The fake services have no fake forge.');
  return { app, room, send, host, join, kanbaiTask, hostCookie, ticket, forge, kanbaiTicket };
}

/** Commands refused when the table has moved to another round: the helper sends the current one. */
const ROUND_PATHS = new Set([
  '/api/vote',
  '/api/host/decide',
  '/api/host/reveal',
  '/api/host/revote',
  '/api/host/next',
  '/api/host/timer',
]);

const BASE = {
  title: 'Export the report',
  description: 'Context.',
  definitionOfDone: '- [ ] It exports',
  type: 'feature-development',
  priority: 'normal',
};

const TASK = {
  ref: 'acme/api#1',
  host: 'github.com',
  path: 'acme/api',
  number: 1,
  title: 'Export the report',
  url: 'https://github.com/acme/api/issues/1',
  type: 'feature-development',
  priority: 'normal',
  estimate: null,
  missingStoryPoints: true,
};

async function errorOf(response: Response): Promise<ErrorBody['error']> {
  return ((await response.json()) as ErrorBody).error;
}

describe('poker app', () => {
  it('lets a player join and vote, and keeps the card hidden', async () => {
    const { app, send, join } = await setup();
    const token = await join('Ada');

    expect((await send('/api/vote', { card: '5' }, { cookie: token })).status).toBe(204);

    const snapshot = (await (
      await app.request(`${POKER}/api/state`, { headers: { cookie: token } })
    ).json()) as RoomSnapshot;
    expect(snapshot.players).toMatchObject([{ name: 'Ada', voted: true, card: null }]);
  });

  it('takes art ids for avatars, throws and emotes, and refuses the emoji older pages sent', async () => {
    const { room, send, join } = await setup();

    const joined = await send('/api/join', { name: 'Ada', avatar: AVATARS[2] });
    expect(joined.status).toBe(200);
    expect((await send('/api/join', { name: 'Old', avatar: '🐐' })).status).toBe(400);
    expect((await send('/api/join', { name: 'Odd', avatar: 'dragon' })).status).toBe(400);
    expect(room.snapshot().players.map((p) => [p.name, p.avatar])).toEqual([['Ada', AVATARS[2]]]);

    const ada = joined.headers.get('set-cookie')?.split(';')[0] ?? '';
    const bob = await join('Bob');
    const bobId = room.snapshot().players.find((p) => p.name === 'Bob')?.id ?? '';
    const as = (token: string) => ({ cookie: token });
    expect((await send('/api/react', { to: bobId, emoji: THROWABLES[0] }, as(ada))).status).toBe(
      204,
    );
    expect((await send('/api/react', { to: bobId, emoji: '🍅' }, as(ada))).status).toBe(400);
    expect((await send('/api/react', { to: bobId, emoji: 'banana' }, as(ada))).status).toBe(400);
    expect((await send('/api/emote', { emoji: EMOTES[0] }, as(bob))).status).toBe(204);
    expect((await send('/api/emote', { emoji: '👏' }, as(bob))).status).toBe(400);
    expect((await send('/api/profile', { avatar: '🦊' }, as(bob))).status).toBe(400);
  });

  it('refuses a vote from a token the room does not know, and a card off the deck', async () => {
    const { send, join } = await setup();
    const token = await join('Ada');

    const unknown = await send('/api/vote', { card: '5' }, { cookie: 'nope' });
    expect(unknown.status).toBe(401);
    expect((await errorOf(unknown)).code).toBe('unknown-player');
    const offDeck = await send('/api/vote', { card: '4' }, { cookie: token });
    expect(offDeck.status).toBe(400);
  });

  it('keeps the facilitator actions behind the host key', async () => {
    const { app, send } = await setup();

    const refused = await send('/api/host/reveal', {}, { 'x-poker-host': 'guess' });
    expect(refused.status).toBe(403);
    expect((await errorOf(refused)).code).toBe('not-host');
    expect((await app.request(`${POKER}/api/host/tasks`)).status).toBe(403);
  });

  it('lets only the facilitator remove a player, whose seat and token then stop counting', async () => {
    const { room, send, host, join } = await setup();
    await join('Ada');
    const bobToken = await join('Bob');
    const bob = room.snapshot().players.find((player) => player.name === 'Bob');
    if (bob === undefined) throw new Error('Bob is not seated');

    const refused = await send('/api/host/kick', { playerId: bob.id }, { cookie: bobToken });
    expect(refused.status).toBe(403);
    expect(room.snapshot().players.map((player) => player.name)).toEqual(['Ada', 'Bob']);

    expect((await host('/api/host/kick', { playerId: bob.id })).status).toBe(204);
    expect(room.snapshot().players.map((player) => player.name)).toEqual(['Ada']);
    expect((await send('/api/join', { name: 'Bob' })).status).toBe(403);
    const vote = await send('/api/vote', { card: '5' }, { cookie: bobToken });
    expect((await errorOf(vote)).code).toBe('unknown-player');
  });

  it('writes the decided estimate to the issue through KanbAI, then moves on', async () => {
    const { app, room, host, kanbaiTask, hostCookie } = await setup();
    const listed = await app.request(`${POKER}/api/host/tasks`, {
      headers: { cookie: hostCookie },
    });
    const { tasks } = (await listed.json()) as { tasks: TaskSummary[] };
    expect(tasks.map((t) => [t.ref, t.estimate, t.missingStoryPoints])).toEqual([
      ['acme/api#1', null, true],
    ]);

    expect((await host('/api/host/queue', { tasks })).status).toBe(204);
    expect(room.snapshot().task?.ref).toBe('acme/api#1');
    const decided = await host('/api/host/decide', { ref: 'acme/api#1', points: 5 });

    expect(decided.status).toBe(200);
    expect((await kanbaiTask()).estimate).toBe(5);
    expect(room.snapshot()).toMatchObject({
      task: null,
      decisions: [{ points: 5, task: { ref: 'acme/api#1', estimate: 5 } }],
    });
  });

  it('passes on what KanbAI refuses, and needs a task to decide', async () => {
    const { host, room, kanbaiTask } = await setup();

    const noTask = await host('/api/host/decide', { ref: 'acme/api#1', points: 3 });
    expect(noTask.status).toBe(409);
    expect((await errorOf(noTask)).code).toBe('no-task');

    room.startTask({
      ref: 'acme/web#1',
      host: 'github.com',
      path: 'acme/web',
      number: 1,
      title: 'Not followed',
      url: 'https://github.com/acme/web/issues/1',
      type: 'feature-development',
      priority: 'normal',
      estimate: null,
      missingStoryPoints: true,
    });
    const refused = await host('/api/host/decide', { ref: 'acme/web#1', points: 3 });
    expect(refused.status).toBe(422);
    expect((await errorOf(refused)).code).toBe('not-followed');
    expect((await kanbaiTask()).estimate).toBeNull();
    expect(room.snapshot()).toMatchObject({ task: { ref: 'acme/web#1' }, decisions: [] });
  });

  it('refuses a decision or an edit made for a task the table has left', async () => {
    const { room, host, kanbaiTask } = await setup();
    room.startTask({
      ...TASK,
      ref: 'acme/api#2',
      number: 2,
      url: 'https://github.com/acme/api/issues/2',
    });

    const decided = await host('/api/host/decide', { ref: 'acme/api#1', points: 13 });
    expect(decided.status).toBe(409);
    expect((await errorOf(decided)).code).toBe('task-changed');
    const edited = await host('/api/host/details', {
      ref: 'acme/api#1',
      priority: 'critical',
      base: BASE,
    });
    expect(edited.status).toBe(409);
    expect((await errorOf(edited)).code).toBe('task-changed');
    expect(await kanbaiTask()).toMatchObject({ estimate: null, priority: 'normal' });
    expect(room.snapshot().decisions).toEqual([]);
  });

  it('keeps a session closed during the write out of the next one', async () => {
    const { room, host, kanbaiTask } = await setup({
      beforeWrite: (writing) => {
        writing.close();
        writing.open('Next sprint');
      },
    });
    await host('/api/host/task', { task: TASK });

    const decided = await host('/api/host/decide', { ref: 'acme/api#1', points: 8 });

    expect(decided.status).toBe(200);
    expect((await kanbaiTask()).estimate).toBe(8);
    expect(room.snapshot().decisions).toEqual([]);
  });

  it('reveals when the last player still to vote goes offline', async () => {
    const { app, room, send, join } = await setup({ disconnectGraceMs: 0 });
    const tokens = [await join('Ada'), await join('Bob'), await join('Cy')];
    const streams = await Promise.all(
      tokens.map(async (token) => {
        const controller = new AbortController();
        const response = await app.request(`${POKER}/api/events`, {
          headers: { cookie: token },
          signal: controller.signal,
        });
        const reader = (response.body as ReadableStream<Uint8Array>).getReader();
        await reader.read();
        return { controller, reader };
      }),
    );
    await vi.waitFor(() => expect(room.snapshot().players.every((p) => p.online)).toBe(true));

    await send('/api/vote', { card: '3' }, { cookie: tokens[0] ?? '' });
    await send('/api/vote', { card: '5' }, { cookie: tokens[1] ?? '' });
    expect(room.snapshot().phase).toBe('voting');
    await streams[2]?.reader.cancel();

    await vi.waitFor(() => expect(room.snapshot().phase).toBe('revealed'));
    for (const stream of streams) stream.controller.abort();
  });

  it('forgets a stream the client dropped before it started', async () => {
    const { app, room, join } = await setup();
    const token = await join('Ada');
    const listenersBefore = (room as unknown as { listeners: Set<unknown> }).listeners.size;

    for (let i = 0; i < 5; i++) {
      const response = await app.request(`${POKER}/api/events`, { headers: { cookie: token } });
      await response.body?.cancel();
    }

    await vi.waitFor(() => {
      expect((room as unknown as { listeners: Set<unknown> }).listeners.size).toBe(listenersBefore);
      expect(room.snapshot().players[0]?.online).toBe(false);
    });
  });

  it('streams the room: who you are, then its state', async () => {
    const { app, join } = await setup();
    const token = await join('Ada');
    const controller = new AbortController();

    const response = await app.request(`${POKER}/api/events`, {
      headers: { cookie: token },
      signal: controller.signal,
    });
    const reader = (response.body as ReadableStream<Uint8Array>).getReader();
    const decoder = new TextDecoder();
    let text = '';
    while (!text.includes('event: state')) {
      const chunk = await reader.read();
      if (chunk.done) break;
      text += decoder.decode(chunk.value);
    }
    controller.abort();

    expect(response.headers.get('content-type')).toContain('text/event-stream');
    expect(text).toContain('event: hello\ndata: {"playerId":"p1"}');
    expect(text).toMatch(/event: state\ndata: .*"name":"Ada","avatar":"[^"]+","online":true/);
  });

  it('lets players in only once the facilitator opened the room', async () => {
    const { room, send, host } = await setup();
    room.close();

    const closed = await send('/api/join', { name: 'Ada' });
    expect(closed.status).toBe(409);
    expect((await errorOf(closed)).code).toBe('room-closed');
    expect((await send('/api/host/open', { name: 'Sprint 12' })).status).toBe(403);

    expect((await host('/api/host/open', { name: 'Sprint 12' })).status).toBe(204);
    expect((await send('/api/join', { name: 'Ada' })).status).toBe(200);
    expect(room.snapshot()).toMatchObject({ open: true, name: 'Sprint 12' });
  });

  it('refuses a task whose link is not a web page, since every player opens it', async () => {
    const { room, host } = await setup();

    const refused = await host('/api/host/task', {
      task: { ...TASK, url: 'javascript:alert(document.cookie)' },
    });
    expect(refused.status).toBe(400);
    const queued = await host('/api/host/queue', {
      tasks: [{ ...TASK, url: 'data:text/html,<script>alert(1)</script>' }],
    });
    expect(queued.status).toBe(400);
    expect(room.currentTask()).toBeNull();
    expect(room.snapshot().queue).toEqual([]);
  });

  it('reads the issue of the current task for everyone, with the types the host can pick', async () => {
    const { room, host } = await setup();

    await host('/api/host/task', { task: TASK });

    await vi.waitFor(() => expect(room.currentDetails()?.loading).toBe(false));
    expect(room.currentDetails()).toMatchObject({
      ref: 'acme/api#1',
      error: null,
      details: {
        title: 'Export the report',
        description: 'Context.',
        definitionOfDone: '- [ ] It exports',
        types: ['feature-development'],
      },
    });
  });

  it('lets the host edit the issue, and shows everyone the result', async () => {
    const { room, host, kanbaiTask } = await setup();
    await host('/api/host/task', { task: TASK });
    await vi.waitFor(() => expect(room.currentDetails()?.loading).toBe(false));

    const edited = await host('/api/host/details', {
      ref: 'acme/api#1',
      title: 'Export the report as PDF',
      definitionOfDone: '- [ ] It exports\n\nA PDF opens',
      priority: 'high',
      base: BASE,
    });

    expect(edited.status).toBe(204);
    expect(await kanbaiTask()).toMatchObject({
      title: 'Export the report as PDF',
      priority: 'high',
      definitionOfDone: { text: '- [ ] It exports\n- [ ] A PDF opens' },
    });
    expect(room.currentDetails()?.details).toMatchObject({ title: 'Export the report as PDF' });
    expect(room.snapshot().task).toMatchObject({
      title: 'Export the report as PDF',
      priority: 'high',
    });
  });

  it('refuses an edit over a change made on the forge since', async () => {
    const { room, host, kanbaiTask } = await setup();
    await host('/api/host/task', { task: TASK });
    await vi.waitFor(() => expect(room.currentDetails()?.loading).toBe(false));

    const refused = await host('/api/host/details', {
      ref: 'acme/api#1',
      title: 'Mine',
      base: { ...BASE, title: 'An older title' },
    });

    expect(refused.status).toBe(422);
    expect((await errorOf(refused)).code).toBe('content-changed');
    expect((await kanbaiTask()).title).toBe('Export the report');
  });

  describe('AI players', () => {
    const REASON =
      '5 SP: the export reuses the existing report query. The Definition of Done only adds one format.';
    const joinAi = async (send: Awaited<ReturnType<typeof setup>>['send']) => {
      const response = await send('/api/join', { name: 'Claude', ai: true });
      expect(await response.json()).toEqual({ playerId: 'p1' });
      return response.headers.get('set-cookie')?.split(';')[0] ?? '';
    };

    it('gives an AI seat a token that works for 4 hours, and tells who it seats', async () => {
      let clock = Date.parse('2026-12-11T09:00:00Z');
      const { app, send, room, join } = await setup({ now: () => clock });
      const ai = await joinAi(send);
      const human = await join('Ada');
      const seat = (cookie: string) =>
        Promise.resolve(app.request(`${POKER}/api/seat`, { headers: { cookie } }));
      expect(await (await seat(human)).json()).toMatchObject({ expiresAt: null, ai: false });
      expect(await (await seat(ai)).json()).toEqual({
        playerId: 'p1',
        name: 'Claude',
        ai: true,
        expiresAt: '2026-12-11T13:00:00.000Z',
      });

      clock = Date.parse('2026-12-11T13:00:00Z');
      const expired = await seat(ai);
      expect(expired.status).toBe(401);
      expect((await errorOf(expired)).code).toBe('seat-expired');
      expect(room.snapshot().players.map((player) => player.name)).toEqual(['Ada']);
      expect((await errorOf(await seat(ai))).code).toBe('unknown-player');
    });

    it('removes an expired AI seat at the next sweep, so the round stops waiting for it', async () => {
      let clock = Date.parse('2026-12-11T09:00:00Z');
      const { send, room, join } = await setup({ now: () => clock });
      await joinAi(send);
      const ada = await join('Ada');
      const bob = await join('Bob');
      room.connect(ada.slice('poker-seat='.length));
      room.connect(bob.slice('poker-seat='.length));
      await send('/api/vote', { card: '3' }, { cookie: ada });
      await send('/api/vote', { card: '5' }, { cookie: bob });
      expect(room.snapshot()).toMatchObject({ phase: 'voting', players: { length: 3 } });

      clock += 4 * 3_600_000;
      room.prune(3 * 60_000);

      expect(room.snapshot().players.map((player) => player.name)).toEqual(['Ada', 'Bob']);
      expect(room.snapshot().phase).toBe('revealed');
    });

    it('keeps the card and its explanation hidden until the reveal, then shows both', async () => {
      const { app, send, host, join } = await setup();
      const ai = await joinAi(send);
      const ada = await join('Ada');
      await host('/api/host/task', { task: TASK });

      const voted = await send('/api/vote', { card: '5', reason: REASON }, { cookie: ai });
      expect(voted.status).toBe(204);
      const state = async () =>
        (await (
          await app.request(`${POKER}/api/state`, { headers: { cookie: ada } })
        ).json()) as RoomSnapshot;
      const hidden = await state();
      expect(hidden.players.find((p) => p.name === 'Claude')).toMatchObject({
        ai: true,
        online: true,
        voted: true,
        card: null,
        reason: null,
      });
      expect(JSON.stringify(hidden)).not.toContain('existing report query');

      await send('/api/vote', { card: '3' }, { cookie: ada });
      await host('/api/host/reveal');
      const revealed = await state();
      expect(revealed.players.map((p) => [p.name, p.ai, p.card, p.reason])).toEqual([
        ['Claude', true, '5', REASON],
        ['Ada', false, '3', null],
      ]);

      await host('/api/host/revote');
      expect((await state()).players[0]).toMatchObject({ voted: false, reason: null });
    });

    it('refuses an AI card without an explanation of at most 2 sentences, saying why', async () => {
      const { room, send } = await setup();
      const ai = await joinAi(send);
      const vote = (body: Record<string, unknown>) => send('/api/vote', body, { cookie: ai });

      const missing = await vote({ card: '5' });
      expect(missing.status).toBe(400);
      expect(await errorOf(missing)).toEqual({
        code: 'invalid-reason',
        message: 'Explain the card: which story points and why, in at most 2 sentences.',
      });
      const three = await vote({ card: '5', reason: 'I chose 5. It is small. Tests exist.' });
      const threeError = await errorOf(three);
      expect(threeError.code).toBe('invalid-reason');
      expect(threeError.message).toMatch(/^Keep the explanation to 2 sentences at most: it has 3,/);
      const long = await vote({ card: '5', reason: 'a'.repeat(5000) });
      expect(long.status).toBe(400);
      expect((await errorOf(long)).code).toBe('invalid-reason');
      expect(room.snapshot().players[0]?.voted).toBe(false);

      // Taking the card back needs no explanation.
      expect((await vote({ card: null })).status).toBe(204);
    });

    it('leaves human votes as they were: no explanation, none taken', async () => {
      const { send, join } = await setup();
      const ada = await join('Ada');

      const explained = await send('/api/vote', { card: '5', reason: REASON }, { cookie: ada });
      expect(explained.status).toBe(400);
      expect((await errorOf(explained)).code).toBe('reason-not-allowed');
      expect((await send('/api/vote', { card: '5' }, { cookie: ada })).status).toBe(204);
    });

    it('waits for a seated AI before the auto-reveal, though it keeps no stream open', async () => {
      const { app, room, send, join } = await setup();
      const ai = await joinAi(send);
      const ada = await join('Ada');
      const controller = new AbortController();
      const stream = await app.request(`${POKER}/api/events`, {
        headers: { cookie: ada },
        signal: controller.signal,
      });
      await (stream.body as ReadableStream<Uint8Array>).getReader().read();

      await send('/api/vote', { card: '3' }, { cookie: ada });
      expect(room.snapshot().phase).toBe('voting');
      await send('/api/vote', { card: '5', reason: REASON }, { cookie: ai });

      expect(room.snapshot().phase).toBe('revealed');
      controller.abort();
    });

    it('refuses a card chosen in a round the table has left', async () => {
      const { room, send, host } = await setup();
      const ai = await joinAi(send);
      const round = room.snapshot().round;
      await host('/api/host/task', { task: TASK });

      const late = await send('/api/vote', { card: '5', reason: REASON, round }, { cookie: ai });
      expect(late.status).toBe(409);
      expect((await errorOf(late)).code).toBe('round-changed');
      const current = await send(
        '/api/vote',
        { card: '5', reason: REASON, round: room.snapshot().round },
        { cookie: ai },
      );
      expect(current.status).toBe(204);
    });

    it('serves the details of the current task to a client without a stream', async () => {
      const { app, room, host, send } = await setup();
      const cookie = await joinAi(send);
      const read = () => app.request(`${POKER}/api/details`, { headers: { cookie } });
      expect(await (await read()).json()).toBeNull();
      await host('/api/host/task', { task: TASK });
      await vi.waitFor(() => expect(room.currentDetails()?.loading).toBe(false));

      expect((await app.request(`${POKER}/api/details`)).status).toBe(401);
      const details = await (await read()).json();
      expect(details).toMatchObject({
        ref: 'acme/api#1',
        details: { description: 'Context.', definitionOfDone: '- [ ] It exports' },
      });
      room.kick('p1');
      expect((await read()).status).toBe(401);
    });
  });

  it('writes no label when the content of the edit is refused', async () => {
    const { room, host, kanbaiTask } = await setup();
    await host('/api/host/task', { task: TASK });
    await vi.waitFor(() => expect(room.currentDetails()?.loading).toBe(false));

    const refused = await host('/api/host/details', {
      ref: 'acme/api#1',
      title: 'Mine',
      priority: 'critical',
      base: { ...BASE, title: 'An older title' },
    });

    expect(refused.status).toBe(422);
    expect(await kanbaiTask()).toMatchObject({ title: 'Export the report', priority: 'normal' });
  });

  it('refuses a priority edit over a priority changed on the forge since', async () => {
    const { room, host, kanbaiTask, forge } = await setup();
    await host('/api/host/task', { task: TASK });
    await vi.waitFor(() => expect(room.currentDetails()?.loading).toBe(false));
    await forge.addLabels('acme/api', 1, ['priority:critical']);

    const refused = await host('/api/host/details', {
      ref: 'acme/api#1',
      priority: 'low',
      base: BASE,
    });

    expect(refused.status).toBe(422);
    expect(await errorOf(refused)).toMatchObject({
      code: 'content-changed',
      message: expect.stringContaining('priority') as unknown,
    });
    expect((await kanbaiTask()).priority).toBe('critical');
  });

  it('shows the issue as the forge has it after a refusal, past KanbAI cache', async () => {
    const { room, host, forge } = await setup();
    await host('/api/host/task', { task: TASK });
    await vi.waitFor(() => expect(room.currentDetails()?.loading).toBe(false));
    await forge.updateIssue('acme/api', 1, { title: 'Renamed on the forge' });

    const refused = await host('/api/host/details', {
      ref: 'acme/api#1',
      title: 'Mine',
      base: BASE,
    });

    expect(refused.status).toBe(422);
    expect(room.currentDetails()?.details).toMatchObject({ title: 'Renamed on the forge' });
    const retried = await host('/api/host/details', {
      ref: 'acme/api#1',
      title: 'Mine',
      base: { ...BASE, title: 'Renamed on the forge' },
    });
    expect(retried.status).toBe(204);
  });

  it('refuses a host command sent for a round the table has left', async () => {
    const { room, host } = await setup();
    room.enqueue([
      TASK,
      { ...TASK, ref: 'acme/api#2', number: 2, url: 'https://github.com/acme/api/issues/2' },
      { ...TASK, ref: 'acme/api#3', number: 3, url: 'https://github.com/acme/api/issues/3' },
    ]);
    const late = room.snapshot().round;
    room.next();

    for (const path of ['/api/host/next', '/api/host/reveal', '/api/host/revote']) {
      const refused = await host(path, { round: late });
      expect(refused.status).toBe(409);
      expect((await errorOf(refused)).code).toBe('round-changed');
    }
    const timer = await host('/api/host/timer', { round: late, seconds: 30 });
    expect(timer.status).toBe(409);
    expect(room.snapshot()).toMatchObject({ phase: 'voting', task: { ref: 'acme/api#2' } });
    expect(room.snapshot().queue.map((task) => task.ref)).toEqual(['acme/api#3']);
  });

  it('answers a request too large or not JSON as the client error it is', async () => {
    const { app, join } = await setup();
    const cookie = await join('Ada');
    const post = (body: string) =>
      Promise.resolve(
        app.request(POKER + '/api/profile', {
          method: 'POST',
          headers: {
            'content-type': 'application/json',
            'x-poker-request': '1',
            origin: POKER,
            cookie,
          },
          body,
        }),
      );
    const errors = vi.spyOn(console, 'error').mockImplementation(() => undefined);

    const large = await post(JSON.stringify({ name: 'x'.repeat(1024 * 1024 + 1) }));
    const broken = await post('{not json');

    expect(large.status).toBe(413);
    expect((await errorOf(large)).code).toBe('too-large');
    expect(broken.status).toBe(400);
    expect((await errorOf(broken)).code).toBe('invalid-request');
    expect(errors).not.toHaveBeenCalled();
    errors.mockRestore();
  });

  it('lets a facilitator whose session was replaced sign out', async () => {
    const { app, hostCookie } = await setup();
    const logout = (cookie: string) =>
      Promise.resolve(
        app.request(POKER + '/api/host/logout', {
          method: 'POST',
          headers: { 'x-poker-request': '1', origin: POKER, cookie },
        }),
      );

    expect((await logout('poker-facilitator=replaced')).status).toBe(204);
    const check = await app.request(POKER + '/api/host/check', { headers: { cookie: hostCookie } });
    expect(check.status).toBe(204);
    expect((await logout(hostCookie)).status).toBe(204);
    const after = await app.request(POKER + '/api/host/check', { headers: { cookie: hostCookie } });
    expect(after.status).toBe(403);
  });

  it('queues a task of a bracketed IPv6 host, and refuses dot segments', async () => {
    const { room, host } = await setup();
    const ipv6 = { ...TASK, ref: '[::1]:8443/acme/api#1', host: '[::1]:8443' };

    expect((await host('/api/host/queue', { tasks: [ipv6] })).status).toBe(204);
    expect(room.currentTask()?.host).toBe('[::1]:8443');
    for (const bad of [
      { host: '..', path: 'acme/api' },
      { host: 'github.com', path: '../health' },
      { host: 'github.com', path: 'acme/..' },
    ]) {
      expect((await host('/api/host/task', { task: { ...TASK, ...bad } })).status).toBe(400);
    }
  });

  it('streams a vote as one hidden player update regardless of queue size', async () => {
    const { app, room, send, join } = await setup();
    const cookie = await join('Ada');
    room.setAutoReveal(false);
    room.enqueue(Array.from({ length: 200 }, (_, i) => ({ ...TASK, ref: 'private#' + String(i) })));
    const response = await app.request(POKER + '/api/events', { headers: { cookie } });
    const reader = (response.body as ReadableStream<Uint8Array>).getReader();
    const read = async () => new TextDecoder().decode((await reader.read()).value);
    try {
      expect(await read()).toContain('event: hello');
      expect(await read()).not.toContain('private#199');
      expect(await read()).toContain('event: details');
      await send('/api/vote', { card: '5' }, { cookie });
      let update = await read();
      while (!update.startsWith('event: player')) update = await read();
      expect(update).toContain('"voted":true,"card":null');
      expect(update).not.toContain('private#');
      expect(update.length).toBeLessThan(300);
    } finally {
      await reader.cancel();
    }
  });

  it('rejects foreign writes and expires facilitator access', async () => {
    const { send, host } = await setup();
    expect(
      (await send('/api/join', { name: 'Bob' }, { origin: 'https://example.com' })).status,
    ).toBe(403);
    expect((await send('/api/join', { name: 'Bob' }, { 'x-poker-request': '' })).status).toBe(403);
    const clock = vi.spyOn(Date, 'now').mockReturnValue(Date.now() + 2 * 60 * 60 * 1000);
    try {
      expect((await host('/api/host/rotate')).status).toBe(403);
    } finally {
      clock.mockRestore();
    }
  });

  it('requires an invitation, rotates it and never accepts a launch twice', async () => {
    const { app, send, host, ticket, hostCookie } = await setup();
    expect((await send('/api/launch', { ticket })).status).toBe(403);
    expect((await send('/api/join', { name: 'Guest', invite: '' })).status).toBe(403);
    expect((await host('/api/host/rotate')).status).toBe(200);
    expect((await send('/api/join', { name: 'Guest' })).status).toBe(403);
    expect((await host('/api/host/close')).status).toBe(204);
    expect(
      (await app.request(POKER + '/api/host/check', { headers: { cookie: hostCookie } })).status,
    ).toBe(403);
  });

  it('trades a KanbAI invitation ticket once for the team invitation, never for the facilitator', async () => {
    const { app, send, ticket: hostTicket, kanbaiTicket } = await setup();
    const signed = await kanbaiTicket();
    expect((await send('/api/launch', { ticket: signed })).status).toBe(403);
    const exchange = await send('/api/invite', { ticket: signed });
    expect(exchange.status).toBe(200);
    const { invite } = (await exchange.json()) as { invite: string };
    expect(exchange.headers.get('set-cookie')).toBeNull();
    const joined = await send('/api/join', { name: 'Codex', ai: true, invite });
    expect(joined.status).toBe(200);
    const replay = await send('/api/invite', { ticket: signed });
    expect(replay.status).toBe(403);
    expect(((await replay.json()) as ErrorBody).error.code).toBe('invalid-invite-ticket');
    expect((await send('/api/invite', { ticket: await kanbaiTicket('launch') })).status).toBe(403);
    expect((await send('/api/invite', { ticket: hostTicket })).status).toBe(403);
    const session = await app.request(POKER + '/api/host/session', {
      headers: { cookie: joined.headers.get('set-cookie')?.split(';')[0] ?? '' },
    });
    expect(await session.json()).toEqual({ host: false });
  });

  it('never sends private state to a lobby, including a removed seat', async () => {
    const { app, room, join, host } = await setup();
    const cookie = await join('Bob');
    room.enqueue([TASK, { ...TASK, ref: 'secret queue item' }]);
    const lobby = await app.request(POKER + '/api/state');
    expect(lobby.headers.get('x-frame-options')).toBe('DENY');
    expect(await lobby.json()).toEqual({ open: true, name: 'Refinement', playerCount: 1 });
    const seated = await app.request(POKER + '/api/state', { headers: { cookie } });
    expect(await seated.json()).toMatchObject({ task: TASK, queue: [] });
    const response = await app.request(POKER + '/api/events', { headers: { cookie } });
    const reader = (response.body as ReadableStream<Uint8Array>).getReader();
    const read = async () => new TextDecoder().decode((await reader.read()).value);
    try {
      expect(await read()).toContain('event: hello');
      expect(await read()).not.toContain('secret queue item');
      expect(await read()).toContain('event: details');
      await host('/api/host/kick', { playerId: 'p1' });
      let text = await read();
      while (!text.includes('event: lobby')) text = await read();
      room.startTask({ ...TASK, ref: 'private next task' });
      room.open('Renamed');
      expect(await read()).toBe(
        'event: lobby\ndata: {"open":true,"name":"Renamed","playerCount":0}\n\n',
      );
    } finally {
      await reader.cancel();
    }
  });

  it('refuses late votes and decisions even for a revote of the same task', async () => {
    const { room, send, host, join } = await setup();
    const cookie = await join('Ada');
    room.startTask(TASK);
    const round = room.snapshot().round;
    room.revote();
    expect((await send('/api/vote', { card: '3', round }, { cookie })).status).toBe(409);
    expect((await host('/api/host/decide', { ref: TASK.ref, round, points: 3 })).status).toBe(409);
    expect(room.snapshot().players[0]?.voted).toBe(false);
  });
});
