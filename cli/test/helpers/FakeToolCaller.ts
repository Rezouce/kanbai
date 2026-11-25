import type { ToolCaller } from '../../src/client.js';
import { ToolError } from '../../src/errors.js';

/** One recorded tool call. */
export interface ToolCall {
  name: string;
  args: Record<string, unknown>;
}

type Responder = (args: Record<string, unknown>) => unknown;

/**
 * Fake MCP client: records the calls and answers with programmed responses or errors.
 *
 * ```ts
 * const tools = new FakeToolCaller()
 *   .respond('get_task', { id: 12, title: 'Fix' })          // every call
 *   .respondOnce('start_task', { id: 12, status: 'in_progress' })
 *   .refuse('finish_task', 'Task not found.');             // isError: true -> ToolError, code 1
 * const result = await runCli(['task', 'get', '12'], { tools });
 * expect(tools.calls).toEqual([{ name: 'get_task', args: { id: 12 } }]);
 * ```
 *
 * A call without a programmed response fails the command with an "Unexpected error" (code 3) that names
 * the tool, so that an unexpected call is visible in the test output.
 */
export class FakeToolCaller implements ToolCaller {
  readonly calls: ToolCall[] = [];
  closed = false;
  private readonly once = new Map<string, Responder[]>();
  private readonly always = new Map<string, Responder>();

  /** Answers every call of `name` with `result` (a structuredContent), or with what `result(args)` returns or throws. */
  respond(name: string, result: unknown): this {
    this.always.set(name, toResponder(result));

    return this;
  }

  /** Answers the next call of `name` only (queued, consumed before the `respond()` answer). */
  respondOnce(name: string, result: unknown): this {
    this.once.set(name, [...(this.once.get(name) ?? []), toResponder(result)]);

    return this;
  }

  /** Every call of `name` throws `error` (e.g. `new AuthError('...')`, `new ConnectionError('...')`). */
  fail(name: string, error: Error): this {
    this.always.set(name, () => {
      throw error;
    });

    return this;
  }

  /** Every call of `name` is a business refusal (`isError: true`) with this text: ToolError, code 1. */
  refuse(name: string, message: string): this {
    return this.fail(name, new ToolError(message));
  }

  /** Arguments of the calls to `name`, in order. */
  argsOf(name: string): Record<string, unknown>[] {
    return this.calls.filter((call) => call.name === name).map((call) => call.args);
  }

  async callTool(name: string, args: object): Promise<unknown> {
    // Deep copy: the test sees the arguments as sent, even if the command mutates them afterwards.
    this.calls.push({ name, args: structuredClone(args) as Record<string, unknown> });
    const queued = this.once.get(name);
    const responder = queued !== undefined && queued.length > 0 ? queued.shift() : this.always.get(name);
    if (responder === undefined) {
      throw new Error(`FakeToolCaller: no response programmed for tool ${name}.`);
    }

    return structuredClone(await responder(args as Record<string, unknown>));
  }

  async close(): Promise<void> {
    this.closed = true;
  }
}

function toResponder(result: unknown): Responder {
  return typeof result === 'function' ? (result as Responder) : () => result;
}
