import { describe, expect, it } from 'vitest';
import { FakeToolCaller, runCli } from '../helpers/index.js';

// Stub registered by TASK 201; TASK 204 replaces this file with the tests of the real command.
describe('kanbai task create', () => {
  it('is registered and not implemented yet (code 2, no tool call)', async () => {
    const tools = new FakeToolCaller();
    const result = await runCli(['task', 'create', '--title', 'T', '--team', '1', '--type', '2', '--project', '3', '--dod', 'Done', '--description', 'D', '--file', 'a.txt', '--file', 'b.txt'], { tools });

    expect(result.code).toBe(2);
    expect(result.stderr).toBe('Not implemented yet.\n');
    expect(result.stdout).toBe('');
    expect(tools.calls).toEqual([]);
  });
});
