import vue from '@vitejs/plugin-vue';
import { defaultClientConditions } from 'vite';
import { defineConfig } from 'vitest/config';

export default defineConfig({
  plugins: [vue()],
  // Adds the `@kanbai/source` condition to Vite's defaults, which `conditions` would otherwise replace.
  resolve: { conditions: ['@kanbai/source', ...defaultClientConditions] },
  test: {
    environment: 'jsdom',
  },
});
