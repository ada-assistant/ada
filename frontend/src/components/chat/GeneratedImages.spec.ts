import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import GeneratedImages from './GeneratedImages.vue'

const images = [
  { id: 'a', kind: 'image', url: '/api/web/media/a' },
  { id: 'b', kind: 'image', url: '/api/web/media/b' },
]

describe('GeneratedImages', () => {
  it('shows each image from its own URL, opening the original in a new tab', () => {
    const w = mount(GeneratedImages, { props: { images } })

    expect(w.findAll('img').map((i) => i.attributes('src'))).toEqual(['/api/web/media/a', '/api/web/media/b'])
    const link = w.find('a')
    expect(link.attributes('href')).toBe('/api/web/media/a')
    expect(link.attributes('target')).toBe('_blank')
    expect(link.attributes('rel')).toContain('noopener')
  })

  it('replaces an image that failed to load with a notice, leaving the others', async () => {
    const w = mount(GeneratedImages, { props: { images } })

    await w.find('img').trigger('error')

    expect(w.findAll('img')).toHaveLength(1)
    expect(w.find('img').attributes('src')).toBe('/api/web/media/b')
    expect(w.text()).toContain('chat.assistant.image_unavailable')
  })
})
