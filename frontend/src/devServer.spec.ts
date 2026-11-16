// @vitest-environment node
import { createServer as createHttpServer, type Server } from 'node:http'
import type { AddressInfo } from 'node:net'
import { fileURLToPath, URL } from 'node:url'
import { afterAll, beforeAll, describe, expect, it } from 'vitest'
import { createServer, resolveConfig, type ViteDevServer } from 'vite'

const configFile = fileURLToPath(new URL('../vite.config.ts', import.meta.url))

// TASK 160: `npm run dev` must serve the SPA at the root (the router uses
// createWebHistory('/')), while `npm run build` keeps emitting assets under /build/.
describe('Vite dev server', () => {
  let api: Server
  let vite: ViteDevServer
  let baseUrl: string
  const previousTarget = process.env.VITE_API_PROXY_TARGET

  beforeAll(async () => {
    api = createHttpServer((req, res) => {
      res.setHeader('Content-Type', 'application/json')
      res.end(JSON.stringify({ proxied: req.url }))
    })
    await new Promise<void>((resolve) => api.listen(0, '127.0.0.1', resolve))
    process.env.VITE_API_PROXY_TARGET = `http://127.0.0.1:${(api.address() as AddressInfo).port}`

    vite = await createServer({
      configFile,
      logLevel: 'silent',
      server: { port: 5199, strictPort: false, host: '127.0.0.1', hmr: false, ws: false },
    })
    await vite.listen()
    baseUrl = vite.resolvedUrls!.local[0]!.replace(/\/$/, '')
  }, 30000)

  afterAll(async () => {
    await vite?.close()
    await new Promise<void>((resolve) => (api ? api.close(() => resolve()) : resolve()))
    if (previousTarget === undefined) {
      delete process.env.VITE_API_PROXY_TARGET
    } else {
      process.env.VITE_API_PROXY_TARGET = previousTarget
    }
  })

  it('is served at the root, without redirecting to /build/', () => {
    expect(vite.config.base).toBe('/')
    expect(baseUrl).not.toContain('/build')
  })

  it('serves the SPA on / without redirect', async () => {
    const response = await fetch(`${baseUrl}/`, { redirect: 'manual' })

    expect(response.status).toBe(200)
    const html = await response.text()
    expect(html).toContain('<div id="app">')
    expect(html).toContain('/src/main.ts')
    expect(html).not.toContain('/build/')
  })

  it.each(['/backlog', '/tasks/1', '/invitations/abc123', '/reset-password/abc123'])(
    'serves the SPA when reloading the deep route %s',
    async (path) => {
      const response = await fetch(`${baseUrl}${path}`, {
        redirect: 'manual',
        headers: { Accept: 'text/html' },
      })

      expect(response.status).toBe(200)
      expect(await response.text()).toContain('<div id="app">')
    },
  )

  it('proxies /api to the Symfony backend', async () => {
    const response = await fetch(`${baseUrl}/api/health`)

    expect(response.status).toBe(200)
    expect(await response.json()).toEqual({ proxied: '/api/health' })
  })
})

describe('Vite build', () => {
  it('keeps emitting assets under /build/, served by SpaController', async () => {
    const config = await resolveConfig({ configFile, logLevel: 'silent' }, 'build', 'production')

    expect(config.base).toBe('/build/')
    expect(config.build.outDir.replace(/\\/g, '/')).toMatch(/\/public\/build$/)
  })
})
