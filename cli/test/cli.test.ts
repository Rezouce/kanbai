import type { Command } from 'commander';
import { describe, expect, it } from 'vitest';
import type { ToolCaller } from '../src/client.js';
import type { Connection } from '../src/config.js';
import type { CommandContext } from '../src/context.js';
import { AuthError, ConnectionError, UsageError } from '../src/errors.js';
import { FakeToolCaller, runCli, tempDir } from './helpers/index.js';

const TOKEN = 'tok_0123456789abcdefWXYZ';

/** Test-only command `probe <tool>`: calls the tool with {id: 1} and prints "ok <title>" or the JSON. */
function probe(program: Command, ctx: CommandContext): void {
  program
    .command('probe')
    .argument('<tool>')
    .action(async (tool: string) => {
      const result = (await ctx.callTool(tool, { id: 1 })) as { title?: string };
      ctx.output.result(result, () => ctx.output.line(`ok ${result.title ?? ''}`));
    });
}

describe('run', () => {
  it('prints the help and the version with code 0', async () => {
    const help = await runCli(['--help']);
    expect(help.code).toBe(0);
    for (const command of ['config', 'tasks', 'task', 'attachment', 'comment']) {
      expect(help.stdout).toContain(command);
    }
    expect(help.stdout).toContain('--json');

    const version = await runCli(['--version']);
    expect(version.code).toBe(0);
    expect(version.stdout).toMatch(/^\d+\.\d+\.\d+\n$/);
  });

  it('lists every command of the contract in the help of its group', async () => {
    expect((await runCli(['task', '--help'])).stdout).toMatch(/get[\s\S]*prepare[\s\S]*create[\s\S]*start[\s\S]*finish/);
    expect((await runCli(['tasks', '--help'])).stdout).toContain('available');
    expect((await runCli(['attachment', '--help'])).stdout).toContain('get');
    expect((await runCli(['comment', '--help'])).stdout).toContain('add');
    expect((await runCli(['config', '--help'])).stdout).toMatch(/set[\s\S]*show/);
  });

  it('exits with code 2 on usage errors detected by commander', async () => {
    const unknown = await runCli(['nope']);
    expect(unknown.code).toBe(2);
    expect(unknown.stderr).toContain("unknown command 'nope'");

    expect((await runCli([])).code).toBe(2);
    expect((await runCli(['task'])).code).toBe(2);

    const missingArgument = await runCli(['task', 'get']);
    expect(missingArgument.code).toBe(2);
    expect(missingArgument.stderr).toContain("missing required argument 'id'");

    const missingOption = await runCli(['task', 'create', '--title', 'T']);
    expect(missingOption.code).toBe(2);
    expect(missingOption.stderr).toContain('required option');
  });

  it('prints the result of a tool, then closes the tool caller', async () => {
    const tools = new FakeToolCaller().respond('get_task', { id: 1, title: 'Fix login' });

    const result = await runCli(['probe', 'get_task'], { tools, extend: probe });

    expect(result).toMatchObject({ code: 0, stdout: 'ok Fix login\n', stderr: '' });
    expect(tools.calls).toEqual([{ name: 'get_task', args: { id: 1 } }]);
    expect(tools.closed).toBe(true);
  });

  it('--json prints the structuredContent as indented JSON and nothing else, before or after the command', async () => {
    const content = { id: 1, title: 'Fix login', tags: ['a'] };
    const tools = new FakeToolCaller().respond('get_task', content);

    for (const argv of [['--json', 'probe', 'get_task'], ['probe', 'get_task', '--json']]) {
      const result = await runCli(argv, { tools, extend: probe });
      expect(result.code).toBe(0);
      expect(result.stdout).toBe(`${JSON.stringify(content, null, 2)}\n`);
      expect(JSON.parse(result.stdout)).toEqual(content);
      expect(result.stderr).toBe('');
    }
  });

  it('prints a business refusal as is on stderr with code 1', async () => {
    const tools = new FakeToolCaller().refuse('start_task', 'Task 1 is blocked.');

    const result = await runCli(['probe', 'start_task'], { tools, extend: probe });

    expect(result).toMatchObject({ code: 1, stdout: '', stderr: 'Task 1 is blocked.\n' });
  });

  it('exits with code 3 on authentication and connection errors, code 2 on usage errors', async () => {
    const tools = new FakeToolCaller()
      .fail('a', new AuthError('Authentication refused by the Kanbai server (Invalid MCP token.): check the MCP token.'))
      .fail('b', new ConnectionError('Cannot reach the Kanbai server at http://localhost:1/mcp (ECONNREFUSED).'))
      .fail('c', new UsageError('Cannot read file x.png.'));

    const auth = await runCli(['probe', 'a'], { tools, extend: probe });
    expect(auth.code).toBe(3);
    expect(auth.stderr).toContain('Invalid MCP token.');
    expect((await runCli(['probe', 'b'], { tools, extend: probe })).code).toBe(3);
    expect((await runCli(['probe', 'c'], { tools, extend: probe })).code).toBe(2);
  });

  it('reports an unexpected exception with code 3', async () => {
    const tools = new FakeToolCaller().fail('get_task', new TypeError('boom'));

    const result = await runCli(['probe', 'get_task'], { tools, extend: probe });

    expect(result).toMatchObject({ code: 3, stderr: 'Unexpected error: boom\n' });
  });

  it('resolves the connection on the first tool call (option > env > file) and gives it to the tool caller', async () => {
    const dir = await tempDir();
    await runCli(['config', 'set', '--url', 'https://file.internal', '--token', 'file-token-1234'], { env: { XDG_CONFIG_HOME: dir } });
    const connections: Connection[] = [];
    const createToolCaller = (connection: Connection): ToolCaller => {
      connections.push(connection);

      return new FakeToolCaller().respond('get_task', { title: 'x' });
    };

    await runCli(['probe', 'get_task'], { env: { XDG_CONFIG_HOME: dir }, createToolCaller, extend: probe });
    await runCli(['probe', 'get_task'], { env: { XDG_CONFIG_HOME: dir, KANBAI_TOKEN: 'env-token' }, createToolCaller, extend: probe });
    await runCli(['--url', 'http://localhost:8000/', 'probe', 'get_task'], {
      env: { XDG_CONFIG_HOME: dir, KANBAI_URL: 'https://env.internal' },
      createToolCaller,
      extend: probe,
    });

    expect(connections).toEqual([
      { url: 'https://file.internal', token: 'file-token-1234' },
      { url: 'https://file.internal', token: 'env-token' },
      { url: 'http://localhost:8000', token: 'file-token-1234' },
    ]);
  });

  it('is a usage error (code 2) when no URL or token is configured, without creating a client', async () => {
    const dir = await tempDir();
    let created = false;

    const result = await runCli(['probe', 'get_task'], {
      env: { XDG_CONFIG_HOME: dir },
      createToolCaller: () => {
        created = true;

        return new FakeToolCaller();
      },
      extend: probe,
    });

    expect(result.code).toBe(2);
    expect(result.stderr).toContain('No Kanbai server URL configured');
    expect(created).toBe(false);
  });

  it('never prints the token, even when an error message contains it', async () => {
    const leaky = new FakeToolCaller().fail('get_task', new ConnectionError(`Rejected Bearer ${TOKEN}`));

    for (const options of [{ env: { KANBAI_TOKEN: TOKEN } }, { argv: ['--token', TOKEN] }]) {
      const result = await runCli([...(options.argv ?? []), 'probe', 'get_task'], {
        tools: leaky,
        extend: probe,
        env: options.env ?? {},
      });
      expect(result.code).toBe(3);
      expect(result.stderr).toBe('Rejected Bearer ***\n');
    }
  });
});
