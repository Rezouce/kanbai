/*
 * node scripts/release-check.js check <tag>, after `pnpm build`: run by CI on a release tag,
 * before `pnpm smoke` makes the package the release attaches. Exits 1 when the tag cannot be
 * released.
 */
import { readFile } from 'node:fs/promises';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const CLI_DIR = fileURLToPath(new URL('../packages/cli/', import.meta.url));

export async function packageVersion() {
  return JSON.parse(await readFile(join(CLI_DIR, 'package.json'), 'utf8')).version;
}

/**
 * Why `tag` cannot publish `version`, or null when it can. The version must be one
 * `kanbai serve` compares (`parseReleaseVersion`, read from the built CLI): a pre-release would
 * otherwise become the latest release without any notice.
 */
export async function tagRefusal(tag, version) {
  const cli = await import(pathToFileURL(join(CLI_DIR, 'dist', 'index.js')).href);
  if (cli.parseReleaseVersion(version) === null) {
    return `The package version ${version} is not x.y.z: only stable versions are released.`;
  }
  if (tag !== `v${version}`) {
    return `The tag ${tag} is not v${version}, the version of packages/cli/package.json.`;
  }
  return null;
}

if (process.argv[1] !== undefined && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const [action, tag] = process.argv.slice(2);
  if (action !== 'check' || tag === undefined) {
    console.error('Usage: node scripts/release-check.js check <tag>');
    process.exitCode = 2;
  } else {
    const refusal = await tagRefusal(tag, await packageVersion());
    if (refusal === null) {
      console.log(`${tag} can be released.`);
    } else {
      console.error(refusal);
      process.exitCode = 1;
    }
  }
}
