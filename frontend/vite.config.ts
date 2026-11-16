/// <reference types="vitest/config" />
import { fileURLToPath, URL } from 'node:url'
import { defineConfig, loadEnv } from 'vite'
import vue from '@vitejs/plugin-vue'

// Dev: `npm run dev` serves the SPA on http://localhost:5173 and proxies /api to Symfony.
// Prod: `npm run build` emits the SPA into ../public/build, served by App\Controller\SpaController.
// The `/build/` base only applies to the build; the dev server serves from `/` so deep links reload.
export default defineConfig(({ command, mode }) => {
  const env = loadEnv(mode, process.cwd(), '')
  const apiTarget = env.VITE_API_PROXY_TARGET || 'https://127.0.0.1:8000'

  return {
    plugins: [vue()],
    base: command === 'build' ? '/build/' : '/',
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('./src', import.meta.url)),
      },
    },
    server: {
      port: 5173,
      strictPort: true,
      proxy: {
        '/api': {
          target: apiTarget,
          changeOrigin: true,
          // `symfony serve` uses a locally-trusted self-signed certificate.
          secure: false,
        },
      },
    },
    build: {
      outDir: fileURLToPath(new URL('../public/build', import.meta.url)),
      emptyOutDir: true,
    },
    test: {
      environment: 'jsdom',
      include: ['src/**/*.spec.ts'],
    },
  }
})
