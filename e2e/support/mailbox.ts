import { expect, request } from '@playwright/test'

const MAILPIT = 'http://mailer:8025'

type Summary = { ID: string; Subject: string }

// the latest e-mail an address received, as text: the worker sends it a moment after the request
export async function lastMail(to: string, subject?: RegExp): Promise<{ subject: string; text: string }> {
  const api = await request.newContext({ baseURL: MAILPIT })
  try {
    let found: Summary | undefined
    await expect(async () => {
      const response = await api.get('/api/v1/search', { params: { query: `to:${to}` } })
      const { messages } = (await response.json()) as { messages: Summary[] }
      found = messages.find((message) => !subject || subject.test(message.Subject))
      expect(found, `an e-mail to ${to}`).toBeDefined()
    }).toPass({ timeout: 30_000 })

    const message = (await (await api.get(`/api/v1/message/${found!.ID}`)).json()) as { Subject: string; Text: string; HTML: string }
    return { subject: message.Subject, text: `${message.Text}\n${message.HTML}` }
  } finally {
    await api.dispose()
  }
}

export function linkIn(text: string, path: RegExp): string {
  const match = text.match(new RegExp(`https?://[^\\s"'<>]*${path.source}[^\\s"'<>]*`))
  if (!match) throw new Error(`No link matching ${path} in the e-mail`)
  const url = new URL(match[0].replace(/&amp;/g, '&'))
  return url.pathname + url.search
}
