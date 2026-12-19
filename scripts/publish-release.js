/*
 * node scripts/publish-release.js <tag> <kanbai.tgz> <commit>: the publish job of the release
 * workflow, with GH_TOKEN and GH_REPO set. It installs nothing and imports only Node and
 * packages/cli/src/version.ts, so the write token reaches no dependency.
 *
 * KANBAI_GH: a JavaScript file run instead of `gh` (`pnpm smoke` passes a fake one).
 */
import { execFile } from 'node:child_process';
import { basename } from 'node:path';
import { pathToFileURL } from 'node:url';
import { promisify } from 'node:util';
import { parseReleaseVersion } from '../packages/cli/src/version.ts';

const run = promisify(execFile);

async function gh(args) {
  const [file, prefix] =
    process.env.KANBAI_GH === undefined ? ['gh', []] : [process.execPath, [process.env.KANBAI_GH]];
  const { stdout } = await run(file, [...prefix, ...args], { maxBuffer: 16 * 1024 * 1024 });
  return stdout.trim();
}

async function ghJson(args) {
  return JSON.parse(await gh(args));
}

/** The commit a tag points to, through an annotated tag's object. */
async function tagCommit(tag) {
  const ref = await ghJson(['api', `repos/{owner}/{repo}/git/ref/tags/${tag}`]);
  if (ref.object.type !== 'tag') return ref.object.sha;
  const annotated = await ghJson(['api', `repos/{owner}/{repo}/git/tags/${ref.object.sha}`]);
  return annotated.object.sha;
}

/** The release of `tag`, or null when there is none yet. */
async function findRelease(tag) {
  const releases = await ghJson(['release', 'list', '--limit', '100', '--json', 'tagName,isDraft']);
  return releases.find((release) => release.tagName === tag) ?? null;
}

/** Whether `tag` is newer than every published stable release, so it becomes "Latest". */
async function isNewest(tag) {
  const released = await ghJson([
    'release',
    'list',
    '--exclude-drafts',
    '--exclude-pre-releases',
    '--limit',
    '100',
    '--json',
    'tagName',
  ]);
  const mine = parseReleaseVersion(tag);
  return released.every(({ tagName }) => {
    const other = parseReleaseVersion(tagName);
    if (other === null || tagName === tag) return true;
    return (mine[0] - other[0] || mine[1] - other[1] || mine[2] - other[2]) > 0;
  });
}

export async function publish(tag, file, commit) {
  if (parseReleaseVersion(tag) === null) throw new Error(`${tag} is not a release tag.`);
  const pointed = await tagCommit(tag);
  if (pointed !== commit) {
    throw new Error(`The tag ${tag} now points to ${pointed}, not to the tested ${commit}.`);
  }

  // A draft is never the latest release: it goes public only once its package is uploaded.
  const existing = await findRelease(tag);
  if (existing !== null && !existing.isDraft) throw new Error(`${tag} is already published.`);
  if (existing === null) {
    await gh([
      'release',
      'create',
      tag,
      file,
      '--draft',
      '--verify-tag',
      '--title',
      tag,
      '--generate-notes',
    ]);
  } else {
    // A re-run: the draft of the failed run is reused.
    await gh(['release', 'upload', tag, file, '--clobber']);
  }

  const { assets } = await ghJson(['release', 'view', tag, '--json', 'assets']);
  const name = basename(file);
  const state = assets.find((asset) => asset.name === name)?.state;
  if (state !== 'uploaded') {
    throw new Error(
      `${name} is not uploaded (state: ${state ?? 'missing'}): ${tag} stays a draft.`,
    );
  }

  // An older version published late does not take "Latest" from a newer one.
  const latest = (await isNewest(tag)) ? '--latest' : '--latest=false';
  await gh(['release', 'edit', tag, '--draft=false', latest]);
  return latest === '--latest';
}

if (process.argv[1] !== undefined && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [tag, file, commit] = process.argv.slice(2);
  if (tag === undefined || file === undefined || commit === undefined) {
    console.error('Usage: node scripts/publish-release.js <tag> <kanbai.tgz> <commit>');
    process.exitCode = 2;
  } else {
    try {
      const latest = await publish(tag, file, commit);
      console.log(`${tag} is published${latest ? ', as the latest release' : ''}.`);
    } catch (error) {
      console.error(error.stderr?.trim() || error.message);
      process.exitCode = 1;
    }
  }
}
