import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import Skeleton from '../Skeleton.vue'
import SkeletonText from '../SkeletonText.vue'
import MessageListSkeleton from './MessageListSkeleton.vue'
import PageHeadingSkeleton from './PageHeadingSkeleton.vue'
import ResourceGridSkeleton from './ResourceGridSkeleton.vue'
import RowListSkeleton from './RowListSkeleton.vue'

describe('Skeleton', () => {
  it('is hidden from assistive tech and lets the caller override its classes', () => {
    const wrapper = mount(Skeleton, { attrs: { class: 'h-4 rounded-xl' } })
    expect(wrapper.attributes('aria-hidden')).toBe('true')
    expect(wrapper.classes()).toEqual(expect.arrayContaining(['animate-pulse', 'motion-reduce:animate-none', 'h-4', 'rounded-xl']))
    expect(wrapper.classes()).not.toContain('rounded-lg')
  })
})

describe('composed skeletons', () => {
  it.each([
    ['ResourceGridSkeleton', ResourceGridSkeleton],
    ['RowListSkeleton', RowListSkeleton],
    ['PageHeadingSkeleton', PageHeadingSkeleton],
    ['MessageListSkeleton', MessageListSkeleton],
  ])('%s announces itself as a busy status region', (_name, component) => {
    const wrapper = mount(component)
    expect(wrapper.attributes('role')).toBe('status')
    expect(wrapper.attributes('aria-busy')).toBe('true')
    expect(wrapper.find('.sr-only').text()).toBe('common.loading')
  })

  it('renders as many cards as asked, with a meta row only on request', () => {
    expect(mount(ResourceGridSkeleton).findAll('[data-skeleton-card]')).toHaveLength(4)
    const wrapper = mount(ResourceGridSkeleton, { props: { count: 2, meta: true } })
    expect(wrapper.findAll('[data-skeleton-card]')).toHaveLength(2)
    expect(wrapper.findAll('[data-skeleton-meta]')).toHaveLength(2)
    expect(mount(ResourceGridSkeleton, { props: { count: 2 } }).findAll('[data-skeleton-meta]')).toHaveLength(0)
  })

  it('renders as many rows as asked, with or without the leading icon', () => {
    expect(mount(RowListSkeleton).findAll('[data-skeleton-row]')).toHaveLength(3)
    const wrapper = mount(RowListSkeleton, { props: { count: 2, icon: false } })
    expect(wrapper.findAll('[data-skeleton-row]')).toHaveLength(2)
    expect(wrapper.find('[data-skeleton-icon]').exists()).toBe(false)
    expect(mount(RowListSkeleton).findAll('[data-skeleton-icon]')).toHaveLength(3)
  })

  it('reserves the row actions and drops the meta line on request', () => {
    const wrapper = mount(RowListSkeleton, { props: { count: 2, actions: 2, meta: false } })
    expect(wrapper.findAll('[data-skeleton-action]')).toHaveLength(4)
    expect(wrapper.findAll('[data-skeleton-row] .text-xs')).toHaveLength(0)
    expect(mount(RowListSkeleton).findAll('[data-skeleton-action]')).toHaveLength(0)
  })

  it('shapes the card meta as pills or as a text line', () => {
    const badges = mount(ResourceGridSkeleton, { props: { count: 1, meta: 'badges' } })
    expect(badges.findAll('[data-skeleton-meta] .h-5')).toHaveLength(2)
    const text = mount(ResourceGridSkeleton, { props: { count: 1, meta: 'text' } })
    expect(text.findAll('[data-skeleton-meta] .h-5')).toHaveLength(0)
    expect(text.find('[data-skeleton-meta]').exists()).toBe(true)
  })

  it('shows the known icon tile in the heading and reserves the bar only on request', () => {
    const plain = mount(PageHeadingSkeleton)
    expect(plain.find('[data-skeleton-bar]').exists()).toBe(false)
    expect(plain.find('.ring-1').exists()).toBe(false)
    const known = mount(PageHeadingSkeleton, { props: { icon: 'lucide:rss', bar: true } })
    expect(known.find('[data-skeleton-bar]').exists()).toBe(true)
    expect(known.find('.ring-1').exists()).toBe(true)
    const withBar = mount(PageHeadingSkeleton, { slots: { bar: '<span data-bar />' } })
    expect(withBar.find('[data-bar]').exists()).toBe(true)
    expect(withBar.find('[data-skeleton-bar]').exists()).toBe(false)
  })
})

describe('SkeletonText', () => {
  it('takes the line box of the text it stands in for and bars it at the given width', () => {
    const wrapper = mount(SkeletonText, { props: { width: 'w-1/3' }, attrs: { class: 'text-sm' } })
    expect(wrapper.classes()).toEqual(expect.arrayContaining(['h-[1lh]', 'text-sm']))
    expect(wrapper.attributes('aria-hidden')).toBe('true')
    expect(wrapper.find('.animate-pulse').classes()).toEqual(expect.arrayContaining(['h-[0.7em]', 'w-1/3']))
  })
})
