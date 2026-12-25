/// <reference lib="webworker" />
import { ExpirationPlugin } from 'workbox-expiration'
import { cleanupOutdatedCaches, createHandlerBoundToURL, precacheAndRoute } from 'workbox-precaching'
import { NavigationRoute, registerRoute } from 'workbox-routing'
import { CacheFirst, NetworkOnly } from 'workbox-strategies'
import { applyBadge, readPush, reportFromWorker } from './lib/swBadge'
import { resolveClickUrl } from './lib/swUrl'

declare const self: ServiceWorkerGlobalScope

precacheAndRoute(self.__WB_MANIFEST)
cleanupOutdatedCaches()

// these stay server-rendered or authenticated: never answered with the shell
registerRoute(new NavigationRoute(createHandlerBoundToURL('/index.html'), {
  denylist: [/^\/api\//, /^\/\.well-known\//, /^\/_(profiler|wdt)\b/],
}))

registerRoute(({ url }) => url.pathname.startsWith('/api/'), new NetworkOnly())

registerRoute(
  ({ request, url }) => request.destination === 'image' && url.origin === self.location.origin,
  new CacheFirst({ cacheName: 'images', plugins: [new ExpirationPlugin({ maxEntries: 60, maxAgeSeconds: 30 * 24 * 3600 })] }),
)

self.addEventListener('push', (event) => {
  const push = event.data ? readPush(event.data.json()) : undefined
  if (!push) return

  event.waitUntil(
    (async () => {
      if (Notification.permission === 'granted') await self.registration.showNotification(push.title, push.options)

      // the OS icon badge moves even with the app closed, unlike options.badge (the tray icon)
      await applyBadge(navigator, push.unread, reportFromWorker)
    })(),
  )
})

self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  const url = resolveClickUrl(event.notification.data?.url, self.registration.scope)

  event.waitUntil(
    (async () => {
      const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true })
      const exact = windows.find((client) => client.url === url)
      if (exact) return exact.focus()

      const inScope = windows.find((client) => client.url.startsWith(self.registration.scope))
      if (inScope) {
        await inScope.focus()
        return inScope.navigate(url)
      }
      return self.clients.openWindow(url)
    })(),
  )
})

self.addEventListener('message', (event) => {
  if (event.data?.type === 'SKIP_WAITING') void self.skipWaiting()
})
