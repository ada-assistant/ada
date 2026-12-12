import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '@/api/client'
import { answerReauth, confirmIdentity, isReauthRequired, ReauthCancelled, reauthState, withReauth } from './reauth'

const stale = () => new ApiError(403, { code: 'reauth_required' })

describe('reauth', () => {
  beforeEach(() => answerReauth(false))

  it('recognises only the API asking for a recent sign-in', () => {
    expect(isReauthRequired(stale())).toBe(true)
    expect(isReauthRequired(new ApiError(403, { code: 'forbidden' }))).toBe(false)
    expect(isReauthRequired(new ApiError(401, { code: 'reauth_required' }))).toBe(false)
    expect(isReauthRequired(new Error('x'))).toBe(false)
  })

  it('does not open the dialog when the action succeeds', async () => {
    expect(await withReauth(async () => 'done')).toBe('done')
    expect(reauthState.open).toBe(false)
  })

  it('lets any other error through', async () => {
    await expect(withReauth(() => Promise.reject(new ApiError(500, null)))).rejects.toThrow()
    expect(reauthState.open).toBe(false)
  })

  it('asks for the identity, then replays the action once', async () => {
    const action = vi.fn().mockRejectedValueOnce(stale()).mockResolvedValueOnce('replayed')

    const result = withReauth(action)
    await vi.waitFor(() => expect(reauthState.open).toBe(true))
    expect(action).toHaveBeenCalledTimes(1)
    answerReauth(true)

    expect(await result).toBe('replayed')
    expect(action).toHaveBeenCalledTimes(2)
    expect(reauthState.open).toBe(false)
  })

  it('gives up with ReauthCancelled when the dialog is closed', async () => {
    const action = vi.fn().mockRejectedValue(stale())

    const result = withReauth(action)
    await vi.waitFor(() => expect(reauthState.open).toBe(true))
    answerReauth(false)

    await expect(result).rejects.toBeInstanceOf(ReauthCancelled)
    expect(action).toHaveBeenCalledTimes(1)
  })

  it('does not loop when the replay is refused again', async () => {
    const action = vi.fn().mockRejectedValue(stale())

    const result = withReauth(action)
    await vi.waitFor(() => expect(reauthState.open).toBe(true))
    answerReauth(true)

    await expect(result).rejects.toBeInstanceOf(ApiError)
    expect(action).toHaveBeenCalledTimes(2)
    expect(reauthState.open).toBe(false)
  })

  it('shares one dialog between simultaneous requests', async () => {
    const first = confirmIdentity()
    const second = confirmIdentity()

    expect(first).toBe(second)
    answerReauth(true)
    expect(await first).toBe(true)
  })
})
