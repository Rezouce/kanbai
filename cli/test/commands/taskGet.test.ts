import { describe, expect, it } from 'vitest';
import type { TipTapDoc, TipTapNode } from '../../src/richtext/index.js';
import { FakeToolCaller, runCli } from '../helpers/index.js';

const alice = { id: 5, name: 'Alice', avatar: null };
const bob = { id: 6, name: 'Bob', avatar: '/api/developers/6/avatar' };

const textParagraph = (text: string): TipTapNode => ({ type: 'paragraph', content: [{ type: 'text', text }] });
const paragraph = (text: string): TipTapDoc => ({ type: 'doc', content: [textParagraph(text)] });

const attachment = (id: number, originalName: string, mimeType: string, size: number, context: string) => ({
  id,
  originalName,
  mimeType,
  size,
  context,
  uploadedBy: alice,
  createdAt: '2026-11-20T10:12:00+00:00',
});

/** get_task result (TaskRetrieval shape: no actions, no attachment url, full project). */
const detail = (extra: Record<string, unknown> = {}) => ({
  id: 12,
  title: 'Corriger la connexion',
  description: paragraph('La connexion échoue.'),
  dod: paragraph('Les tests passent.'),
  project: { id: 1, name: 'Alpha', url: null, archived: false },
  team: { id: 3, name: 'Core' },
  type: { id: 7, name: 'Bug' },
  storyPoints: 3,
  status: 'in_progress',
  backlogPosition: 1,
  blocked: false,
  readyForWork: true,
  approvalCount: 1,
  requiredApprovals: 2,
  creator: bob,
  assignees: [alice, bob],
  version: 4,
  createdAt: '2026-11-18T08:30:00+00:00',
  updatedAt: '2026-11-20T10:12:00+00:00',
  approvals: [alice],
  comments: [
    {
      id: 40,
      author: bob,
      content: paragraph('Voir le log.'),
      attachments: [attachment(31, 'log.txt', 'text/plain', 1536, 'comment')],
      sprintOccurrence: null,
      createdAt: '2026-11-19T14:05:09+00:00',
      updatedAt: '2026-11-19T14:05:09+00:00',
    },
  ],
  attachments: [
    attachment(30, 'schema.png', 'image/png', 204800, 'description'),
    attachment(32, 'notes.pdf', 'application/pdf', 512, 'task'),
  ],
  blockages: [],
  inActiveSprint: true,
  availableTools: ['finish_task'],
  ...extra,
});

/** Fake docToMarkdown: the texts of the document (TASK 202 is tested on its own). */
const richtext = {
  docToMarkdown: (doc: TipTapDoc | null): string => (doc === null ? '' : `${texts(doc.content)}\n`),
};
function texts(nodes: TipTapNode[] | undefined): string {
  return (nodes ?? []).map((node) => node.text ?? texts(node.content)).join('');
}

