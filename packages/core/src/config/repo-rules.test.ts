import { format } from 'prettier';
import { describe, expect, it } from 'vitest';
import {
  DEFAULT_REPO_RULES_YAML,
  parseRepoRules,
  rulesForType,
  rulesTeams,
  type RepoRules,
} from './repo-rules.js';

function errorsOf(yamlText: string): string[] {
  const result = parseRepoRules(yamlText);
  if (result.ok) {
    throw new Error(`expected a parse failure, got ${JSON.stringify(result.rules)}`);
  }
  return result.errors;
}

function rulesOf(yamlText: string): RepoRules {
  const result = parseRepoRules(yamlText);
  if (!result.ok) {
    throw new Error(`expected a successful parse, got ${JSON.stringify(result.errors)}`);
  }
  return result.rules;
}

describe('DEFAULT_REPO_RULES_YAML', () => {
  it('parses into the 8 default types with 2 approvals, story points optional only for support work and bugs', () => {
    const rules = rulesOf(DEFAULT_REPO_RULES_YAML);

    expect(rules.version).toBe(1);
    expect(Object.keys(rules.types)).toEqual([
      'feature-development',
      'bugfix',
      'technical-debt',
      'documentation',
      'domain-support',
      'technical-support',
      'migration',
      'deployment',
    ]);
    const optional = ['bugfix', 'domain-support', 'technical-support'];
    for (const [type, rule] of Object.entries(rules.types)) {
      expect(rule).toEqual({
        approvals: 2,
        storyPoints: optional.includes(type) ? 'optional' : 'required',
      });
    }
  });

  it('starts with a comment that links to the documentation', () => {
    expect(DEFAULT_REPO_RULES_YAML.split('\n')[1]).toMatch(
      /^# .*docs\/forge-conventions\.md#repository-rules-kanbaiyaml$/,
    );
  });

  it('is already Prettier-formatted, so a repository can copy it and keep its lint green', async () => {
    const formatted = await format(DEFAULT_REPO_RULES_YAML, { parser: 'yaml' });

    expect(DEFAULT_REPO_RULES_YAML).toBe(formatted);
  });
});

