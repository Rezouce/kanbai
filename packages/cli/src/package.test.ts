import { readFile } from 'node:fs/promises';
import { describe, expect, it } from 'vitest';

interface Manifest {
  readonly name: string;
  readonly private?: boolean;
  readonly bin?: Record<string, string>;
  readonly files?: readonly string[];
  readonly engines?: Record<string, string>;
  readonly dependencies?: Record<string, string>;
  readonly devDependencies?: Record<string, string>;
}

async function manifest(path: string): Promise<Manifest> {
  return JSON.parse(await readFile(new URL(path, import.meta.url), 'utf8')) as Manifest;
}

/** The workspace packages the bundle inlines: their npm dependencies become those of `kanbai`. */
const BUNDLED = ['core', 'forges', 'server'];

describe('the kanbai package', () => {
  it('is publishable, with its bin, its dist and Node 24', async () => {
    const kanbai = await manifest('../package.json');
    expect(kanbai.private).toBeUndefined();
    expect(kanbai.bin).toEqual({ kanbai: './dist/bin.js' });
    expect(kanbai.files).toEqual(['dist']);
    expect(kanbai.engines).toEqual({ node: '>=24' });
  });

  it('depends only on npm packages, the ones the bundled workspace packages use', async () => {
    const kanbai = await manifest('../package.json');
    const dependencies = kanbai.dependencies ?? {};
    expect(
      Object.values(dependencies).filter((version) => version.startsWith('workspace:')),
    ).toEqual([]);

    const needed: Record<string, string> = {};
    for (const name of BUNDLED) {
      const workspace = await manifest(`../../${name}/package.json`);
      expect(kanbai.devDependencies?.[workspace.name]).toBe('workspace:*');
      for (const [dependency, version] of Object.entries(workspace.dependencies ?? {})) {
        if (!version.startsWith('workspace:')) needed[dependency] = version;
      }
    }
    // Same versions as the workspace packages, so the bundle runs against what was tested.
    expect(dependencies).toMatchObject(needed);
  });
});
