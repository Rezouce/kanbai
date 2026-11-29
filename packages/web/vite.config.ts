import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import { defaultClientConditions } from 'vite';
import { defineConfig } from 'vitest/config';

/**
 * The API dev server (`packages/server/dev/serve.ts`), started next to Vite by `pnpm dev`, on
 * `KANBAI_DEV_API_PORT` (4242 when unset).
 */
const API_DEV_ORIGIN = `http://127.0.0.1:${String(devApiPort(process.env.KANBAI_DEV_API_PORT))}`;

export default defineConfig({
  plugins: [vue(), tailwindcss()],
  // Adds the `@kanbai/source` condition to Vite's defaults, which `conditions` would otherwise replace.
  resolve: { conditions: ['@kanbai/source', ...defaultClientConditions] },
  // The bundle inlines Vue, vue-router, markdown-it and DOMPurify, whose licenses require their
  // notices to ship with it. The CLI build copies this file into the published package.
  build: { license: { fileName: 'THIRD-PARTY-LICENSES.md' } },
  server: {
    proxy: {
      '/api': {
        target: API_DEV_ORIGIN,
        // The API accepts only its own `Host`, and its own `Origin` on writes (DNS rebinding and
        // CSRF protection). Requests sent by the page Vite serves are rewritten to the API origin;
        // any other origin is passed as is, so the API still refuses it.
        changeOrigin: true,
        configure(proxy) {
          proxy.on('proxyReq', (proxyReq, req) => {
            const origin = req.headers.origin;
            const host = req.headers.host;
            if (origin !== undefined && host !== undefined && isLocalOrigin(origin, host)) {
              proxyReq.setHeader('origin', API_DEV_ORIGIN);
            }
          });
        },
      },
    },
  },
  test: {
    environment: 'jsdom',
  },
});

/** `origin` is the Vite dev server itself, on a loopback host. */
function isLocalOrigin(origin: string, host: string): boolean {
  return origin === `http://${host}` && /^(localhost|127\.0\.0\.1)(:\d+)?$/.test(host);
}

/** `KANBAI_DEV_API_PORT`, 4242 when unset. Same rule as `packages/server/dev/serve.ts`. */
function devApiPort(value: string | undefined): number {
  const raw = value?.trim() || '4242';
  const port = Number(raw);
  if (!/^\d+$/.test(raw) || port < 1 || port > 65535) {
    throw new Error(`KANBAI_DEV_API_PORT must be a port from 1 to 65535, got "${raw}".`);
  }
  return port;
}
