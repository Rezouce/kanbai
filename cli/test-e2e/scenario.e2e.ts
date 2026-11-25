import { readFile, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { afterAll, beforeAll, describe, expect, it } from 'vitest';
import { type E2eEnvironment, PNG_1X1, e2eEnvironment, kanbai, kanbaiJson, tempDir } from './support.js';

interface Ref {
  id: number;
  name: string;
}
interface Attachment {
  id: number;
  originalName: string;
  mimeType: string;
  size: number;
  context: string;
}
interface Task {
  id: number;
  title: string;
  status: string;
  team: Ref;
  type: Ref;
  project: Ref & { archived: boolean };
  assignees: Ref[];
  attachments: Attachment[];
  comments: Array<{ id: number; author: Ref; attachments?: Attachment[] }>;
  availableTools: string[];
}

/**
 * TASK 206: the agent workflow of docs/cli.md, run with the built binary against a real server
 * (bin/cli-e2e.ps1 prepares a team, a project, a type and an active sprint with one To do task).
 * The steps share state and run in order.
 */
describe('kanbai CLI against a real Kanbai server', () => {
  let env: E2eEnvironment;
  let dir: { path: string; remove: () => Promise<void> };
  let createdTaskId: number;
  let dodImage: Attachment;

  const run = (args: readonly string[], extra: { env?: Record<string, string | undefined>; stdin?: string } = {}) =>
    kanbai(args, { cwd: dir.path, ...extra });
  const runJson = <T>(args: readonly string[]) => kanbaiJson<T>(args, { cwd: dir.path });

  beforeAll(async () => {
    env = e2eEnvironment();
    dir = await tempDir();
    await writeFile(join(dir.path, 'diagram.png'), PNG_1X1);
    await writeFile(join(dir.path, 'report.txt'), 'All checks passed.\n');
    await writeFile(join(dir.path, 'dod.md'), ['The CLI is **tested** against the server:', '', '- `task create` works', '- the image is kept', '', '![Diagram](diagram.png)', ''].join('\n'));
    // The same image in the description and the DoD: sent once, stored once per document by the server.
    await writeFile(join(dir.path, 'description.md'), ['Made by the **e2e** suite.', '', '![Current diagram](diagram.png)', ''].join('\n'));
  });

  afterAll(async () => {
    await dir?.remove();
  });

  it('task prepare lists the project, the team and its type', async () => {
    const preparation = await runJson<{ projects: Ref[]; teams: Array<Ref & { taskTypes: Ref[] }> }>(['task', 'prepare']);

    expect(preparation.projects.map((project) => project.id)).toEqual([env.projectId]);
    expect(preparation.teams.map((team) => team.id)).toEqual([env.teamId]);
    expect(preparation.teams[0]?.taskTypes.map((type) => type.id)).toEqual([env.typeId]);

    const text = await run(['task', 'prepare']);
    expect(text.code).toBe(0);
    expect(text.stdout).toContain('CLI team');
    expect(text.stderr).toBe('');
  });

  it('task create sends a Markdown DoD (@file) and a description citing the same local image', async () => {
    const result = await run([
      'task', 'create',
      '--title', 'Created by the CLI',
      '--team', String(env.teamId),
      '--type', String(env.typeId),
      '--project', String(env.projectId),
      '--dod', '@dod.md',
      '--description', '@description.md',
    ]);

    expect(result.stderr).toBe('');
    expect(result.code).toBe(0);
    const match = /^Task (\d+) created: Created by the CLI$/m.exec(result.stdout);
    expect(match).not.toBeNull();
    createdTaskId = Number(match?.[1]);
  });

  it('task get renders the Markdown and lists the image attachment of each document', async () => {
    const task = await runJson<Task & { description: unknown; dod: unknown }>(['task', 'get', String(createdTaskId)]);

    expect(task.title).toBe('Created by the CLI');
    expect(task.status).toBe('todo');
    expect(task.team.id).toBe(env.teamId);
    expect(task.availableTools).toEqual([]); // backlog task: not in an active sprint
    const images = task.attachments.filter((attachment) => attachment.originalName === 'diagram.png');
    expect(images.map((image) => image.context).sort()).toEqual(['description', 'dod']);
    const descriptionImage = images.find((image) => image.context === 'description') as Attachment;
    dodImage = images.find((image) => image.context === 'dod') as Attachment;
    for (const image of images) {
      expect(image.size).toBe(PNG_1X1.length);
      expect(image.mimeType).toBe('image/png');
    }
    expect(JSON.stringify(task.description)).toContain(`"attachmentId":${descriptionImage.id}`);
    expect(JSON.stringify(task.dod)).toContain(`"attachmentId":${dodImage.id}`);
    expect(JSON.stringify(task.dod)).not.toContain(`"attachmentId":${descriptionImage.id}`);

    const text = await run(['task', 'get', String(createdTaskId)]);
    expect(text.code).toBe(0);
    expect(text.stdout).toContain('## Description');
    expect(text.stdout).toContain('Made by the **e2e** suite.');
    expect(text.stdout).toContain('## DoD');
    expect(text.stdout).toContain('The CLI is **tested** against the server:');
    expect(text.stdout).toContain('- `task create` works');
    expect(text.stdout).toMatch(/!\[Diagram\]\([^)]*\)/);
    expect(text.stdout).toMatch(/!\[Current diagram\]\([^)]*\)/);
    expect(text.stdout).toMatch(/## Attachments \(2\)[\s\S]*diagram\.png[\s\S]*diagram\.png/);
  });

  it('attachment get -o writes the file byte for byte', async () => {
    const target = join(dir.path, 'downloaded.png');
    const written = await runJson<{ id: number; path: string }>(['attachment', 'get', String(dodImage.id), '-o', 'downloaded.png']);

    expect(written.id).toBe(dodImage.id);
    expect(written.path).toBe(target);
    expect((await readFile(target)).equals(PNG_1X1)).toBe(true);

    const toStdout = await run(['attachment', 'get', String(dodImage.id), '-o', '-']);
    expect(toStdout.code).toBe(0);
    expect(toStdout.stdoutBuffer.equals(PNG_1X1)).toBe(true);

    const again = await run(['attachment', 'get', String(dodImage.id), '-o', 'downloaded.png']);
    expect(again.code).toBe(2); // the file exists, no --force
  });

  it('tasks available lists the To do task of the active sprint', async () => {
    const available = await runJson<{ tasks: Array<{ id: number; status: string }> }>(['tasks', 'available']);

    expect(available.tasks.map((task) => task.id)).toEqual([env.taskId]);
    expect(available.tasks[0]?.status).toBe('todo');

    const text = await run(['tasks', 'available']);
    expect(text.code).toBe(0);
    expect(text.stdout).toContain('Ready for the agent');
  });

  it('task start moves the task to In progress and assigns the developer', async () => {
    const started = await runJson<Task>(['task', 'start', String(env.taskId)]);

    expect(started.status).toBe('in_progress');
    expect(started.assignees.map((assignee) => assignee.id)).toEqual([env.developerId]);
  });

  it('comment add posts a Markdown message with a file', async () => {
    const result = await run(['comment', 'add', String(env.taskId), '--message', '-', '--file', 'report.txt'], {
      stdin: 'Work in progress, see the **report**.\n',
    });
    expect(result.stderr).toBe('');
    expect(result.code).toBe(0);

    const task = await runJson<Task>(['task', 'get', String(env.taskId)]);
    expect(task.comments).toHaveLength(1);
    const comment = task.comments[0];
    expect(comment?.author.id).toBe(env.developerId);
    expect(comment?.attachments?.map((attachment) => attachment.originalName)).toEqual(['report.txt']);

    const text = await run(['task', 'get', String(env.taskId)]);
    expect(text.stdout).toContain('Work in progress, see the **report**.');
  });

  it('task finish moves the task to Done', async () => {
    const finished = await runJson<Task>(['task', 'finish', String(env.taskId)]);

    expect(finished.status).toBe('done');
    expect(finished.assignees.map((assignee) => assignee.id)).toEqual([env.developerId]);

    // finish_task returns the task JSON (no availableTools): get_task tells nothing is left to do.
    const task = await runJson<Task>(['task', 'get', String(env.taskId)]);
    expect(task.status).toBe('done');
    expect(task.availableTools).toEqual([]);
  });

  it('a business refusal exits with 1 and prints the server message on stderr', async () => {
    const backlog = await run(['task', 'start', String(createdTaskId)]);
    expect(backlog.code).toBe(1);
    expect(backlog.stdout).toBe('');
    expect(backlog.stderr).toContain('not in an active sprint');

    const doneAgain = await run(['--json', 'task', 'finish', String(env.taskId)]);
    expect(doneAgain.code).toBe(1);
    expect(doneAgain.stdout).toBe('');
    expect(doneAgain.stderr).toContain('cannot move from done to done');

    const unknown = await run(['--json', 'task', 'get', '999999']);
    expect(unknown.code).toBe(1);
    expect(unknown.stdout).toBe('');
    expect(unknown.stderr).toContain('Task not found.');
  });

  it('a wrong token exits with 3 and never prints a token', async () => {
    const wrong = 'wrong-token-0123456789';
    const result = await run(['tasks', 'available'], { env: { KANBAI_TOKEN: wrong } });

    expect(result.code).toBe(3);
    expect(result.stdout).toBe('');
    expect(result.stderr).toContain('Invalid MCP token.');
    expect(result.stderr).not.toContain(wrong);
    expect(result.stderr).not.toContain(env.token);
  });

  it('an unreachable server exits with 3', async () => {
    const result = await run(['tasks', 'available'], { env: { KANBAI_URL: 'http://localhost:1' } });

    expect(result.code).toBe(3);
    expect(result.stdout).toBe('');
    expect(result.stderr).not.toContain(env.token);
  });

  it('a usage error exits with 2 without calling the server', async () => {
    const result = await run(['task', 'get', 'abc'], { env: { KANBAI_URL: 'http://localhost:1' } });

    expect(result.code).toBe(2);
  });
});
