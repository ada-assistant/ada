import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { ApiError } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { router, routes } from './router'

beforeEach(async () => {
  setActivePinia(createPinia())
  await router.replace('/offline').catch(() => undefined)
})

describe('router guard', () => {
  it('lands on /offline, remembering the target, when /me cannot be reached at all', async () => {
    vi.spyOn(useAuthStore(), 'load').mockRejectedValue(new TypeError('Failed to fetch'))
    await router.push('/memory')
    expect(router.currentRoute.value.name).toBe('offline')
    expect(router.currentRoute.value.query.redirect).toBe('/memory')
  })

  it('still sends an unauthenticated visitor to the login form', async () => {
    vi.spyOn(useAuthStore(), 'load').mockResolvedValue(false)
    await router.push('/memory')
    expect(router.currentRoute.value.name).toBe('login')
  })

  it('does not hide a real HTTP error behind the offline page', async () => {
    vi.spyOn(useAuthStore(), 'load').mockRejectedValue(new ApiError(500, null))
    await expect(router.push('/memory')).rejects.toBeInstanceOf(ApiError)
  })
})

describe('settings redirects', () => {
  it.each([
    ['/settings/calendars', 'calendars'],
    ['/settings/feeds', 'feeds'],
    ['/settings/connectors', 'connectors'],
  ])('%s opens Personnaliser on its tab', async (path, tab) => {
    useAuthStore().session = { user: { email: 'ada@example.com' } } as never
    await router.push(path)
    expect(router.currentRoute.value.name).toBe('customize')
    expect(router.currentRoute.value.query.tab).toBe(tab)
  })
})

describe('source routes', () => {
  it.each([
    ['/settings/calendars/new', 'calendar-new'],
    ['/settings/calendars/3', 'calendar'],
    ['/settings/calendars/3/edit', 'calendar-edit'],
    ['/settings/feeds/new', 'feed-new'],
    ['/settings/feeds/9', 'feed'],
    ['/settings/feeds/9/edit', 'feed-edit'],
  ])('%s resolves to %s, "new" never read as an id', (path, name) => {
    expect(router.resolve(path).name).toBe(name)
  })
})

describe('profile anchors', () => {
  it.each([
    ['/profile?tab=devices', 'profile-devices', '/profile/devices'],
    ['/profile?tab=usage', 'profile-usage', '/profile/usage'],
    ['/profile#security', 'profile-security', '/profile/security'],
    ['/profile?tab=nope', 'profile', '/profile?tab=nope'],
  ])('%s lands on %s', async (path, name, fullPath) => {
    useAuthStore().session = { user: { email: 'ada@example.com' } } as never
    await router.push(path)
    expect(router.currentRoute.value.name).toBe(name)
    expect(router.currentRoute.value.fullPath).toBe(fullPath)
  })
})

describe('tab titles', () => {
  it('names every page that renders a view', () => {
    const missing = routes.filter((r) => r.component && !r.meta?.titleKey).map((r) => r.name)
    expect(missing).toEqual([])
  })
})
