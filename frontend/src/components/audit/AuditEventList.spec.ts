import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import AuditEventList from './AuditEventList.vue'

const event = {
  id: 1,
  occurred_at: '2026-12-23T10:00:00+00:00',
  action: 'login.succeeded',
  label: 'Signed in',
  success: true,
  actor: null,
  subject: 'ada@example.test',
  target: null,
  origin: 'web',
  ip: null,
  browser: null,
  details: [] as { key: string; label: string; value: string }[],
}

describe('AuditEventList', () => {
  it('flags a sign-in from a new browser', () => {
    const wrapper = mount(AuditEventList, {
      props: { events: [event, { ...event, id: 2, details: [{ key: 'new_browser', label: 'New browser', value: 'Yes' }] }] },
      global: { stubs: { Icon: true } },
    })

    expect(wrapper.findAll('[data-new-browser]')).toHaveLength(1)
  })
})
