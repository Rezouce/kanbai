import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installDevelopersBackend, MCP_TOKEN } from '../testing/fakeDevelopersBackend'

/**
 * TASK 081: page « Paramètres du compte » (/account).
 *
 * API (see testing/fakeDevelopersBackend.ts and tests/Functional/Settings/*):
 * - GET /api/me/settings -> {id, email, name, avatar, mcpToken}, loaded by the page;
 * - PATCH /api/me {"name"} -> 200 DeveloperView, 422 violations {violations: [{propertyPath, title}]};
 * - POST /api/me/avatar (multipart, field "avatar") -> 200 DeveloperView whose avatar URL carries a
 *   new cache-buster; 422 violations for a non-image.
 *
 * DOM contract (inside data-testid="view-account"):
 * - name: input `account-name` (prefilled with the current name) and button `account-name-submit`
 *   (sends PATCH /api/me {"name"}); after success the input shows the name returned by the API;
 * - email: element `account-email` showing the email, read-only (text, or an input readonly/disabled);
 * - MCP token: element `account-mcp-token` showing the clear token, read-only (text, or an input
 *   readonly/disabled), and a button `account-mcp-token-copy` writing it with
 *   navigator.clipboard.writeText;
 * - avatar: <img> `account-avatar` (current avatar URL, when any); file input `account-avatar-input`;
 *   choosing a file shows a preview <img> `account-avatar-preview` whose src is
 *   URL.createObjectURL(file), without sending anything; button `account-avatar-submit` uploads
 *   it (FormData field "avatar"); then `account-avatar` shows the URL returned by the API and the
 *   preview disappears;
 * - errors (422 and others): an element with role="alert" containing the violation title;
 * - no password field at all (TASK 015: no direct password change).
 */

const PREVIEW_URL = 'blob:avatar-preview'

async function openAccount(): Promise<{ wrapper: VueWrapper; router: Awaited<ReturnType<typeof mountApp>>['router'] }> {
  const mounted = await mountApp('/account')
  await flushPromises()
  return mounted
}

function chooseFile(wrapper: VueWrapper, file: File): Promise<void> {
  const input = wrapper.get('[data-testid="account-avatar-input"]')
  Object.defineProperty(input.element, 'files', { value: [file], configurable: true })
  return input.trigger('change')
}

function readOnlyText(wrapper: VueWrapper, testId: string): string {
  const element = wrapper.get(`[data-testid="${testId}"]`)
  if (element.element instanceof HTMLInputElement || element.element instanceof HTMLTextAreaElement) {
    const field = element.element
    expect(field.readOnly || field.disabled, `${testId} must be read-only`).toBe(true)
    return field.value
  }
  expect(element.find('input:not([readonly]):not([disabled]), textarea:not([readonly]):not([disabled])').exists()).toBe(false)
  return element.text()
}

const png = () => new File([new Uint8Array([0x89, 0x50, 0x4e, 0x47])], 'me.png', { type: 'image/png' })

