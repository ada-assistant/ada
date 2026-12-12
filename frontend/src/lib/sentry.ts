import { BrowserClient, defaultStackParser, makeFetchTransport, Scope } from '@sentry/browser'

// The browser's Sentry reporter, loaded on the first error (see log.ts). It is the bare client, not
// `Sentry.init()`: no default integration, so no global handler (errorReporting.ts owns those), no
// automatic breadcrumb (clicks, console and the URL of every fetch would travel) and no session.
// The page never learns the DSN: events go to our own API, which forwards them (the DSN below only
// satisfies the SDK, the tunnel ignores it).

export interface Capture {
  /** what was happening, in a few words: the label of the log call */
  message: string
  /** `message` plus the cause, for what is not an Error */
  text: string
  error?: unknown
  route?: string
  path: string
  context: Record<string, string>
  breadcrumbs: Array<{ text: string; at: number }>
}

const TUNNEL = '/api/web/client-envelope'

let client: BrowserClient | undefined

function boot(): BrowserClient {
  if (client) return client
  client = new BrowserClient({
    dsn: `${location.protocol}//public@${location.host}/0`,
    tunnel: TUNNEL,
    transport: makeFetchTransport,
    stackParser: defaultStackParser,
    integrations: [],
    release: import.meta.env.VITE_APP_RELEASE ? String(import.meta.env.VITE_APP_RELEASE) : undefined,
    sendClientReports: false,
  })
  client.init()
  return client
}

export function capture(entry: Capture): void {
  const scope = new Scope()
  scope.setClient(boot())
  scope.setLevel('error')
  scope.setTags({ ...entry.context, ...(entry.route ? { route: entry.route } : {}), where: entry.message })
  scope.addEventProcessor((event) => {
    event.request = { url: entry.path }
    return event
  })
  for (const crumb of entry.breadcrumbs) scope.addBreadcrumb({ message: crumb.text, timestamp: crumb.at / 1000, level: 'info' })

  if (entry.error instanceof Error) scope.captureException(entry.error)
  else scope.captureMessage(entry.text)
}

/** For tests: forgets the client so the next capture builds a fresh one. */
export function resetSentry(): void {
  client = undefined
}
