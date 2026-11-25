import { Client } from '@modelcontextprotocol/sdk/client/index.js';
import { StreamableHTTPClientTransport, StreamableHTTPError } from '@modelcontextprotocol/sdk/client/streamableHttp.js';
import { UnauthorizedError } from '@modelcontextprotocol/sdk/client/auth.js';
import type { FetchLike } from '@modelcontextprotocol/sdk/shared/transport.js';
import { McpError } from '@modelcontextprotocol/sdk/types.js';
import { type Connection, mcpEndpoint } from './config.js';
import { AuthError, CliError, ConnectionError, ToolError } from './errors.js';
import { VERSION } from './version.js';

/**
 * Calls an MCP tool of the Kanbai server. Resolves with the tool's `structuredContent`; rejects with
 * ToolError (business refusal, `isError: true`, message = tool text, code 1), AuthError (401, code 3)
 * or ConnectionError (server unreachable or unexpected response, code 3).
 *
 * The real implementation is KanbaiClient; the tests inject a FakeToolCaller (test/helpers).
 */
export interface ToolCaller {
  callTool(name: string, args: object): Promise<unknown>;
  /** Releases the connection (called once by `run()` after the command). */
  close?(): Promise<void>;
}

export interface KanbaiClientOptions extends Connection {
  /** fetch implementation (tests); defaults to the global fetch. */
  fetch?: FetchLike;
  /** Timeout of one tool call, in milliseconds (default 60 s). */
  timeoutMs?: number;
}

/**
 * MCP client of the Kanbai server over Streamable HTTP (`POST <url>/mcp`, `Authorization: Bearer`).
 * Connects lazily (initialize handshake, `Mcp-Session-Id` kept by the SDK transport) on the first call.
 */
export class KanbaiClient implements ToolCaller {
  private readonly endpoint: string;
  private connecting: Promise<Client> | undefined;
  private transport: StreamableHTTPClientTransport | undefined;

  constructor(private readonly options: KanbaiClientOptions) {
    this.endpoint = mcpEndpoint(options.url);
  }

  async callTool(name: string, args: object): Promise<unknown> {
    try {
      const client = await this.connect();
      const result = await client.callTool(
        { name, arguments: args as Record<string, unknown> },
        undefined,
        this.options.timeoutMs !== undefined ? { timeout: this.options.timeoutMs } : undefined,
      );
      if (result.isError === true) {
        throw new ToolError(toolText(result.content) || `The tool ${name} refused the operation.`);
      }
      if (result.structuredContent === undefined || result.structuredContent === null) {
        throw new ConnectionError(`Unexpected response from the server: the tool ${name} returned no structured content.`);
      }

      return result.structuredContent;
    } catch (error) {
      throw this.translate(error);
    }
  }

  async close(): Promise<void> {
    const connecting = this.connecting;
    this.connecting = undefined;
    if (connecting === undefined) {
      return;
    }
    try {
      const client = await connecting;
      try {
        await this.transport?.terminateSession();
      } catch {
        // The session expires on the server anyway.
      }
      await client.close();
    } catch {
      // Connection never established: nothing to release.
    }
  }

  private connect(): Promise<Client> {
    if (this.connecting === undefined) {
      const transport = new StreamableHTTPClientTransport(new URL(this.endpoint), {
        requestInit: { headers: { Authorization: `Bearer ${this.options.token}` } },
        ...(this.options.fetch !== undefined ? { fetch: this.options.fetch } : {}),
      });
      const client = new Client({ name: 'kanbai-cli', version: VERSION });
      // Errors of the optional background SSE stream must not reach the console.
      client.onerror = () => {};
      this.transport = transport;
      this.connecting = client.connect(transport).then(() => client);
    }

    return this.connecting;
  }

  private translate(error: unknown): CliError {
    const redact = (text: string): string => redactToken(text, this.options.token);
    if (error instanceof CliError) {
      return error;
    }
    if (error instanceof UnauthorizedError || (error instanceof StreamableHTTPError && error.code === 401)) {
      const reason = serverErrorText(error.message);

      return new AuthError(
        redact(`Authentication refused by the Kanbai server${reason ? ` (${reason})` : ''}: check the MCP token.`),
      );
    }
    if (error instanceof StreamableHTTPError) {
      const status = error.code !== undefined && error.code > 0 ? `HTTP ${error.code}` : 'invalid response';

      return new ConnectionError(redact(`Unexpected response from the Kanbai server at ${this.endpoint} (${status}): ${error.message}`));
    }
    if (error instanceof McpError) {
      return new ConnectionError(redact(`Unexpected response from the Kanbai server: ${error.message}`));
    }
    const cause = networkCause(error);

    return new ConnectionError(redact(`Cannot reach the Kanbai server at ${this.endpoint}${cause ? ` (${cause})` : ''}.`));
  }
}

/** Text of a tool result: the `text` content blocks joined by newlines. */
export function toolText(content: unknown): string {
  if (!Array.isArray(content)) {
    return '';
  }

  return content
    .filter((block): block is { type: 'text'; text: string } => block?.type === 'text' && typeof block.text === 'string')
    .map((block) => block.text)
    .join('\n');
}

/** Replaces every occurrence of the token by `***` (defense in depth: the token never reaches an output). */
export function redactToken(text: string, token: string): string {
  return token === '' ? text : text.split(token).join('***');
}

function serverErrorText(message: string): string | undefined {
  return /"error"\s*:\s*"([^"]*)"/.exec(message)?.[1];
}

function networkCause(error: unknown): string | undefined {
  let current: unknown = error;
  for (let depth = 0; depth < 5 && typeof current === 'object' && current !== null; depth++) {
    if ('code' in current && typeof current.code === 'string') {
      return current.code;
    }
    current = 'cause' in current ? current.cause : undefined;
  }

  return error instanceof Error ? error.message : undefined;
}
