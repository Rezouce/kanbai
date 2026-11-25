import { describe, expect, it } from 'vitest';
import { FakeToolCaller, runCli } from '../helpers/index.js';

const task = {
  id: 12,
  title: 'Fix login',
  status: 'done',
  assignees: [
    { id: 3, name: 'Alice', avatar: null },
    { id: 4, name: 'Bob', avatar: null },
  ],
};

describe('kanbai task finish', () => {
  it('calls finish_task with the integer ID and prints the new status and the assignees', async () => {
    const tools = new FakeToolCaller().respond('finish_task', task);
    const result = await runCli(['task', 'finish', '12'], { tools });

    expect(result.code).toBe(0);
    expect(tools.calls).toEqual([{ name: 'finish_task', args: { id: 12 } }]);
    expect(result.stdout).toBe('Task 12 finished: Done\nAssignees: Alice (#3), Bob (#4)\n');
    expect(result.stderr).toBe('');
  });

  it('prints "none" without assignees', async () => {
    const tools = new FakeToolCaller().respond('finish_task', { ...task, assignees: [] });
    const result = await runCli(['task', 'finish', '12'], { tools });

    expect(result.stdout).toBe('Task 12 finished: Done\nAssignees: none\n');
  });

  it('prints the returned task with --json, nothing else', async () => {
    const tools = new FakeToolCaller().respond('finish_task', task);
    const result = await runCli(['--json', 'task', 'finish', '12'], { tools });

    expect(result.code).toBe(0);
    expect(JSON.parse(result.stdout)).toEqual(task);
  });

  it('prints a business refusal on stderr (code 1)', async () => {
    const tools = new FakeToolCaller().refuse('finish_task', 'You are not an assignee of task 12.');
    const result = await runCli(['task', 'finish', '12'], { tools });

    expect(result.code).toBe(1);
    expect(result.stderr).toBe('You are not an assignee of task 12.\n');
    expect(result.stdout).toBe('');
  });

  it('refuses a non-integer ID (code 2, no call)', async () => {
    const tools = new FakeToolCaller();
    const result = await runCli(['task', 'finish', '12a'], { tools });

    expect(result.code).toBe(2);
    expect(result.stderr).toBe('Task ID must be a positive integer, got "12a".\n');
    expect(tools.calls).toEqual([]);
  });
});
