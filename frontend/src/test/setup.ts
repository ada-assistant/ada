import { afterEach } from 'vitest'
import { resetLog } from '@/lib/log'

// the logger keeps a queue and a timer for the life of the page: a spec that logs must not post after it ended
afterEach(() => resetLog())
