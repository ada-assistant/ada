import { describe, expect, it } from 'vitest'
import { groupTools, headersPayload, knownOauthError, permissionsOf, sharedPermission, withPermissions, type ConnectorTool } from './connectors'

const tool = (name: string, read_only: boolean, permission: ConnectorTool['permission'] = 'allow'): ConnectorTool => ({ name, title: null, description: null, read_only, permission })

describe('groupTools', () => {
  it('lists a tool by the hint its server gave', () => {
    const { readOnly, write } = groupTools([tool('search', true), tool('add', false), tool('get', true)])
    expect(readOnly.map((t) => t.name)).toEqual(['search', 'get'])
    expect(write.map((t) => t.name)).toEqual(['add'])
  })
})

describe('sharedPermission', () => {
  it('names the choice every tool shares', () => {
    expect(sharedPermission([tool('a', true, 'deny'), tool('b', true, 'deny')])).toBe('deny')
  })

  it('says mixed when the choices differ, and nothing for an empty group', () => {
    expect(sharedPermission([tool('a', true, 'deny'), tool('b', true, 'allow')])).toBe('mixed')
    expect(sharedPermission([])).toBeNull()
  })
})

describe('permissionsOf / withPermissions', () => {
  it('builds the map the endpoint takes, and applies it locally', () => {
    const tools = [tool('a', true), tool('b', true)]
    expect(permissionsOf(tools, 'ask_user')).toEqual({ a: 'ask_user', b: 'ask_user' })
    expect(withPermissions(tools, { b: 'deny' }).map((t) => t.permission)).toEqual(['allow', 'deny'])
    expect(tools[1].permission).toBe('allow')
  })
})

describe('knownOauthError', () => {
  it('keeps a code the SPA can word and turns anything else into a generic failure', () => {
    expect(knownOauthError('access_denied')).toBe('access_denied')
    expect(knownOauthError('<script>')).toBe('oauth_failed')
    expect(knownOauthError(undefined)).toBe('oauth_failed')
  })
})

describe('headersPayload', () => {
  it('drops blank names, trims, and lets the last of a repeated name win', () => {
    expect(headersPayload([{ name: ' X-Api-Key ', value: ' a ' }, { name: '', value: 'x' }, { name: 'X-Api-Key', value: 'b' }, { name: 'X-Keep', value: '' }])).toEqual({ 'X-Api-Key': 'b', 'X-Keep': '' })
  })
})
