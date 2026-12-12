import { afterEach, vi } from 'vitest'
import { resetLog } from '@/lib/log'

// the logger keeps a queue and a timer for the life of the page: a spec that logs must not post after it ended
afterEach(() => resetLog())

// the SDK is a lazy chunk that builds a transport (an iframe, a fetch): a spec that logs an error must not load it
vi.mock('@/lib/sentry', () => ({ capture: vi.fn(), resetSentry: vi.fn() }))
