import { beforeAll, describe, expect, it } from 'vitest'
import { ApiError } from '@/api/client'
import { setLocale } from './useTrans'
import { useForm } from './useForm'

beforeAll(() => setLocale('en'))

describe('useForm', () => {
  it('resolves true and leaves no error when the action succeeds', async () => {
    const form = useForm()
    expect(await form.submit(async () => 'ok')).toBe(true)
    expect(form.errors).toEqual({})
    expect(form.formError).toBeNull()
    expect(form.submitting).toBe(false)
  })

  it('maps a 422 to per-field errors, in snake_case', async () => {
    const form = useForm()
    const ok = await form.submit(async () => {
      throw new ApiError(422, { violations: [{ propertyPath: 'imapHost', title: 'Required' }, { propertyPath: 'label', title: 'Too long' }] })
    })
    expect(ok).toBe(false)
    expect(form.fieldErrors('imap_host')).toEqual(['Required'])
    expect(form.fieldErrors('label')).toEqual(['Too long'])
    expect(form.fieldErrors('missing')).toEqual([])
  })

  it('puts a violation without a field into formError', async () => {
    const form = useForm()
    await form.submit(async () => {
      throw new ApiError(422, { violations: [{ title: 'Something general' }] })
    })
    expect(form.formError).toBe('Something general')
  })

  it('never swallows a 422 whose violations the form does not show', async () => {
    const form = useForm()
    await form.submit(async () => {
      throw new ApiError(422, { detail: 'Nope' })
    })
    expect(form.formError).toBe('Nope')
  })

  it('reports a 429 as a rate limit and any other status by its message', async () => {
    const form = useForm()
    await form.submit(async () => {
      throw new ApiError(429, null)
    })
    expect(form.formError).toBe('Too many attempts. Please wait a few minutes and try again.')
    await form.submit(async () => {
      throw new ApiError(409, { detail: 'Conflict', code: 'x' })
    })
    expect(form.formError).toBe('Conflict')
  })

  it('clears the previous errors on the next submission', async () => {
    const form = useForm()
    await form.submit(async () => {
      throw new ApiError(422, { violations: [{ propertyPath: 'a', title: 'bad' }] })
    })
    await form.submit(async () => 'ok')
    expect(form.errors).toEqual({})
  })

  it('rethrows what is not an API error', async () => {
    const form = useForm()
    await expect(form.submit(async () => Promise.reject(new TypeError('boom')))).rejects.toThrow('boom')
    expect(form.submitting).toBe(false)
  })
})
