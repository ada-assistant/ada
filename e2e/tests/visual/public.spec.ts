import { shoot } from '../../support/visual'

// the pages anyone sees before signing in
shoot([
  { name: 'login', path: '/login', ready: (page) => page.getByRole('heading', { name: 'Sign in' }).waitFor() },
  { name: 'reset-request', path: '/reset-password' },
  { name: 'reset-check-email', path: '/reset-password/check-email' },
  { name: 'reset-unknown-token', path: '/reset-password/reset/not-a-token' },
  { name: 'offline', path: '/offline' },
])
