import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';
import { createProgram, readVersion } from './index.js';

const manifest = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8')) as {
  version: string;
};

describe('kanbai CLI', () => {
  it('reads its version from package.json', () => {
    expect(readVersion()).toBe(manifest.version);
  });

  it('prints the version with --version', async () => {
    let output = '';
    const program = createProgram('1.2.3')
      .exitOverride()
      .configureOutput({ writeOut: (text) => (output += text) });

    await expect(program.parseAsync(['--version'], { from: 'user' })).rejects.toMatchObject({
      code: 'commander.version',
      exitCode: 0,
    });
    expect(output).toBe('1.2.3\n');
  });
});
