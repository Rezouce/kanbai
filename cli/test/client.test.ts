import { randomUUID } from 'node:crypto';
import { type IncomingMessage, type Server as HttpServer, type ServerResponse, createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { Server } from '@modelcontextprotocol/sdk/server/index.js';
import { StreamableHTTPServerTransport } from '@modelcontextprotocol/sdk/server/streamableHttp.js';
import { CallToolRequestSchema, ListToolsRequestSchema, isInitializeRequest } from '@modelcontextprotocol/sdk/types.js';
import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { KanbaiClient } from '../src/client.js';
import { AuthError, ConnectionError, ToolError } from '../src/errors.js';

const TOKEN = 'tok_0123456789abcdefWXYZ';

/**
 * In-process MCP server over Streamable HTTP with sessions (like symfony/mcp-bundle in handshake mode):
 * `POST /mcp`, Bearer token checked before the protocol (401 JSON body like the Kanbai firewall).
 */
class FakeKanbaiServer {
  readonly requests: Array<{ method: string; authorization: string | undefined; sessionId: string | undefined }> = [];
  private readonly transports = new Map<string, StreamableHTTPServerTransport>();
  private http: HttpServer | undefined;
  url = '';

  async start(): Promise<void> {
    this.http = createServer((req, res) => void this.handle(req, res));
    await new Promise<void>((resolve) => this.http!.listen(0, '127.0.0.1', resolve));
    this.url = `http://127.0.0.1:${(this.http.address() as AddressInfo).port}`;
  }

  async stop(): Promise<void> {
    for (const transport of this.transports.values()) {
      await transport.close();
    }
    this.http?.closeAllConnections();
    await new Promise<void>((resolve) => this.http!.close(() => resolve()));
  }

  private async handle(req: IncomingMessage, res: ServerResponse): Promise<void> {
    const sessionId = req.headers['mcp-session-id'] as string | undefined;
    this.requests.push({ method: req.method ?? '', authorization: req.headers.authorization, sessionId });
    if (req.url !== '/mcp') {
      res.writeHead(404).end('Not found');

      return;
    }
    if (req.headers.authorization !== `Bearer ${TOKEN}`) {
      res.writeHead(401, { 'Content-Type': 'application/json' }).end(JSON.stringify({ error: 'Invalid MCP token.' }));

      return;
    }
    if (req.method === 'GET') {
      res.writeHead(405).end();

      return;
    }
    const body = req.method === 'POST' ? JSON.parse(await readBody(req)) : undefined;
    let transport = sessionId !== undefined ? this.transports.get(sessionId) : undefined;
    if (transport === undefined) {
      if (req.method !== 'POST' || !isInitializeRequest(body)) {
        res.writeHead(400).end();

        return;
      }
      transport = new StreamableHTTPServerTransport({
        sessionIdGenerator: () => randomUUID(),
        onsessioninitialized: (id) => {
          this.transports.set(id, transport!);
        },
      });
      await this.createMcpServer().connect(transport);
    }
    await transport.handleRequest(req, res, body);
  }

  private createMcpServer(): Server {
    const server = new Server({ name: 'kanbai', version: '1.0.0' }, { capabilities: { tools: {} } });
    server.setRequestHandler(ListToolsRequestSchema, async () => ({ tools: [] }));
    server.setRequestHandler(CallToolRequestSchema, async (request) => {
      const args = request.params.arguments ?? {};
      switch (request.params.name) {
        case 'get_task':
          return {
            content: [{ type: 'text', text: JSON.stringify({ id: args.id, title: 'Fix login' }) }],
            structuredContent: { id: args.id, title: 'Fix login' },
          };
        case 'start_task':
          return { content: [{ type: 'text', text: 'Task 3 is blocked.' }], isError: true };
        case 'no_structured':
          return { content: [{ type: 'text', text: 'plain' }] };
        default:
          throw new Error(`Unknown tool ${request.params.name}`);
      }
    });

    return server;
  }
}

function readBody(req: IncomingMessage): Promise<string> {
  return new Promise((resolve, reject) => {
    let data = '';
    req.setEncoding('utf8');
    req.on('data', (chunk: string) => (data += chunk));
    req.on('end', () => resolve(data));
    req.on('error', reject);
  });
}

describe('KanbaiClient', () => {
  const server = new FakeKanbaiServer();
  beforeAll(() => server.start());
  afterAll(() => server.stop());

  it('initializes a session with the Bearer token and returns the structuredContent', async () => {
    const client = new KanbaiClient({ url: `${server.url}/`, token: TOKEN });
    const first = server.requests.length;

    try {
      expect(await client.callTool('get_task', { id: 12 })).toEqual({ id: 12, title: 'Fix login' });
      expect(await client.callTool('get_task', { id: 13 })).toEqual({ id: 13, title: 'Fix login' });
    } finally {
      await client.close();
    }

    const requests = server.requests.slice(first);
    expect(requests.every((request) => request.authorization === `Bearer ${TOKEN}`)).toBe(true);
    // initialize without session, then every request carries the Mcp-Session-Id, DELETE on close.
    expect(requests[0]).toMatchObject({ method: 'POST', sessionId: undefined });
    const sessionId = requests[1]?.sessionId;
    expect(sessionId).toBeDefined();
    expect(requests.slice(1).every((request) => request.sessionId === sessionId)).toBe(true);
    expect(requests.at(-1)?.method).toBe('DELETE');
  });

  it('turns a tool error (isError: true) into a ToolError carrying the tool text', async () => {
    const client = new KanbaiClient({ url: server.url, token: TOKEN });
    try {
      await expect(client.callTool('start_task', { id: 3 })).rejects.toThrow(new ToolError('Task 3 is blocked.'));
    } finally {
      await client.close();
    }
  });

  it('turns a result without structuredContent into a ConnectionError', async () => {
    const client = new KanbaiClient({ url: server.url, token: TOKEN });
    try {
      await expect(client.callTool('no_structured', {})).rejects.toThrow(ConnectionError);
    } finally {
      await client.close();
    }
  });

  it('turns a JSON-RPC error into a ConnectionError', async () => {
    const client = new KanbaiClient({ url: server.url, token: TOKEN });
    try {
      await expect(client.callTool('unknown_tool', {})).rejects.toThrow(ConnectionError);
    } finally {
      await client.close();
    }
  });

  it('turns a 401 into an AuthError with the server reason, without the token', async () => {
    const wrong = 'wrong-token-SECRET';
    const client = new KanbaiClient({ url: server.url, token: wrong });
    try {
      const error = await client.callTool('get_task', { id: 1 }).catch((e: unknown) => e);
      expect(error).toBeInstanceOf(AuthError);
      expect((error as AuthError).message).toContain('Invalid MCP token.');
      expect((error as AuthError).message).not.toContain(wrong);
    } finally {
      await client.close();
    }
  });

  it('turns an HTTP error (no MCP endpoint) into a ConnectionError', async () => {
    const client = new KanbaiClient({ url: `${server.url}/elsewhere`, token: TOKEN });
    try {
      await expect(client.callTool('get_task', { id: 1 })).rejects.toThrow(ConnectionError);
    } finally {
      await client.close();
    }
  });

  it('turns an unreachable server into a ConnectionError naming the endpoint', async () => {
    const closed = createServer();
    await new Promise<void>((resolve) => closed.listen(0, '127.0.0.1', resolve));
    const port = (closed.address() as AddressInfo).port;
    await new Promise<void>((resolve) => closed.close(() => resolve()));
    const client = new KanbaiClient({ url: `http://127.0.0.1:${port}`, token: TOKEN });

    try {
      await expect(client.callTool('get_task', { id: 1 })).rejects.toThrow(
        new RegExp(`Cannot reach the Kanbai server at http://127\\.0\\.0\\.1:${port}/mcp`),
      );
    } finally {
      await client.close();
    }
  });
});
