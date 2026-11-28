import { defineConfig } from 'vitest/config';

// Resolve workspace packages to their TypeScript sources, so tests never need a build first.
export default defineConfig({
  resolve: { conditions: ['@kanbai/source'] },
  ssr: { resolve: { conditions: ['@kanbai/source'] } },
});
