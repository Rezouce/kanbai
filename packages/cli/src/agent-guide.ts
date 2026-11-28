import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';

/**
 * `docs/agent-guide.md`, printed by `kanbai help agents`. `pnpm build` copies it next to the
 * bundle (`dist/agent-guide.md`); run from the sources, it is read from `docs/`.
 */
const CANDIDATES = [
  new URL('./agent-guide.md', import.meta.url),
  new URL('../../../docs/agent-guide.md', import.meta.url),
];

/** The agent guide, as Markdown. Throws when the package has none, which a build prevents. */
export async function readAgentGuide(): Promise<string> {
  for (const candidate of CANDIDATES) {
    try {
      return await readFile(candidate, 'utf8');
    } catch {
      // Next candidate.
    }
  }
  throw new Error(
    `The agent guide is missing: ${CANDIDATES.map((url) => fileURLToPath(url)).join(' or ')}.`,
  );
}