describe('Account settings page', () => {
  let writeText: ReturnType<typeof vi.fn>

  beforeEach(() => {
    writeText = vi.fn(async () => undefined)
    Object.defineProperty(navigator, 'clipboard', { value: { writeText }, configurable: true })
    Object.defineProperty(URL, 'createObjectURL', { value: vi.fn(() => PREVIEW_URL), configurable: true, writable: true })
    Object.defineProperty(URL, 'revokeObjectURL', { value: vi.fn(), configurable: true, writable: true })
  })

  afterEach(() => {
    vi.unstubAllGlobals()
    vi.restoreAllMocks()
  })

  it('loads the settings from GET /api/me/settings', async () => {
    const { calls } = installDevelopersBackend()
    const { wrapper } = await openAccount()

    expect(calls.some((call) => call.method === 'GET' && call.url.split('?')[0] === '/api/me/settings')).toBe(true)
    expect(wrapper.find('[data-testid="view-account"]').exists()).toBe(true)
    expect((wrapper.get('[data-testid="account-name"]').element as HTMLInputElement).value).toBe('Bob')
  })

  describe('name', () => {
    it('changes the name with PATCH /api/me', async () => {
      const { backend, calls } = installDevelopersBackend()
      const { wrapper } = await openAccount()

      await wrapper.get('[data-testid="account-name"]').setValue('  Bob Martin  ')
      await wrapper.get('[data-testid="account-name-submit"]').trigger('click')
      await flushPromises()

      const patches = calls.filter((call) => call.method === 'PATCH' && call.url === '/api/me')
      expect(patches).toHaveLength(1)
      expect((patches[0].body as { name: string }).name.trim()).toBe('Bob Martin')
      expect(Object.keys(patches[0].body as object)).toEqual(['name'])
      expect(backend.developers[0].name).toBe('Bob Martin')
      expect((wrapper.get('[data-testid="account-name"]').element as HTMLInputElement).value).toBe('Bob Martin')
      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    })

    it('shows the validation error of a blank name', async () => {
      const { backend } = installDevelopersBackend()
      const { wrapper } = await openAccount()

      await wrapper.get('[data-testid="account-name"]').setValue('   ')
      await wrapper.get('[data-testid="account-name-submit"]').trigger('click')
      await flushPromises()

      expect(wrapper.get('[role="alert"]').text()).toContain('This value should not be blank.')
      expect(backend.developers[0].name).toBe('Bob')
    })

    it('shows the new name in the developer list', async () => {
      installDevelopersBackend()
      const { wrapper, router } = await openAccount()

      await wrapper.get('[data-testid="account-name"]').setValue('Bob Martin')
      await wrapper.get('[data-testid="account-name-submit"]').trigger('click')
      await flushPromises()
      await router.push('/developers')
      await flushPromises()

      const row = wrapper.get('[data-testid="developer-row"][data-developer-id="1"]')
      expect(row.get('[data-testid="developer-name"]').text()).toBe('Bob Martin')
    })
  })

  describe('email and MCP token', () => {
    it('shows the email read-only', async () => {
      installDevelopersBackend()
      const { wrapper } = await openAccount()

      expect(readOnlyText(wrapper, 'account-email')).toContain('bob@example.com')
    })

    it('shows the MCP token read-only to its owner', async () => {
      installDevelopersBackend()
      const { wrapper } = await openAccount()

      expect(readOnlyText(wrapper, 'account-mcp-token')).toContain(MCP_TOKEN)
    })

    it('copies the MCP token to the clipboard', async () => {
      installDevelopersBackend()
      const { wrapper } = await openAccount()

      await wrapper.get('[data-testid="account-mcp-token-copy"]').trigger('click')
      await flushPromises()

      expect(writeText).toHaveBeenCalledWith(MCP_TOKEN)
    })

    it('never sends the email, the token or a password', async () => {
      const { calls } = installDevelopersBackend()
      const { wrapper } = await openAccount()

      await wrapper.get('[data-testid="account-name"]').setValue('Bob Martin')
      await wrapper.get('[data-testid="account-name-submit"]').trigger('click')
      await flushPromises()

      for (const call of calls.filter((candidate) => candidate.method !== 'GET')) {
        const sent = JSON.stringify(call.body ?? {})
        expect(sent).not.toContain('email')
        expect(sent).not.toContain('mcpToken')
        expect(sent).not.toContain('password')
      }
    })

    it('has no password field', async () => {
      installDevelopersBackend()
      const { wrapper } = await openAccount()

      expect(wrapper.get('[data-testid="view-account"]').find('input[type="password"]').exists()).toBe(false)
    })
  })

  describe('avatar', () => {
    it('shows the current avatar', async () => {
      installDevelopersBackend()
      const { wrapper } = await openAccount()

      expect(wrapper.get('[data-testid="account-avatar"]').attributes('src')).toBe('/api/developers/1/avatar?v=1')
    })

    it('previews the chosen file before sending it', async () => {
      const { calls } = installDevelopersBackend()
      const { wrapper } = await openAccount()
      const file = png()

      await chooseFile(wrapper, file)
      await flushPromises()

      expect(URL.createObjectURL).toHaveBeenCalledWith(file)
      expect(wrapper.get('[data-testid="account-avatar-preview"]').attributes('src')).toBe(PREVIEW_URL)
      expect(calls.some((call) => call.url === '/api/me/avatar')).toBe(false)
    })

    it('replaces the avatar and shows the new one immediately', async () => {
      const { backend, calls } = installDevelopersBackend()
      const { wrapper } = await openAccount()
      const file = png()

      await chooseFile(wrapper, file)
      await wrapper.get('[data-testid="account-avatar-submit"]').trigger('click')
      await flushPromises()

      const uploads = calls.filter((call) => call.method === 'POST' && call.url === '/api/me/avatar')
      expect(uploads).toHaveLength(1)
      expect(uploads[0].form?.get('avatar')).toBe(file)
      expect(backend.uploadedAvatars).toEqual([file])
      expect(wrapper.get('[data-testid="account-avatar"]').attributes('src')).toBe('/api/developers/1/avatar?v=2')
      expect(wrapper.find('[data-testid="account-avatar-preview"]').exists()).toBe(false)
    })

    it('shows the new avatar in the developer list', async () => {
      installDevelopersBackend()
      const { wrapper, router } = await openAccount()

      await chooseFile(wrapper, png())
      await wrapper.get('[data-testid="account-avatar-submit"]').trigger('click')
      await flushPromises()
      await router.push('/developers')
      await flushPromises()

      const row = wrapper.get('[data-testid="developer-row"][data-developer-id="1"]')
      expect(row.get('[data-testid="developer-avatar"]').attributes('src')).toBe('/api/developers/1/avatar?v=2')
    })

    it('keeps the previous avatar and shows the error when the file is not an image', async () => {
      const { backend } = installDevelopersBackend()
      const { wrapper } = await openAccount()

      await chooseFile(wrapper, new File(['not an image'], 'notes.txt', { type: 'text/plain' }))
      await wrapper.get('[data-testid="account-avatar-submit"]').trigger('click')
      await flushPromises()

      expect(wrapper.get('[role="alert"]').text()).toContain('This file is not a valid image.')
      expect(backend.uploadedAvatars).toHaveLength(0)
      expect(wrapper.get('[data-testid="account-avatar"]').attributes('src')).toBe('/api/developers/1/avatar?v=1')
    })
  })
})
