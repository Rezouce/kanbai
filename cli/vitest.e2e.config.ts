import { defineConfig } from 'vitest/config';

/**
 * Integration suite (TASK 206): runs the built CLI (dist/bin.js) against a real Kanbai server.
 * Launched by bin/cli-e2e.ps1 (`npm run e2e`), never by `npm test` (see vitest.config.ts).
 */
export default defineConfig({
  test: {
    include: ['test-e2e/**/*.e2e.ts'],
    environment: 'node',
    // One scenario, steps in order, against a single-threaded PHP server.
    fileParallelism: false,
    sequence: { concurrent: false },
    testTimeout: 60_000,
    hookTimeout: 60_000,
  },
});
