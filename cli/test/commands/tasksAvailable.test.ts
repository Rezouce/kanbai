import { describe, expect, it } from 'vitest';
import { FakeToolCaller, runCli } from '../helpers/index.js';

const task = (id: number, title: string, extra: Record<string, unknown> = {}) => ({
  id,
  title,
  description: null,
  dod: null,
  project: { id: 1, name: 'Alpha' },
  team: { id: 3, name: 'Core' },
  type: { id: 7, name: 'Bug' },
  storyPoints: 3,
  status: 'todo',
  backlogPosition: id,
  blocked: false,
  readyForWork: true,
  approvalCount: 1,
  requiredApprovals: 1,
  creator: { id: 5, name: 'Alice', avatar: null },
  assignees: [],
  version: 1,
  createdAt: '2026-11-20T10:12:00+00:00',
  updatedAt: '2026-11-20T10:12:00+00:00',
  ...extra,
});

describe('kanbai tasks available', () => {
  it('calls list_available_tasks without argument and prints one line per task', async () => {
    const tools = new FakeToolCaller().respond('list_available_tasks', {
      tasks: [
        task(12, 'Corriger la connexion'),
        task(105, 'Exporter le backlog', { storyPoints: 0.5, team: { id: 4, name: 'Ops' }, type: { id: 8, name: 'Feature' } }),
        task(7, 'Sans estimation', { storyPoints: null }),
      ],
    });

    const result = await runCli(['tasks', 'available'], { tools });

    expect(result.code).toBe(0);
    expect(result.stderr).toBe('');
    expect(tools.calls).toEqual([{ name: 'list_available_tasks', args: {} }]);
    expect(result.stdout).toBe(
      [
        'ID   Statut  Équipe  Type     Projet  SP   Titre',
        '12   To do   Core    Bug      Alpha   3    Corriger la connexion',
        '105  To do   Ops     Feature  Alpha   0.5  Exporter le backlog',
        '7    To do   Core    Bug      Alpha   -    Sans estimation',
        '',
        'Détail : kanbai task get <id>   Démarrer : kanbai task start <id>',
        '',
      ].join('\n'),
    );
  });

  it('prints a clear message with code 0 when no task is available', async () => {
    const tools = new FakeToolCaller().respond('list_available_tasks', { tasks: [] });

    const result = await runCli(['tasks', 'available'], { tools });

    expect(result.code).toBe(0);
    expect(result.stdout).toBe('Aucune tâche disponible (To do, non assignée, non bloquée, dans un sprint actif de vos équipes).\n');
    expect(result.stderr).toBe('');
  });

  it('--json prints the structuredContent as is', async () => {
    const content = { tasks: [task(12, 'Corriger la connexion')] };
    const tools = new FakeToolCaller().respond('list_available_tasks', content);

    const result = await runCli(['--json', 'tasks', 'available'], { tools });

    expect(result.code).toBe(0);
    expect(JSON.parse(result.stdout)).toEqual(content);
    expect(result.stdout).toBe(`${JSON.stringify(content, null, 2)}\n`);
  });

  it('prints a refusal on stderr with code 1', async () => {
    const tools = new FakeToolCaller().refuse('list_available_tasks', 'Internal error, the operation was not applied.');

    const result = await runCli(['tasks', 'available'], { tools });

    expect(result.code).toBe(1);
    expect(result.stdout).toBe('');
    expect(result.stderr).toBe('Internal error, the operation was not applied.\n');
  });
});
