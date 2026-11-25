import { describe, expect, it } from 'vitest';
import { FakeToolCaller, runCli } from '../helpers/index.js';

// Stub registered by TASK 201; TASK 204 replaces this file with the tests of the real command.
describe('kanbai comment add', () => {
  it('is registered and not implemented yet (code 2, no tool call)', async () => {
    const tools = new FakeToolCaller();
    const result = await runCli(['comment', 'add', '12', '--message', 'Hello', '--file', 'a.txt'], { tools });

    expect(result.code).toBe(2);
    expect(result.stderr).toBe('Not implemented yet.\n');
    expect(result.stdout).toBe('');
    expect(tools.calls).toEqual([]);
  });
});
