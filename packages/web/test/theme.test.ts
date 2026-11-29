// @vitest-environment node
import { readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

const src = fileURLToPath(new URL('../src', import.meta.url));
const css = readFileSync(path.join(src, 'styles', 'main.css'), 'utf8');

function vueFiles(dir: string): string[] {
  return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
    const file = path.join(dir, entry.name);
    if (entry.isDirectory()) return vueFiles(file);
    return entry.name.endsWith('.vue') ? [file] : [];
  });
}

/** `--color-*` names declared in a CSS block. */
function colorTokens(block: string): string[] {
  return [...block.matchAll(/--color-([a-z0-9-]+):/g)].map((match) => match[1] ?? '').sort();
}

function block(start: string): string {
  const from = css.indexOf(start);
  expect(from, `${start} in main.css`).toBeGreaterThanOrEqual(0);
  let depth = 0;
  for (let i = css.indexOf('{', from); i < css.length; i += 1) {
    if (css[i] === '{') depth += 1;
    if (css[i] === '}' && --depth === 0) return css.slice(from, i + 1);
  }
  throw new Error(`Unclosed ${start}`);
}

/** Colors written in a component instead of a theme token. */
const HARDCODED_COLOR = [
  /#[0-9a-f]{3,8}\b/i,
  /\b(rgba?|hsla?|oklch|oklab|lab|lch|color-mix)\(/i,
  /\b(white|black)\b/,
];

describe('theme', () => {
  it('keeps every v1 color token, in light and dark', () => {
    const light = colorTokens(block('@theme {'));
    const dark = colorTokens(block('@media (prefers-color-scheme: dark)'));

    // The v1 theme does not change these in dark mode.
    expect(dark).toEqual(light.filter((name) => !['on-accent', 'backdrop'].includes(name)));
    expect(light).toEqual(
      [
        ...['page', 'surface', 'surface-muted', 'surface-hover'],
        ...['text', 'text-secondary', 'text-muted', 'border', 'border-strong'],
        ...['accent', 'accent-hover', 'accent-soft', 'accent-text', 'on-accent'],
        ...['success', 'success-soft', 'success-text'],
        ...['danger', 'danger-soft', 'danger-text', 'danger-border'],
        // `warning`: the solid yellow of the backlog row band, added in v2.
        ...['warning', 'warning-soft', 'warning-text', 'backdrop'],
        ...['blue', 'orange', 'violet', 'magenta', 'aqua', 'yellow'].flatMap((tint) => [
          `tint-${tint}-bg`,
          `tint-${tint}-fg`,
        ]),
      ].sort(),
    );
  });

  it('removes the default Tailwind palette, so only tokens can be used', () => {
    expect(block('@theme {')).toContain('--color-*: initial;');
  });

  it.each(vueFiles(src).map((file) => [path.relative(src, file), file]))(
    '%s uses theme tokens only',
    (_name, file) => {
      const content = readFileSync(file, 'utf8');
      for (const pattern of HARDCODED_COLOR) expect(content).not.toMatch(pattern);
    },
  );
});
