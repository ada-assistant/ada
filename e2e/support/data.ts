// what api/src/DataFixtures/E2eFixtures.php loads: keep the two in step

export const PASSWORD = 'Password-e2e-12345'
export const TOTP_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'
// the "now" every date of the fixtures is counted from: the screenshots give it to the browser as its clock
export const NOW = '2026-03-12T09:30:00Z'

export const accounts = {
  admin: 'admin@example.com',
  user: 'user@example.com',
  totp: 'totp@example.com',
  blocked: 'blocked@example.com',
  empty: 'empty@example.com',
  password: 'password@example.com',
  preferences: 'preferences@example.com',
  delete: 'delete@example.com',
  managed: 'managed@example.com',
} as const

export type Account = keyof typeof accounts

// Accounts with nothing in them, for the tests that send messages: the API takes thirty messages a minute from one
// account, which a suite on a single one would exceed. A test always gets the same one.
export const WRITERS = 6
export const writer = (n: number): string => `writer${n}@example.com`

export const conversations = {
  rich: '0195f000-0000-7000-8000-000000000001',
  artifacts: '0195f000-0000-7000-8000-000000000002',
  cli: '0195f000-0000-7000-8000-000000000003',
  approval: '0195f000-0000-7000-8000-000000000004',
  error: '0195f000-0000-7000-8000-000000000005',
  unread: '0195f000-0000-7000-8000-000000000006',
} as const

export const authFile = (account: Account | `writer${number}`): string => `.auth/${account}.json`

// document, slides, page, image, diagram, then the document imported into the first project
export const artifacts = {
  document: '0195f000-0000-7000-8000-000000000101',
  slides: '0195f000-0000-7000-8000-000000000102',
  page: '0195f000-0000-7000-8000-000000000103',
  image: '0195f000-0000-7000-8000-000000000104',
  diagram: '0195f000-0000-7000-8000-000000000105',
  upload: '0195f000-0000-7000-8000-000000000106',
} as const
