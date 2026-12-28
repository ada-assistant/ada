import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import AudioPlayer from './AudioPlayer.vue'

const render = () => mount(AudioPlayer, { props: { src: '/api/web/media/a' }, attachTo: document.body, global: { stubs: { Icon: true } } })

// jsdom has no media pipeline: give the element what the player drives
let paused = true
beforeEach(() => {
  paused = true
  vi.spyOn(HTMLMediaElement.prototype, 'paused', 'get').mockImplementation(() => paused)
  vi.spyOn(HTMLMediaElement.prototype, 'play').mockImplementation(() => {
    paused = false
    return Promise.resolve()
  })
  vi.spyOn(HTMLMediaElement.prototype, 'pause').mockImplementation(() => {
    paused = true
  })
})
afterEach(() => {
  vi.restoreAllMocks()
  document.body.innerHTML = ''
})

const setTimes = async (w: ReturnType<typeof render>, duration: number, currentTime = 0) => {
  const el = w.find('audio').element as HTMLAudioElement
  Object.defineProperty(el, 'duration', { value: duration, configurable: true })
  Object.defineProperty(el, 'currentTime', { value: currentTime, writable: true, configurable: true })
  await w.find('audio').trigger('loadedmetadata')
  await w.find('audio').trigger('timeupdate')
}

describe('AudioPlayer', () => {
  it('loads the file from its URL, offers it for download and loads nothing until played', () => {
    const w = render()

    expect(w.find('audio').attributes('src')).toBe('/api/web/media/a')
    expect(w.find('audio').attributes('preload')).toBe('metadata')
    expect(w.find('a[download]').attributes('href')).toBe('/api/web/media/a')
  })

  it('plays and pauses from its one button, labelled for what it will do', async () => {
    const w = render()
    const button = w.find('button')
    expect(button.attributes('aria-label')).toBe('chat.audio.play')

    await button.trigger('click')
    await w.find('audio').trigger('play')
    expect(HTMLMediaElement.prototype.play).toHaveBeenCalledOnce()
    expect(button.attributes('aria-label')).toBe('chat.audio.pause')

    await button.trigger('click')
    await w.find('audio').trigger('pause')
    expect(HTMLMediaElement.prototype.pause).toHaveBeenCalledOnce()
    expect(button.attributes('aria-label')).toBe('chat.audio.play')
  })

  it('shows the position and the length, and seeks from the slider', async () => {
    const w = render()
    await setTimes(w, 83, 12)

    expect(w.text()).toContain('0:12 / 1:23')
    const range = w.find('input[type="range"]')
    expect(range.attributes('max')).toBe('83')
    expect(range.attributes('disabled')).toBeUndefined()

    await range.setValue('40')
    expect((w.find('audio').element as HTMLAudioElement).currentTime).toBe(40)
  })

  it('keeps the slider at rest while the length is unknown', async () => {
    const w = render()
    await setTimes(w, Number.POSITIVE_INFINITY)

    expect(w.find('input[type="range"]').attributes('disabled')).toBeDefined()
    expect(w.text()).toContain('0:00 / 0:00')
  })

  it('rewinds when the sound ends', async () => {
    const w = render()
    await setTimes(w, 30, 29)
    await w.find('audio').trigger('play')
    await w.find('audio').trigger('ended')

    expect(w.find('button').attributes('aria-label')).toBe('chat.audio.play')
    expect(w.text()).toContain('0:00 / 0:30')
  })

  it('pauses another player that is playing when it starts', async () => {
    document.body.insertAdjacentHTML('beforeend', '<video id="other"></video>')
    const other = document.getElementById('other') as HTMLVideoElement
    const otherPause = vi.fn()
    other.pause = otherPause
    const w = render()
    // the mocked getter is shared by every element: the video reads as playing, the player as not yet
    paused = false

    await w.find('audio').trigger('play')

    expect(otherPause).toHaveBeenCalledOnce()
  })

  it('replaces itself with a notice when the file cannot be loaded', async () => {
    const w = render()

    await w.find('audio').trigger('error')

    expect(w.find('audio').exists()).toBe(false)
    expect(w.text()).toContain('chat.assistant.audio_unavailable')
  })

  it('starts by itself when asked to, with nothing to download', async () => {
    const w = mount(AudioPlayer, { props: { src: '/speech/a', autoplay: true, download: false }, attachTo: document.body, global: { stubs: { Icon: true } } })
    await w.vm.$nextTick()

    expect(HTMLMediaElement.prototype.play).toHaveBeenCalledOnce()
    expect(w.find('a[download]').exists()).toBe(false)
  })

  it('stays ready when the browser refuses to start by itself: the next tap plays', async () => {
    vi.spyOn(HTMLMediaElement.prototype, 'play').mockRejectedValueOnce(Object.assign(new Error('gesture'), { name: 'NotAllowedError' }))
    const w = mount(AudioPlayer, { props: { src: '/speech/a', autoplay: true }, attachTo: document.body, global: { stubs: { Icon: true } } })
    await new Promise((resolve) => setTimeout(resolve))

    expect(w.find('audio').exists()).toBe(true)
    expect(w.find('button').attributes('aria-label')).toBe('chat.audio.play')

    await w.find('button').trigger('click')
    expect(HTMLMediaElement.prototype.play).toHaveBeenCalledTimes(2)
  })
})
