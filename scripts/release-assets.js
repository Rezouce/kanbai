/*
 * The files of a GitHub release of kanbai, run by the release workflow after `pnpm build`:
 *
 *   node scripts/release-assets.js <tag> <out-dir>
 *
 * Refuses a tag that is not `v<version>` of packages/cli/package.json, or a version that is not
 * x.y.z (a pre-release would become the latest release, which `kanbai serve` does not compare).
 * Then packs kanbai into <out-dir> as `kanbai-<version>.tgz`, and copies it as `kanbai.tgz`, the
 * name `releases/latest/download/kanbai.tgz` (the README's install command) resolves to.
 * `pnpm smoke` runs the same code, and installs `kanbai.tgz`.
 */
import { exec, execFile } from 'node:child_process';
import { copyFile, mkdir, readFile, readdir } from 'node:fs/promises';
import { join, resolve } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { promisify } from 'node:util';

const runFile = promisify(execFile);
const runLine = promisify(exec);
const CLI_DIR = fileURLToPath(new URL('../packages/cli/', import.meta.url));

/** The version of packages/cli/package.json. */
export async function packageVersion() {
  return JSON.parse(await readFile(join(CLI_DIR, 'package.json'), 'utf8')).version;
}

/** Why `tag` cannot publish `version`, or null when it can. */
export function tagRefusal(tag, version) {
  if (!/^\d+\.\d+\.\d+$/.test(version)) {
    return `The package version ${version} is not x.y.z: only stable versions are released.`;
  }
  if (tag !== `v${version}`) {
    return `The tag ${tag} is not v${version}, the version of packages/cli/package.json.`;
  }
  return null;
}

/** Packs kanbai into `outDir` and returns the paths of the two release files. */
export async function packRelease(version, outDir) {
  await mkdir(outDir, { recursive: true });
  // On Windows, pnpm is a .cmd file, which only a shell runs.
  if (process.platform === 'win32') {
    await runLine(`pnpm pack --pack-destination "${outDir}"`, { cwd: CLI_DIR });
  } else {
    await runFile('pnpm', ['pack', '--pack-destination', outDir], { cwd: CLI_DIR });
  }
  const versioned = join(outDir, `kanbai-${version}.tgz`);
  const packed = await readdir(outDir);
  if (!packed.includes(`kanbai-${version}.tgz`)) {
    throw new Error(`pnpm pack did not write kanbai-${version}.tgz in ${outDir}.`);
  }
  const latest = join(outDir, 'kanbai.tgz');
  await copyFile(versioned, latest);
  return { versioned, latest };
}

async function main() {
  const [tag, outDir] = process.argv.slice(2);
  if (tag === undefined || outDir === undefined) {
    throw new Error('Usage: node scripts/release-assets.js <tag> <out-dir>');
  }
  const version = await packageVersion();
  const refusal = tagRefusal(tag, version);
  if (refusal !== null) throw new Error(refusal);
  const files = await packRelease(version, resolve(outDir));
  console.log(`${files.versioned}\n${files.latest}`);
}

if (process.argv[1] !== undefined && import.meta.url === pathToFileURL(process.argv[1]).href) {
  try {
    await main();
  } catch (error) {
    console.error(error.message);
    process.exitCode = 1;
  }
}
