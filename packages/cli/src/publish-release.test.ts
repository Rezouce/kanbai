import { execFile } from 'node:child_process';
import { mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';
import { parse } from 'yaml';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { readVersion } from './version.js';

const run = promisify(execFile);
const ROOT = fileURLToPath(new URL('../../../', import.meta.url));
const SCRIPT = join(ROOT, 'scripts', 'publish-release.js');

/**
 * The `gh` commands scripts/publish-release.js runs, on a repository kept in FAKE_GH_STATE. Like
 * GitHub, the release list answers releases in the REST shape, 30 a page, and an upload over a
 * file of the same name is refused without `--clobber`.
 */
const FAKE_GH = String.raw`
import { readFileSync, writeFileSync } from 'node:fs';
import { basename } from 'node:path';
const path = process.env.FAKE_GH_STATE;
const state = JSON.parse(readFileSync(path, 'utf8'));
const args = process.argv.slice(2);
state.calls.push(args.join(' '));
const find = (tag) => state.releases.find((release) => release.tag === tag);
const attach = (release, file) => {
  release.assets = release.assets.filter((asset) => asset.name !== basename(file));
  release.assets.push({
    name: basename(file),
    state: state.upload ?? 'uploaded',
    content: readFileSync(file, 'utf8'),
  });
  if (state.moveTagOnUpload) state.tags[release.tag] = { type: 'commit', sha: 'moved' };
};
const fail = (message) => {
  writeFileSync(path, JSON.stringify(state));
  console.error(message);
  process.exit(1);
};
const [group, action, target, file] = args;
let out;
const rest = (release) => ({
  tag_name: release.tag,
  draft: release.draft,
  prerelease: release.prerelease ?? false,
  assets: release.assets.map(({ name, state }) => ({ name, state })),
});
const pages = [];
for (let start = 0; start < state.releases.length; start += 30) {
  pages.push(state.releases.slice(start, start + 30).map(rest));
}
const listing = args[args.length - 1] === 'repos/{owner}/{repo}/releases';
if (group === 'api' && listing) {
  // --paginate --slurp: every page, in one array; otherwise the first page only.
  const all = args.includes('--paginate') && args.includes('--slurp');
  out = JSON.stringify(all ? pages : (pages[0] ?? []));
} else if (group === 'api') {
  const ref = /git\/ref\/tags\/(.+)$/.exec(action);
  const tag = /git\/tags\/(.+)$/.exec(action);
  if (ref && state.tags[ref[1]]) out = JSON.stringify({ object: state.tags[ref[1]] });
  else if (tag && state.objects[tag[1]]) out = JSON.stringify({ object: { type: 'commit', sha: state.objects[tag[1]] } });
  else fail('HTTP 404: Not Found');
} else if (action === 'create') {
  const release = { tag: target, draft: args.includes('--draft'), assets: [] };
  state.releases.unshift(release);
  attach(release, file);
} else if (action === 'upload') {
  const release = find(target);
  if (!args.includes('--clobber') && release.assets.some((asset) => asset.name === basename(file))) {
    fail('asset under the same name already exists');
  }
  attach(release, file);
} else if (action === 'view') {
  out = JSON.stringify({ assets: find(target).assets });
} else if (action === 'edit') {
  const release = find(target);
  if (args.includes('--draft=false')) release.draft = false;
  release.latest = args.includes('--latest');
} else {
  fail('fake gh: unexpected ' + args.join(' '));
}
writeFileSync(path, JSON.stringify(state));
if (out !== undefined) console.log(out);
`;

interface Release {
  readonly tag: string;
  readonly draft: boolean | string;
  readonly prerelease?: boolean;
  readonly assets: readonly {
    readonly name: string;
    readonly state: string;
    readonly content?: string;
  }[];
  readonly latest?: boolean;
}

interface Repository {
  readonly releases: readonly Release[];
  readonly tags?: Record<string, { readonly type: string; readonly sha: string }>;
  readonly objects?: Record<string, string>;
  readonly upload?: string;
  readonly moveTagOnUpload?: boolean;
}

const PACKAGE = [{ name: 'kanbai.tgz', state: 'uploaded' }];
const published = (tag: string): Release => ({ tag, draft: false, assets: PACKAGE });
/** `git tag v1.0.0` on the tested commit. */
const LIGHTWEIGHT = { 'v1.0.0': { type: 'commit', sha: 'tested' } };
/** `git tag -a v1.0.0` on the tested commit. */
const ANNOTATED = { 'v1.0.0': { type: 'tag', sha: 'annotation' } };

let dir: string;

beforeEach(async () => {
  dir = await mkdtemp(join(tmpdir(), 'kanbai-publish-'));
  await writeFile(join(dir, 'fake-gh.mjs'), FAKE_GH);
  await writeFile(join(dir, 'kanbai.tgz'), 'package');
});

afterEach(async () => {
  await rm(dir, { recursive: true, force: true });
});

/** Runs scripts/publish-release.js on `repository`, for `tag` and the commit `tested`. */
async function publish(repository: Repository, tag = 'v1.0.0', file = 'kanbai.tgz') {
  const statePath = join(dir, 'state.json');
  await writeFile(
    statePath,
    JSON.stringify({
      calls: [],
      tags: LIGHTWEIGHT,
      objects: { annotation: 'tested' },
      ...repository,
    }),
  );
  const result = await run(process.execPath, [SCRIPT, tag, join(dir, file), 'tested'], {
    env: { ...process.env, KANBAI_GH: join(dir, 'fake-gh.mjs'), FAKE_GH_STATE: statePath },
  }).then(
    ({ stdout }) => ({ code: 0, output: stdout }),
    (error: { code: number; stderr: string }) => ({ code: error.code, output: error.stderr }),
  );
  const state = JSON.parse(await readFile(statePath, 'utf8')) as {
    calls: string[];
    releases: Release[];
  };
  const release = state.releases.find((entry) => entry.tag === tag);
  const writes = state.calls.filter((call) => /^release (create|upload|edit)/.test(call));
  return { ...result, release, writes };
}

describe('scripts/publish-release.js', () => {
  it('publishes a new version as a draft first, then as the latest release', async () => {
    const result = await publish({ releases: [published('v0.9.9'), published('v0.10.0')] });
    expect(result).toMatchObject({
      code: 0,
      output: 'v1.0.0 is published, as the latest release.\n',
    });
    expect(result.release).toMatchObject({
      draft: false,
      latest: true,
      assets: [{ content: 'package' }],
    });
    expect(result.writes[0]).toMatch(/^release create v1\.0\.0 .*kanbai\.tgz --draft /);
  });

  it('compares the patch number when the major and minor ones are equal', async () => {
    const tags = { 'v1.0.1': { type: 'commit', sha: 'tested' } };
    const patch = await publish({ tags, releases: [published('v1.0.0')] }, 'v1.0.1');
    expect(patch.release?.latest).toBe(true);
    const late = await publish({ releases: [published('v1.0.1')] });
    expect(late.release?.latest).toBe(false);
  });

  it('leaves "Latest" to a newer release, also past the first page of the list', async () => {
    const older = Array.from({ length: 40 }, (_, patch) => published(`v0.9.${String(patch)}`));
    const result = await publish({ releases: [...older, published('v2.0.0')] });
    expect(result).toMatchObject({ code: 0, output: 'v1.0.0 is published.\n' });
    expect(result.release?.latest).toBe(false);
  });

  it('follows an annotated tag to its commit', async () => {
    const result = await publish({ tags: ANNOTATED, releases: [] });
    expect(result.code).toBe(0);
    expect(result.release?.draft).toBe(false);
  });

  it('replaces the failed upload of a draft left by an earlier run', async () => {
    const draft = {
      tag: 'v1.0.0',
      draft: true,
      assets: [{ name: 'kanbai.tgz', state: 'starter' }],
    };
    const result = await publish({ releases: [draft] });
    expect(result.code).toBe(0);
    expect(result.writes).toEqual([
      expect.stringMatching(/^release upload v1\.0\.0 .*kanbai\.tgz --clobber$/),
      'release edit v1.0.0 --draft=false --latest',
    ]);
    expect(result.release).toMatchObject({
      draft: false,
      assets: [{ name: 'kanbai.tgz', state: 'uploaded', content: 'package' }],
    });
  });

  it('publishes a draft of an earlier run with the package this run tested', async () => {
    const old = [{ name: 'kanbai.tgz', state: 'uploaded', content: 'package of another commit' }];
    const result = await publish({ releases: [{ tag: 'v1.0.0', draft: true, assets: old }] });
    expect(result.code).toBe(0);
    expect(result.release?.assets).toEqual([
      { name: 'kanbai.tgz', state: 'uploaded', content: 'package' },
    ]);
    expect(result.release?.draft).toBe(false);
  });

  it('refuses a package under another name, and changes nothing', async () => {
    await writeFile(join(dir, 'kanbai-1.0.0.tgz'), 'package');
    const result = await publish({ releases: [] }, 'v1.0.0', 'kanbai-1.0.0.tgz');
    expect(result.code).toBe(1);
    expect(result.output).toContain('must be named kanbai.tgz, not kanbai-1.0.0.tgz');
    expect(result.writes).toEqual([]);
  });

  it('ignores drafts and pre-releases of a higher version when choosing "Latest"', async () => {
    for (const higher of [
      { tag: 'v2.0.0', draft: true, assets: PACKAGE },
      { tag: 'v2.0.0', draft: false, prerelease: true, assets: PACKAGE },
    ]) {
      const result = await publish({ releases: [higher, published('v0.9.0')] });
      expect(result.release?.latest).toBe(true);
    }
  });

  it('changes nothing in a release already public with its package', async () => {
    const result = await publish({ releases: [published('v1.0.0')] });
    expect(result).toMatchObject({
      code: 0,
      output: 'v1.0.0 was already published with its package.\n',
      writes: [],
    });
  });

  it('refuses a public release without its package, and changes nothing', async () => {
    const result = await publish({ releases: [{ tag: 'v1.0.0', draft: false, assets: [] }] });
    expect(result.code).toBe(1);
    expect(result.output).toContain('v1.0.0 is already published, without kanbai.tgz');
    expect(result.writes).toEqual([]);
  });

  it('refuses a tag moved since the tests, and changes nothing', async () => {
    const result = await publish({
      tags: { 'v1.0.0': { type: 'commit', sha: 'other' } },
      releases: [],
    });
    expect(result.code).toBe(1);
    expect(result.output).toContain(
      'The tag v1.0.0 now points to other, not to the tested tested.',
    );
    expect(result.writes).toEqual([]);
  });

  it('keeps the draft when the tag moves during the upload', async () => {
    const result = await publish({ releases: [], moveTagOnUpload: true });
    expect(result.code).toBe(1);
    expect(result.output).toContain('The tag v1.0.0 now points to moved');
    expect(result.release?.draft).toBe(true);
    expect(result.writes.some((call) => call.startsWith('release edit'))).toBe(false);
  });

  it('keeps the draft when the package fails to upload', async () => {
    const result = await publish({ releases: [], upload: 'starter' });
    expect(result.code).toBe(1);
    expect(result.output).toContain(
      'kanbai.tgz is not uploaded (state: starter): v1.0.0 stays a draft.',
    );
    expect(result.release?.draft).toBe(true);
  });

  it('refuses an answer of GitHub it cannot read, and changes nothing', async () => {
    const result = await publish({ releases: [{ tag: 'v1.0.0', draft: 'false', assets: [] }] });
    expect(result.code).toBe(1);
    expect(result.output).toContain('Unexpected release in the list');
    expect(result.writes).toEqual([]);
  });
});

describe('the release workflow', () => {
  interface Step {
    readonly uses?: string;
    readonly run?: string;
    readonly if?: string;
    readonly env?: Record<string, string>;
    readonly with?: Record<string, string>;
  }
  const steps = async (file: string, job: string) => {
    const workflow = parse(await readFile(join(ROOT, '.github', 'workflows', file), 'utf8')) as {
      jobs: Record<string, { steps: Step[] }>;
    };
    return workflow.jobs[job]?.steps ?? [];
  };

  it('publishes the very kanbai.tgz pnpm smoke tested', async () => {
    const ci = await steps('ci.yml', 'ci');
    const smoke = ci.find((step) => step.run === 'pnpm smoke');
    expect(smoke?.env?.KANBAI_RELEASE_DIR).toContain("format('{0}/release', runner.temp)");
    const upload = ci.find((step) => step.uses?.startsWith('actions/upload-artifact@'));
    expect(upload?.with).toMatchObject({
      name: 'release',
      path: '${{ runner.temp }}/release/kanbai.tgz',
    });

    const publishJob = await steps('release.yml', 'publish');
    const download = publishJob.find((step) => step.uses?.startsWith('actions/download-artifact@'));
    expect(download?.with).toMatchObject({ name: 'release', path: '${{ runner.temp }}/release' });
    const last = publishJob.at(-1);
    expect(last?.run).toBe(
      'node scripts/publish-release.js "$GITHUB_REF_NAME" "$RUNNER_TEMP/release/kanbai.tgz" "$GITHUB_SHA"',
    );
    expect(Object.keys(last?.env ?? {})).toEqual(['GH_TOKEN', 'GH_REPO']);
  });

  it('refuses a tag that is not the package version on a tag push, before installing anything', async () => {
    const ci = await steps('ci.yml', 'ci');
    const check = ci.findIndex((step) => step.run?.startsWith('node scripts/release-check.js'));
    const install = ci.findIndex((step) => step.run?.startsWith('pnpm install'));
    expect(check).toBeGreaterThan(-1);
    expect(check).toBeLessThan(install);
    expect(ci[check]).toMatchObject({
      if: "startsWith(github.ref, 'refs/tags/')",
      run: 'node scripts/release-check.js check "$GITHUB_REF_NAME"',
    });

    const version = readVersion();
    const refused = await run(process.execPath, [
      join(ROOT, 'scripts', 'release-check.js'),
      'check',
      `v${version}.1`,
    ]).then(
      () => null,
      (error: { code: number; stderr: string }) => error,
    );
    expect(refused?.code).toBe(1);
    expect(refused?.stderr).toMatch(/is not v|is not x\.y\.z/);
  });

  it('pins every action of the jobs that make and publish the package to a commit', async () => {
    for (const [file, job] of [
      ['ci.yml', 'ci'],
      ['release.yml', 'publish'],
    ] as const) {
      for (const { uses } of await steps(file, job)) {
        if (uses !== undefined) expect(uses).toMatch(/^[\w-]+\/[\w-]+@[0-9a-f]{40}$/);
      }
    }
  });
});
