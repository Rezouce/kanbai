import { describe, expect, it } from 'vitest';
import { FakeToolCaller, runCli } from '../helpers/index.js';

const preparation = {
  projects: [
    { id: 1, name: 'Alpha', url: null, archived: false },
    { id: 12, name: 'Beta', url: 'https://beta.example', archived: false },
  ],
  teams: [
    { id: 3, name: 'Core', archived: false, taskTypes: [{ id: 7, name: 'Bug' }, { id: 11, name: 'Feature' }] },
    { id: 4, name: 'Ops', archived: false, taskTypes: [] },
  ],
};

describe('kanbai task prepare', () => {
  it('calls prepare_task_creation and lists the projects, then the teams with their types', async () => {
    const tools = new FakeToolCaller().respond('prepare_task_creation', preparation);

    const result = await runCli(['task', 'prepare'], { tools });

    expect(result.code).toBe(0);
    expect(result.stderr).toBe('');
    expect(tools.calls).toEqual([{ name: 'prepare_task_creation', args: {} }]);
    expect(result.stdout).toBe(
      [
        'Projets actifs (--project <id>) :',
        '  1   Alpha',
        '  12  Beta',
        '',
        'Vos équipes (--team <id>) et leurs types de tâche (--type <id>) :',
        '  3  Core',
        '      type 7   Bug',
        '      type 11  Feature',
        '  4  Ops',
        '      (aucun type de tâche : impossible de créer une tâche dans cette équipe)',
        '',
      ].join('\n'),
    );
  });

  it('says when there is no project or no team', async () => {
    const tools = new FakeToolCaller().respond('prepare_task_creation', { projects: [], teams: [] });

    const result = await runCli(['task', 'prepare'], { tools });

    expect(result.code).toBe(0);
    expect(result.stdout).toContain('  (aucun projet actif)\n');
    expect(result.stdout).toContain('  (aucune équipe)\n');
  });

  it('--json prints the structuredContent as is', async () => {
    const tools = new FakeToolCaller().respond('prepare_task_creation', preparation);

    const result = await runCli(['task', 'prepare', '--json'], { tools });

    expect(result.code).toBe(0);
    expect(result.stdout).toBe(`${JSON.stringify(preparation, null, 2)}\n`);
  });

  it('prints a refusal on stderr with code 1', async () => {
    const tools = new FakeToolCaller().refuse('prepare_task_creation', 'Internal error, the operation was not applied.');

    const result = await runCli(['task', 'prepare'], { tools });

    expect(result.code).toBe(1);
    expect(result.stdout).toBe('');
    expect(result.stderr).toBe('Internal error, the operation was not applied.\n');
  });
});