describe('parseRepoRules', () => {
  it('accepts a minimal file with zero approvals and optional story points', () => {
    const rules = rulesOf(
      'version: 1\ntypes:\n  spike-2: { approvals: 0, storyPoints: optional }\n',
    );

    expect(rules).toEqual({
      version: 1,
      types: { 'spike-2': { approvals: 0, storyPoints: 'optional' } },
    });
  });

  it('accepts the teams of a shared repository', () => {
    const base = 'version: 1\ntypes:\n  bugfix: { approvals: 1, storyPoints: optional }\n';
    const rules = rulesOf(`${base}teams: [api, web-front]\n`);
    expect(rules.teams).toEqual(['api', 'web-front']);
    expect(rulesTeams(rules)).toEqual(['api', 'web-front']);
    expect(rulesTeams(rulesOf(base))).toBeNull();
  });

  it('rejects an empty team list, an invalid team key and a duplicate team', () => {
    const base = 'version: 1\ntypes:\n  bugfix: { approvals: 1, storyPoints: optional }\n';
    expect(errorsOf(`${base}teams: []\n`)).toEqual(['teams: expected at least one team']);
    expect(errorsOf(`${base}teams: [Api]\n`)).toEqual([
      'teams.0: expected a lowercase kebab-case team key (a-z, 0-9 and single hyphens)',
    ]);
    expect(errorsOf(`${base}teams: [api, api]\n`)).toEqual(['teams.1: duplicate team "api"']);
    expect(errorsOf(`${base}teams: api\n`)).toEqual(['teams: expected a list of team keys']);
  });

  it('reports invalid YAML as an error with its position instead of throwing', () => {
    const errors = errorsOf('version: 1\ntypes: {bugfix: {approvals: 1, storyPoints: required}\n');

    expect(errors).toHaveLength(1);
    expect(errors[0]).toMatch(/^invalid YAML at line \d+, column \d+: /);
  });

  it('reports duplicate keys as invalid YAML', () => {
    expect(errorsOf('version: 1\nversion: 1\ntypes: {}\n')).toEqual([
      expect.stringMatching(/^invalid YAML at line 2, column 1: .*unique/),
    ]);
  });

  it('reports an excessive alias expansion as an error instead of throwing', () => {
    const lines = ['a0: &a0 [x, x, x, x, x, x, x, x, x, x]'];
    for (let level = 1; level <= 6; level++) {
      const refs = Array.from({ length: 10 }, () => `*a${level - 1}`).join(', ');
      lines.push(`a${level}: &a${level} [${refs}]`);
    }

    expect(errorsOf(lines.join('\n'))).toEqual([expect.stringMatching(/^invalid YAML: /)]);
  });

  it('rejects an empty file and a non-mapping document', () => {
    expect(errorsOf('')).toEqual(['(root): expected a mapping with `version` and `types`']);
    expect(errorsOf('- bugfix\n')).toEqual([
      '(root): expected a mapping with `version` and `types`',
    ]);
  });

  it('rejects a missing version', () => {
    expect(errorsOf('types:\n  bugfix: { approvals: 2, storyPoints: required }\n')).toEqual([
      'version: is required',
    ]);
  });

  it('rejects version 2', () => {
    expect(
      errorsOf('version: 2\ntypes:\n  bugfix: { approvals: 2, storyPoints: required }\n'),
    ).toEqual(['version: expected 1']);
  });

  it('rejects an unknown top-level key', () => {
    expect(
      errorsOf('version: 1\ntype:\n  bugfix: { approvals: 2, storyPoints: required }\n'),
    ).toEqual(['types: is required', 'type: unknown key']);
  });

  it('rejects an unknown type property', () => {
    expect(
      errorsOf(
        'version: 1\ntypes:\n  bugfix: { approvals: 2, storyPoints: required, aprovals: 1 }\n',
      ),
    ).toEqual(['types.bugfix.aprovals: unknown key']);
  });

  it('rejects negative approvals', () => {
    expect(
      errorsOf('version: 1\ntypes:\n  bugfix: { approvals: -1, storyPoints: required }\n'),
    ).toEqual(['types.bugfix.approvals: expected an integer >= 0']);
  });

  it('rejects decimal approvals', () => {
    expect(
      errorsOf('version: 1\ntypes:\n  bugfix: { approvals: 1.5, storyPoints: required }\n'),
    ).toEqual(['types.bugfix.approvals: expected an integer >= 0']);
  });

  it('rejects approvals written as a string', () => {
    expect(
      errorsOf('version: 1\ntypes:\n  bugfix: { approvals: "2", storyPoints: required }\n'),
    ).toEqual(['types.bugfix.approvals: expected an integer >= 0']);
  });

  it('rejects a bad storyPoints value', () => {
    expect(errorsOf('version: 1\ntypes:\n  bugfix: { approvals: 2, storyPoints: yes }\n')).toEqual([
      "types.bugfix.storyPoints: expected 'required' or 'optional'",
    ]);
  });

  it('reports missing type properties', () => {
    expect(errorsOf('version: 1\ntypes:\n  bugfix: {}\n')).toEqual([
      'types.bugfix.approvals: is required',
      'types.bugfix.storyPoints: is required',
    ]);
  });

  it('rejects a type that is not a mapping', () => {
    expect(errorsOf('version: 1\ntypes:\n  bugfix: 2\n')).toEqual([
      'types.bugfix: expected a mapping with `approvals` and `storyPoints`',
    ]);
  });

  it.each(['Bugfix', 'bug_fix', 'bug--fix', '-bugfix', 'bugfix-'])(
    'rejects the type key %j',
    (key) => {
      expect(
        errorsOf(`version: 1\ntypes:\n  ${key}: { approvals: 2, storyPoints: required }\n`),
      ).toEqual([
        `types.${key}: expected a lowercase kebab-case type key (a-z, 0-9 and single hyphens)`,
      ]);
    },
  );

  it('reports the errors of the value of a bad type key too', () => {
    expect(errorsOf('version: 1\ntypes:\n  Bugfix: { approvals: -1, storyPoints: yes }\n')).toEqual(
      [
        'types.Bugfix.approvals: expected an integer >= 0',
        "types.Bugfix.storyPoints: expected 'required' or 'optional'",
        'types.Bugfix: expected a lowercase kebab-case type key (a-z, 0-9 and single hyphens)',
      ],
    );
  });

  it('rejects empty types', () => {
    expect(errorsOf('version: 1\ntypes: {}\n')).toEqual(['types: expected at least one type']);
  });

  it('rejects types that are not a mapping', () => {
    expect(errorsOf('version: 1\ntypes: [bugfix]\n')).toEqual([
      'types: expected a mapping of types',
    ]);
  });

  it('reports every faulty value at once', () => {
    expect(
      errorsOf(
        'version: 1\ntypes:\n  bugfix: { approvals: -1, storyPoints: required }\n  docs: { approvals: 1, storyPoints: maybe }\n',
      ),
    ).toEqual([
      'types.bugfix.approvals: expected an integer >= 0',
      "types.docs.storyPoints: expected 'required' or 'optional'",
    ]);
  });
});

describe('rulesForType', () => {
  const rules = rulesOf(
    'version: 1\ntypes:\n  bugfix: { approvals: 2, storyPoints: required }\n  spike: { approvals: 0, storyPoints: optional }\n',
  );

  it('returns the rule of a known type', () => {
    expect(rulesForType(rules, 'spike')).toEqual({ approvals: 0, storyPoints: 'optional' });
  });

  it('returns null for an unknown type', () => {
    expect(rulesForType(rules, 'migration')).toBeNull();
  });

  it('returns null for keys inherited from Object.prototype', () => {
    expect(rulesForType(rules, 'constructor')).toBeNull();
    expect(rulesForType(rules, 'toString')).toBeNull();
  });
});
