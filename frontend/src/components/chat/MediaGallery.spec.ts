import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import type { GeneratedMedia } from '@/lib/events'
import MediaGallery from './MediaGallery.vue'

const media: GeneratedMedia[] = [
  { id: 'i', kind: 'image', url: '/api/web/media/i' },
  { id: 'a', kind: 'audio', url: '/api/web/media/a' },
  { id: 'v', kind: 'video', url: '/api/web/media/v' },
]

const render = (items = media) => mount(MediaGallery, { props: { media: items }, global: { stubs: { Icon: true } } })

describe('MediaGallery', () => {
  it('gives each kind its own player', () => {
    const w = render()

    expect(w.findComponent({ name: 'GeneratedImages' }).props('images')).toEqual([media[0]])
    expect(w.findComponent({ name: 'AudioPlayer' }).props('src')).toBe('/api/web/media/a')
    expect(w.find('video').exists()).toBe(true)
  })

  it('plays a video inline with native controls and paints its first frame', () => {
    const video = render().find('video')

    expect(video.attributes('src')).toBe('/api/web/media/v#t=0.001')
    expect(video.attributes('controls')).toBeDefined()
    expect(video.attributes('playsinline')).toBeDefined()
    expect(video.attributes('preload')).toBe('metadata')
    expect(video.attributes('aria-label')).toBe('chat.assistant.video_label')
  })

  it('replaces a video that failed to load with a notice', async () => {
    const w = render()

    await w.find('video').trigger('error')

    expect(w.find('video').exists()).toBe(false)
    expect(w.text()).toContain('chat.assistant.video_unavailable')
  })

  it('offers a file as a download card', () => {
    const w = render([{ id: 'f', kind: 'file', url: '/api/web/media/f', filename: 'a.csv', size: 10 }])

    expect(w.findComponent({ name: 'FileAttachment' }).props('file').filename).toBe('a.csv')
  })

  it('renders only what it is given', () => {
    const w = render([media[1]])

    expect(w.findComponent({ name: 'GeneratedImages' }).exists()).toBe(false)
    expect(w.find('video').exists()).toBe(false)
    expect(w.findComponent({ name: 'AudioPlayer' }).exists()).toBe(true)
  })
})
