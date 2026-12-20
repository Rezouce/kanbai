/*
 * node scripts/publish-release.js <tag> <kanbai.tgz> <commit>: the publish job of the release
 * workflow, with GH_TOKEN and GH_REPO set. It installs nothing and imports only Node and
 * packages/cli/src/version.ts, so the write token reaches no dependency.
 *
 * KANBAI_GH: a JavaScript file run instead of `gh` (the tests pass a fake one).
 */
import { execFile } from 'node:child_process';
import { basename } from 'node:path';
import { pathToFileURL } from 'node:url';
import { promisify } from 'node:util';
import { compareVersions, parseReleaseVersion } from '../packages/cli/src/version.ts';

const run = promisify(execFile);
const PACKAGE = 'kanbai.tgz';

async function gh(args) {
  const [file, prefix] =
    process.env.KANBAI_GH === undefined ? ['gh', []] : [process.execPath, [process.env.KANBAI_GH]];
  const { stdout } = await run(file, [...prefix, ...args], { maxBuffer: 64 * 1024 * 1024 });
  return stdout.trim();
}

async function ghJson(args, valid) {
  const text = await gh(args);
  const value = JSON.parse(text);
  if (!valid(value)) throw new Error(`Unexpected answer to gh ${args.join(' ')}: ${text}`);
  return value;
}

const isObject = (value) => typeof value === 'object' && value !== null;
const isRef = (value) =>
  isObject(value) &&
  isObject(value.object) &&
  typeof value.object.type === 'string' &&
  typeof value.object.sha === 'string';
const isAssets = (value) =>
  isObject(value) &&
  Array.isArray(value.assets) &&
  value.assets.every(
    (asset) => isObject(asset) && typeof asset.name === 'string' && typeof asset.state === 'string',
  );

/** The commit a tag points to, through an annotated tag's object. */
async function tagCommit(tag) {
  const ref = await ghJson(['api', `repos/{owner}/{repo}/git/ref/tags/${tag}`], isRef);
  if (ref.object.type !== 'tag') return ref.object.sha;
  const annotated = await ghJson(['api', `repos/{owner}/{repo}/git/tags/${ref.object.sha}`], isRef);
  return annotated.object.sha;
}

async function checkTag(tag, commit) {
  const pointed = await tagCommit(tag);
  if (pointed !== commit) {
    throw new Error(`The tag ${tag} now points to ${pointed}, not to the tested ${commit}.`);
  }
}

const isRelease = (value) =>
  isObject(value) &&
  typeof value.tag_name === 'string' &&
  typeof value.draft === 'boolean' &&
  typeof value.prerelease === 'boolean';

/** Every release of the repository, drafts included, through all the pages. */
async function allReleases() {
  const pages = await ghJson(
    ['api', '--paginate', '--slurp', 'repos/{owner}/{repo}/releases'],
    (value) => Array.isArray(value) && value.every((page) => Array.isArray(page)),
  );
  return pages.flat().map((release) => {
    if (!isRelease(release))
      throw new Error(`Unexpected release in the list: ${JSON.stringify(release)}`);
    return { tag: release.tag_name, draft: release.draft, prerelease: release.prerelease };
  });
}

/** The state of `name` in the release of `tag`: `uploaded`, `starter` (failed), or undefined. */
async function assetState(tag, name) {
  const { assets } = await ghJson(['release', 'view', tag, '--json', 'assets'], isAssets);
  return assets.find((asset) => asset.name === name)?.state;
}

/** Publishes `file` as the release of `tag`. Returns 'latest', 'published' or 'already'. */
export async function publish(tag, file, commit) {
  const version = parseReleaseVersion(tag);
  if (version === null) throw new Error(`${tag} is not a release tag.`);
  await checkTag(tag, commit);
  const name = basename(file);
  // The name the README's link and `kanbai serve` download.
  if (name !== PACKAGE)
    throw new Error(`The package to publish must be named ${PACKAGE}, not ${name}.`);

  const releases = await allReleases();
  const existing = releases.find((release) => release.tag === tag);
  if (existing !== undefined && !existing.draft) {
    // A re-run after GitHub published it but failed to answer: done, the public file stays.
    if ((await assetState(tag, name)) === 'uploaded') return 'already';
    throw new Error(
      `${tag} is already published, without ${name}. On GitHub, attach to that release the ${name} of this run (its "release" artifact), then re-run this job: it checks the file and stops.`,
    );
  }

  // A draft is never the latest release: it goes public only once its package is uploaded.
  if (existing === undefined) {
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
    // A re-run on the draft of an earlier run: it gets the file this run tested, whatever the
    // draft holds (a failed upload, the package of a commit the tag pointed to before).
    await gh(['release', 'upload', tag, file, '--clobber']);
  }

  const state = await assetState(tag, name);
  if (state !== 'uploaded') {
    throw new Error(
      `${name} is not uploaded (state: ${state ?? 'missing'}): ${tag} stays a draft.`,
    );
  }

  // An older version published late does not take "Latest" from a newer one.
  const newest = releases.every((release) => {
    const other = parseReleaseVersion(release.tag);
    if (release.draft || release.prerelease || other === null || release.tag === tag) return true;
    return compareVersions(version, other) > 0;
  });
  // Checked again just before going public: the tag may have moved during the upload.
  await checkTag(tag, commit);
  await gh(['release', 'edit', tag, '--draft=false', newest ? '--latest' : '--latest=false']);
  return newest ? 'latest' : 'published';
}

const DONE = {
  latest: 'is published, as the latest release.',
  published: 'is published.',
  already: 'was already published with its package.',
};

if (process.argv[1] !== undefined && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [tag, file, commit] = process.argv.slice(2);
  if (tag === undefined || file === undefined || commit === undefined) {
    console.error('Usage: node scripts/publish-release.js <tag> <kanbai.tgz> <commit>');
    process.exitCode = 2;
  } else {
    try {
      console.log(`${tag} ${DONE[await publish(tag, file, commit)]}`);
    } catch (error) {
      console.error(error.stderr?.trim() || error.message);
      process.exitCode = 1;
    }
  }
}