describe('kanbai task get', () => {
  it('calls get_task with the integer id and prints header, Markdown, comments, attachments and actions', async () => {
    const tools = new FakeToolCaller().respond('get_task', detail());

    const result = await runCli(['task', 'get', '12'], { tools, richtext });

    expect(result.code).toBe(0);
    expect(result.stderr).toBe('');
    expect(tools.calls).toEqual([{ name: 'get_task', args: { id: 12 } }]);
    expect(result.stdout).toBe(
      [
        'Tâche #12 : Corriger la connexion',
        'Statut :        In progress',
        'Équipe :        Core (#3)',
        'Type :          Bug (#7)',
        'Projet :        Alpha (#1)',
        'Story points :  3',
        'Assignés :      Alice, Bob',
        'Sprint actif :  oui',
        'Blocage :       non',
        'Approvals :     1/2 (Alice), ready for work',
        'Créée par :     Bob, le 2026-11-18 08:30 UTC',
        '',
        '## Description',
        '',
        'La connexion échoue.',
        '',
        '## DoD',
        '',
        'Les tests passent.',
        '',
        '## Commentaires (1)',
        '',
        '### Bob, 2026-11-19 14:05 UTC (#40)',
        '',
        'Voir le log.',
        '',
        'Pièces jointes du commentaire :',
        '  ID  Nom      Type        Taille',
        '  31  log.txt  text/plain  1.5 Ko',
        '',
        '## Pièces jointes (2)',
        '',
        'ID  Nom         Type             Taille  Contexte',
        '30  schema.png  image/png        200 Ko  description',
        '32  notes.pdf   application/pdf  512 o   tâche',
        '',
        'Télécharger : kanbai attachment get <id> [-o <chemin|dossier|->]',
        '',
        '## Actions disponibles',
        '',
        'kanbai task finish 12',
        '',
      ].join('\n'),
    );
  });

  it('shows the current blockage, an archived project, empty documents and no action', async () => {
    const tools = new FakeToolCaller().respond(
      'get_task',
      detail({
        description: null,
        dod: { type: 'doc', content: [] },
        project: { id: 1, name: 'Alpha', url: null, archived: true },
        status: 'todo',
        storyPoints: null,
        assignees: [],
        blocked: true,
        readyForWork: false,
        approvalCount: 0,
        requiredApprovals: null,
        approvals: [],
        comments: [],
        attachments: [],
        blockages: [
          {
            id: 1,
            comment: 'Ancien',
            blockedAt: '2026-11-01T09:00:00.000+00:00',
            blockedBy: bob,
            unblockedAt: '2026-11-02T09:00:00.000+00:00',
            unblockedBy: bob,
          },
          {
            id: 2,
            comment: 'Attend la\nmise à jour',
            blockedAt: '2026-11-21T16:45:00.000+00:00',
            blockedBy: alice,
            unblockedAt: null,
            unblockedBy: null,
          },
        ],
        inActiveSprint: false,
        availableTools: [],
      }),
    );

    const result = await runCli(['task', 'get', '12'], { tools, richtext });

    expect(result.code).toBe(0);
    expect(result.stdout).toContain('Statut :        To do\n');
    expect(result.stdout).toContain('Projet :        Alpha (#1) [archivé]\n');
    expect(result.stdout).toContain('Story points :  -\n');
    expect(result.stdout).toContain('Assignés :      aucun\n');
    expect(result.stdout).toContain('Sprint actif :  non\n');
    expect(result.stdout).toContain(
      'Blocage :       oui, depuis le 2026-11-21 16:45 UTC par Alice : Attend la / mise à jour\n',
    );
    expect(result.stdout).toContain('Approvals :     0\n');
    expect(result.stdout).toContain('## Description\n\n(vide)\n\n## DoD\n\n(vide)\n');
    expect(result.stdout).toContain(
      '## Commentaires (0)\n\n## Pièces jointes (0)\n\n## Actions disponibles\n\nAucune (ni start ni finish possible pour vous maintenant).\n',
    );
    expect(result.stdout).not.toContain('Télécharger');
  });

  it('translates start_task, and marks a sprint closing comment', async () => {
    const tools = new FakeToolCaller().respond(
      'get_task',
      detail({
        availableTools: ['start_task'],
        comments: [
          {
            id: 41,
            author: alice,
            content: paragraph('Reportée.'),
            attachments: [],
            sprintOccurrence: { id: 9, sprint: { id: 2, number: 2, name: 'Sprint 2' } },
            createdAt: '2026-11-19T14:05:09+00:00',
            updatedAt: '2026-11-19T14:05:09+00:00',
          },
        ],
      }),
    );

    const result = await runCli(['task', 'get', '12'], { tools, richtext });

    expect(result.code).toBe(0);
    expect(result.stdout).toContain('### Alice, 2026-11-19 14:05 UTC (clôture du sprint Sprint 2) (#41)\n\nReportée.\n');
    expect(result.stdout).toMatch(/## Actions disponibles\n\nkanbai task start 12\n$/);
  });

  it('renders description, DoD and comments with the real docToMarkdown, images as attachment:<id> (TASK 202)', async () => {
    const tools = new FakeToolCaller().respond(
      'get_task',
      detail({
        description: {
          type: 'doc',
          content: [
            {
              type: 'paragraph',
              content: [
                { type: 'text', text: 'Le ' },
                { type: 'text', text: 'bouton', marks: [{ type: 'bold' }] },
                { type: 'text', text: ' ne répond pas.' },
              ],
            },
            { type: 'image', attrs: { attachmentId: 30, alt: 'schéma' } },
          ],
        },
        dod: {
          type: 'doc',
          content: [{ type: 'bulletList', content: [{ type: 'listItem', content: [textParagraph('Tests verts')] }] }],
        },
      }),
    );

    // Real src/richtext module (no injection): passes once TASK 202 is delivered.
    const result = await runCli(['task', 'get', '12'], { tools });

    expect(result.stderr).toBe('');
    expect(result.code).toBe(0);
    expect(result.stdout).toContain('## Description\n\nLe **bouton** ne répond pas.');
    expect(result.stdout).toContain('![schéma](attachment:30)');
    expect(result.stdout).toMatch(/## DoD\n\n[-*] Tests verts\n/);
    expect(result.stdout).toContain('Voir le log.');
  });

  it('--json prints the structuredContent as is (TipTap documents, no conversion)', async () => {
    const content = detail();
    const tools = new FakeToolCaller().respond('get_task', content);
    let conversions = 0;

    const result = await runCli(['--json', 'task', 'get', '12'], {
      tools,
      richtext: { docToMarkdown: () => `${conversions++}` },
    });

    expect(result.code).toBe(0);
    expect(result.stdout).toBe(`${JSON.stringify(content, null, 2)}\n`);
    expect(conversions).toBe(0);
  });

  it.each([['abc'], ['0'], ['-3'], ['1.5'], ['12abc']])('refuses the id %s with a usage error before any call', async (id) => {
    const tools = new FakeToolCaller();

    const result = await runCli(['task', 'get', '--', id], { tools });

    expect(result.code).toBe(2);
    expect(result.stderr).toContain('Task ID must be a positive integer');
    expect(result.stdout).toBe('');
    expect(tools.calls).toEqual([]);
  });

  it('prints "Task not found." on stderr with code 1', async () => {
    const tools = new FakeToolCaller().refuse('get_task', 'Task not found.');

    const result = await runCli(['task', 'get', '999'], { tools });

    expect(result.code).toBe(1);
    expect(result.stdout).toBe('');
    expect(result.stderr).toBe('Task not found.\n');
    expect(tools.argsOf('get_task')).toEqual([{ id: 999 }]);
  });
});
