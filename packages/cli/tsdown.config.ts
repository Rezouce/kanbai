import { access, cp } from 'node:fs/promises';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'tsdown';

const manifest = JSON.parse(readFileSync(new URL('./package.json', import.meta.url), 'utf8')) as {
  dependencies: Record<string, string>;
};

/*
 * The published `kanbai` package: the CLI and the server in one bundle, with the workspace
 * packages (`@kanbai/*`, devDependencies) inlined, and the built web app in `dist/web`. Every
 * other import must be one of the package's `dependencies`, which stay external.
 */
const WEB_DIST = new URL('../web/dist/', import.meta.url);
const WEB_OUT = fileURLToPath(new URL('./dist/web/', import.meta.url));

export default defineConfig({
  entry: ['src/bin.ts', 'src/index.ts'],
  format: 'esm',
  platform: 'node',
  target: 'node24',
  outDir: 'dist',
  fixedExtension: false,
  clean: true,
  dts: { sourcemap: false },
  sourcemap: false,
  deps: {
    // The workspace packages are bundled from their `dist`: nothing comes from `node_modules`.
    onlyBundle: [],
    // The bundle imports only Node built-ins and the dependencies of `kanbai`: a dependency of a
    // workspace package that `kanbai` does not declare fails the build.
    onlyImport: Object.keys(manifest.dependencies),
  },
  hooks: {
    // `@kanbai/web` is a devDependency, so `pnpm -r build` builds it first.
    'build:done': async () => {
      await access(new URL('index.html', WEB_DIST)).catch(() => {
        throw new Error(`The web app is not built: run pnpm --filter @kanbai/web build.`);
      });
      await cp(WEB_DIST, WEB_OUT, { recursive: true });
    },
  },
});
