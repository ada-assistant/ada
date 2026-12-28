import { mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { useTiersStore } from '@/stores/tiers'
import Composer from './Composer.vue'

const dictation = vi.hoisted(() => ({ startRecording: vi.fn(), transcribe: vi.fn() }))
vi.mock('@/lib/dictation', () => dictation)

const modes = [
  { name: 'light', label: 'Light', description: 'Fast.', is_default: true },
  { name: 'deep', label: 'Deep', description: 'Slow.', is_default: false },
]
const tiers = [
  { name: 'fast', label: 'Fast', description: 'Quick answers', is_default: true, privacy: 'public', reasoning: modes },
  { name: 'expert', label: 'Expert', description: 'Deepest', is_default: false, privacy: 'private', reasoning: [modes[0]] },
  { name: 'eye', label: 'Eye', description: 'Sees images', is_default: false, privacy: 'public', reasoning: null, vision: true },
]
const uploads = { max_file_bytes: 2 * 1024 * 1024, max_files: 2, max_total_bytes: 3 * 1024 * 1024 }

function render(props: Record<string, unknown> = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useTiersStore().tiers = tiers as never
  useAuthStore().session = { uploads } as never
  return mount(Composer, {
    props: { placeholder: 'Reply', busy: false, tier: 'fast', reasoning: 'light', ...props },
    global: { plugins: [pinia], stubs: { Icon: true } },
    attachTo: document.body,
  })
}

const flush = async () => {
  await nextTick()
  await nextTick()
}
const panel = (w: ReturnType<typeof render>) => w.find('[role="menu"]')
const phone = () => vi.stubGlobal('matchMedia', (q: string) => ({ matches: true, media: q, addEventListener: () => undefined, removeEventListener: () => undefined }))

beforeEach(() => {
  document.body.innerHTML = ''
  vi.stubGlobal('matchMedia', (q: string) => ({ matches: false, media: q, addEventListener: () => undefined, removeEventListener: () => undefined }))
})

describe('Composer model sheet on a phone', () => {
  beforeEach(() => {
    phone()
    HTMLDialogElement.prototype.showModal = function () {
      this.setAttribute('open', '')
    }
    HTMLDialogElement.prototype.close = function () {
      this.removeAttribute('open')
    }
  })

  it('opens a sheet rather than a popover from the trigger', async () => {
    const w = render()
    expect(w.find('[role="menu"]').exists()).toBe(false)
    await w.find('button[aria-haspopup="dialog"]').trigger('click')
    await flush()
    expect(w.find('dialog').attributes('open')).toBeDefined()
    w.unmount()
  })

  it('closes once a model is picked', async () => {
    const w = render()
    await w.find('button[aria-haspopup="dialog"]').trigger('click')
    await flush()
    await w.find('dialog [role="radiogroup"] [role="radio"]:nth-child(2)').trigger('click')
    await flush()
    expect(w.emitted('update:tier')![0]).toEqual(['expert'])
    expect(w.find('dialog').attributes('open')).toBeUndefined()
    w.unmount()
  })

  it('stays open when a reasoning mode is picked', async () => {
    const w = render()
    await w.find('button[aria-haspopup="dialog"]').trigger('click')
    await flush()
    await w.findAll('dialog [role="radio"][aria-checked]').find((r) => r.text() === 'Deep')!.trigger('click')
    await flush()
    expect(w.emitted('update:reasoning')![0]).toEqual(['deep'])
    expect(w.find('dialog').attributes('open')).toBeDefined()
    w.unmount()
  })

  it('gives the keyboard back to the textarea once the sheet closes, if it was open when the sheet opened', async () => {
    const w = render()
    const textarea = w.find('textarea').element as HTMLTextAreaElement
    textarea.focus()
    await w.find('button[aria-haspopup="dialog"]').trigger('click')
    await flush()
    expect(document.activeElement).not.toBe(textarea)
    await w.find('dialog [role="radiogroup"] [role="radio"]:nth-child(2)').trigger('click')
    await flush()
    expect(document.activeElement).toBe(textarea)
    w.unmount()
  })

  it('leaves the focus alone when the sheet closes and nothing was being typed', async () => {
    const w = render()
    await w.find('button[aria-haspopup="dialog"]').trigger('click')
    await flush()
    await w.find('dialog [role="radiogroup"] [role="radio"]:nth-child(2)').trigger('click')
    await flush()
    expect(document.activeElement).not.toBe(w.find('textarea').element)
    w.unmount()
  })

  it('opens on demand too', async () => {
    const w = render()
    ;(w.vm as unknown as { openModelMenu: () => void }).openModelMenu()
    await flush()
    expect(w.find('dialog').attributes('open')).toBeDefined()
    w.unmount()
  })
})

describe('Composer model menu', () => {
  it('names the tier and the mode on the trigger', () => {
    const w = render()
    expect(w.find('button[aria-haspopup]').text()).toContain('Fast')
    expect(w.find('button[aria-haspopup]').text()).toContain('Light')
    w.unmount()
  })

  it('closes when a model is picked', async () => {
    const w = render()
    await w.find('button[aria-haspopup]').trigger('click')
    await flush()
    const options = panel(w).findAll('[role="menuitem"]')
    await options[1].trigger('click')
    await flush()
    expect(w.emitted('update:tier')![0]).toEqual(['expert'])
    expect(panel(w).classes()).toContain('hidden')
    w.unmount()
  })

  it('sets the reasoning from the segmented control and explains the chosen mode', async () => {
    const w = render()
    await w.find('button[aria-haspopup]').trigger('click')
    await flush()
    expect(panel(w).find('[role="radiogroup"]').exists()).toBe(true)
    expect(panel(w).text()).toContain('chat.composer.mode_help')
    await panel(w).findAll('[role="menuitemradio"]')[1].trigger('click')
    await flush()
    expect(w.emitted('update:reasoning')![0]).toEqual(['deep'])
    expect(panel(w).classes()).toContain('hidden')
    w.unmount()
  })

  it('hides the reasoning section when the tier declares a single mode', async () => {
    const w = render({ tier: 'expert' })
    await w.find('button[aria-haspopup]').trigger('click')
    await flush()
    expect(panel(w).find('[role="radiogroup"]').exists()).toBe(false)
    w.unmount()
  })

  it('opens on demand, for the error block\'s "try another model"', async () => {
    const w = render()
    ;(w.vm as unknown as { openModelMenu: () => void }).openModelMenu()
    await flush()
    expect(panel(w).classes()).not.toContain('hidden')
    w.unmount()
  })

  it('does not send an empty message, and trims the one it sends', async () => {
    const w = render()
    await w.find('form').trigger('submit')
    expect(w.emitted('send')).toBeUndefined()
    await w.find('textarea').setValue('  hello ')
    await w.find('form').trigger('submit')
    expect(w.emitted('send')![0]).toEqual([{ message: 'hello', files: [] }])
    w.unmount()
  })

  it('keeps naming the model when there is nothing to choose, as plain text', () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    useTiersStore().tiers = [{ ...tiers[0], reasoning: null }] as never
    const w = mount(Composer, { props: { placeholder: 'Reply', busy: false, tier: 'fast', reasoning: null }, global: { plugins: [pinia], stubs: { Icon: true } } })
    expect(w.find('button[aria-haspopup]').exists()).toBe(false)
    expect(w.text()).toContain('Fast')
    w.unmount()
  })

  it('puts the model and the hint under the bar, not in it, with no icon of their own', () => {
    const w = render({ hint: 'Project context included' })
    expect(w.find('.composer-bar').text()).not.toContain('Project context included')
    expect(w.find('.composer-bar button[aria-haspopup]').exists()).toBe(false)
    const below = w.find('.composer-bar + div')
    expect(below.text()).toContain('Project context included')
    expect(below.find('button[aria-haspopup]').text()).toContain('Fast')
    expect(below.html()).not.toContain('lucide:sparkles')
    w.unmount()
  })
})

describe('Composer while the conversation loads', () => {
  it('swaps the model signature for a placeholder and locks the input', async () => {
    const w = render({ loading: true })
    expect(w.find('[data-skeleton-signature]').exists()).toBe(true)
    expect(w.find('button[aria-haspopup]').exists()).toBe(false)
    const textarea = w.find('textarea')
    expect(textarea.attributes('disabled')).toBeDefined()
    expect(textarea.attributes('placeholder')).toBe('Reply')
    await textarea.setValue('typed anyway')
    expect(w.find('button[type="submit"]').attributes('disabled')).toBeDefined()
    expect(document.activeElement).not.toBe(textarea.element)
    w.unmount()
  })

  it('shows the real signature and leaves the focus alone otherwise', () => {
    const w = render()
    expect(w.find('[data-skeleton-signature]').exists()).toBe(false)
    expect(document.activeElement).not.toBe(w.find('textarea').element)
    w.unmount()
  })
})

describe('Composer attachments', () => {
  const file = (name: string, type = 'text/plain', size = 5) => new File([new Uint8Array(size)], name, { type })
  const chips = (w: ReturnType<typeof render>) => w.findAll('ul li')

  async function pick(w: ReturnType<typeof render>, ...files: File[]) {
    const input = w.find('input[type="file"]')
    Object.defineProperty(input.element, 'files', { value: files, configurable: true })
    await input.trigger('change')
    await flush()
  }

  beforeEach(() => {
    vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: () => 'blob:chip', revokeObjectURL: vi.fn() }))
  })

  it('offers the paperclip only once the limits are known', () => {
    expect(render().find('button[aria-label="chat.composer.attach_files"]').exists()).toBe(true)

    const pinia = createPinia()
    setActivePinia(pinia)
    useTiersStore().tiers = tiers as never
    const bare = mount(Composer, { props: { placeholder: 'Reply', busy: false, tier: 'fast', reasoning: 'light' }, global: { plugins: [pinia], stubs: { Icon: true } } })
    expect(bare.find('button[aria-label="chat.composer.attach_files"]').exists()).toBe(false)
  })

  it('opens the file picker from the paperclip', async () => {
    const w = render()
    const click = vi.spyOn(w.find('input[type="file"]').element as HTMLInputElement, 'click')

    await w.find('button[aria-label="chat.composer.attach_files"]').trigger('click')

    expect(click).toHaveBeenCalled()
    w.unmount()
  })

  it('hands the focus back to the textarea once the picker answers, picked or cancelled', async () => {
    const w = render()
    const textarea = w.find('textarea').element as HTMLTextAreaElement
    const input = w.find('input[type="file"]')
    vi.spyOn(input.element as HTMLInputElement, 'click').mockImplementation(() => undefined)

    for (const done of ['change', 'cancel']) {
      textarea.focus()
      await w.find('button[aria-label="chat.composer.attach_files"]').trigger('click')
      textarea.blur()
      await input.trigger(done)
      expect(document.activeElement).toBe(textarea)
    }
    w.unmount()
  })

  it('leaves the focus alone when the picker opens from an unfocused composer', async () => {
    const w = render()
    const input = w.find('input[type="file"]')
    vi.spyOn(input.element as HTMLInputElement, 'click').mockImplementation(() => undefined)

    await w.find('button[aria-label="chat.composer.attach_files"]').trigger('click')
    await input.trigger('cancel')

    expect(document.activeElement).not.toBe(w.find('textarea').element)
    w.unmount()
  })

  it('shows a chip for a picked file, and files alone are enough to send', async () => {
    const w = render()
    expect(w.find('button[type="submit"]').attributes('disabled')).toBeDefined()

    await pick(w, file('notes.md'))

    expect(chips(w)).toHaveLength(1)
    // what keeps a reload away from files not sent yet
    expect(w.find('[data-unsent]').exists()).toBe(true)
    expect(chips(w)[0].text()).toContain('notes.md')
    expect(w.find('button[type="submit"]').attributes('disabled')).toBeUndefined()
    w.unmount()
  })

  it('sends the files with the message, then clears them', async () => {
    const w = render()
    const notes = file('notes.md')
    await w.find('textarea').setValue('read this')
    await pick(w, notes)

    await w.find('form').trigger('submit')

    expect(w.emitted('send')![0]).toEqual([{ message: 'read this', files: [notes] }])
    expect(chips(w)).toHaveLength(0)
    w.unmount()
  })

  it('removes a chip', async () => {
    const w = render()
    await pick(w, file('a.txt'), file('b.txt'))

    await chips(w)[0].find('button').trigger('click')

    expect(chips(w).map((c) => c.text())).toEqual([expect.stringContaining('b.txt')])
    w.unmount()
  })

  it('previews an image for a model that sees it', async () => {
    const w = render({ tier: 'eye' })

    await pick(w, file('chart.png', 'image/png'))

    expect(w.find('ul img').attributes('src')).toBe('blob:chip')
    expect(w.find('[role="alert"]').exists()).toBe(false)
    w.unmount()
  })

  it('refuses an image for a model that cannot see, and says why', async () => {
    const w = render({ tier: 'fast' })

    await pick(w, file('chart.png', 'image/png'))

    expect(chips(w)).toHaveLength(0)
    expect(w.find('[role="alert"]').text()).toBe('attachment.error.no_vision')
    w.unmount()
  })

  it('refuses a file over the limits and keeps the ones that fit', async () => {
    const w = render()

    await pick(w, file('ok.txt'), file('big.txt', 'text/plain', 3 * 1024 * 1024), file('also-ok.txt'), file('one-too-many.txt'))

    expect(chips(w).map((c) => c.find('span').text())).toEqual(['ok.txt', 'also-ok.txt'])
    expect(w.find('[role="alert"]').text()).toBe('attachment.error.too_large')
    w.unmount()
  })

  it('attaches a dropped file, and only while dragging shows the drop hint', async () => {
    const w = render()
    const bar = w.find('.composer-bar')

    await bar.trigger('dragenter')
    expect(bar.classes()).toContain('composer-bar--dragover')
    await bar.trigger('drop', { dataTransfer: { files: [file('dropped.csv', 'text/csv')] } })
    await flush()

    expect(bar.classes()).not.toContain('composer-bar--dragover')
    expect(chips(w)[0].text()).toContain('dropped.csv')
    w.unmount()
  })

  it('attaches a pasted file instead of its name', async () => {
    const w = render({ tier: 'eye' })
    const event = new Event('paste', { bubbles: true, cancelable: true }) as Event & { clipboardData: unknown }
    event.clipboardData = { files: [file('screenshot.png', 'image/png')] }

    w.find('textarea').element.dispatchEvent(event)
    await flush()

    expect(event.defaultPrevented).toBe(true)
    expect(chips(w)[0].text()).toContain('screenshot.png')
    w.unmount()
  })

  it('leaves a plain text paste alone', async () => {
    const w = render()
    const event = new Event('paste', { bubbles: true, cancelable: true }) as Event & { clipboardData: unknown }
    event.clipboardData = { files: [] }

    w.find('textarea').element.dispatchEvent(event)

    expect(event.defaultPrevented).toBe(false)
    expect(chips(w)).toHaveLength(0)
    w.unmount()
  })

  it('hands the files back after a failed send', async () => {
    const w = render()
    const notes = file('notes.md')

    ;(w.vm as unknown as { setFiles: (files: File[]) => void }).setFiles([notes])
    await flush()

    expect(chips(w)[0].text()).toContain('notes.md')
    w.unmount()
  })

  it('frees the previews when it goes away', async () => {
    const w = render({ tier: 'eye' })
    await pick(w, file('chart.png', 'image/png'))

    w.unmount()

    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:chip')
  })
})

describe('Composer folded and open', () => {
  const bar = (w: ReturnType<typeof render>) => w.find('.composer-bar')
  const signature = (w: ReturnType<typeof render>) => w.find('button[aria-haspopup]')
  const hidden = (el: Element) => el.closest('[style*="display: none"]') !== null

  describe('on a phone', () => {
    beforeEach(phone)

    it('rests folded: the input and the send button, the model out of sight', () => {
      const w = render({ withheld: 3 })
      expect(bar(w).attributes('data-expanded')).toBeUndefined()
      expect(hidden(signature(w).element)).toBe(true)
      expect(hidden(w.find('.text-warning-ink').element)).toBe(true)
      expect(w.find('button[type="submit"]').exists()).toBe(true)
      w.unmount()
    })

    it('opens on focus and folds again once the focus leaves the form', async () => {
      const w = render({ withheld: 3 })
      await w.find('form').trigger('focusin')
      expect(bar(w).attributes('data-expanded')).toBeDefined()
      expect(hidden(signature(w).element)).toBe(false)
      expect(hidden(w.find('.text-warning-ink').element)).toBe(false)
      await w.find('form').trigger('focusout', { relatedTarget: null })
      expect(bar(w).attributes('data-expanded')).toBeUndefined()
      w.unmount()
    })

    it('stays open while the focus moves inside the form, to the model button for one', async () => {
      const w = render()
      await w.find('form').trigger('focusin')
      await w.find('form').trigger('focusout', { relatedTarget: signature(w).element })
      expect(bar(w).attributes('data-expanded')).toBeDefined()
      w.unmount()
    })

    it('stays open with text typed, then folds once it is sent', async () => {
      const w = render()
      await w.find('textarea').setValue('Hello')
      expect(bar(w).attributes('data-expanded')).toBeDefined()
      await w.find('form').trigger('submit')
      expect(bar(w).attributes('data-expanded')).toBeUndefined()
      w.unmount()
    })

    it('stays open with a file attached', async () => {
      const w = render()
      ;(w.vm as unknown as { setFiles: (f: File[]) => void }).setFiles([new File(['x'], 'a.txt', { type: 'text/plain' })])
      await flush()
      expect(bar(w).attributes('data-expanded')).toBeDefined()
      w.unmount()
    })

    it('opens when focus() is called on it', async () => {
      const w = render()
      ;(w.vm as unknown as { focus: () => void }).focus()
      await flush()
      expect(bar(w).attributes('data-expanded')).toBeDefined()
      w.unmount()
    })

    it('hands a tap on its padding to the input', async () => {
      const w = render()
      const spy = vi.spyOn(w.find('textarea').element as HTMLTextAreaElement, 'focus')
      await bar(w).trigger('click')
      expect(spy).toHaveBeenCalledOnce()
      await w.find('button[type="submit"]').trigger('click')
      expect(spy).toHaveBeenCalledOnce()
      w.unmount()
    })

    describe('a tap on a button while typing', () => {
      const touchend = (target: Element, over: Element | null = target) => {
        document.elementFromPoint = () => over
        const event = new Event('touchend', { bubbles: true, cancelable: true }) as Event & { changedTouches: unknown }
        event.changedTouches = [{ clientX: 1, clientY: 1 }]
        target.dispatchEvent(event)
        return event
      }

      it('is clicked from the touchend and swallowed, so iOS never blurs the textarea nor closes the keyboard', async () => {
        const w = render()
        const textarea = w.find('textarea')
        await textarea.setValue('hello')
        ;(textarea.element as HTMLTextAreaElement).focus()
        const send = w.find('button[type="submit"]').element as HTMLButtonElement
        const click = vi.spyOn(send, 'click')

        const event = touchend(send)

        expect(event.defaultPrevented).toBe(true)
        expect(click).toHaveBeenCalledOnce()
        await flush()
        expect(w.emitted('send')![0]).toEqual([{ message: 'hello', files: [] }])
        expect(document.activeElement).not.toBe(textarea.element)
        expect(bar(w).attributes('data-expanded')).toBeUndefined()
        w.unmount()
      })

      it('covers the paperclip and the stop button too', async () => {
        const w = render({ busy: true })
        ;(w.find('textarea').element as HTMLTextAreaElement).focus()
        for (const label of ['chat.composer.attach_files', 'chat.composer.stop']) {
          const button = w.find(`button[aria-label="${label}"], button[title="${label}"]`).element as HTMLButtonElement
          expect(touchend(button).defaultPrevented).toBe(true)
        }
        w.unmount()
      })

      it('leaves a tap alone once the finger slid off the button', async () => {
        const w = render()
        await w.find('textarea').setValue('hello')
        ;(w.find('textarea').element as HTMLTextAreaElement).focus()
        const send = w.find('button[type="submit"]').element as HTMLButtonElement

        expect(touchend(send, document.body).defaultPrevented).toBe(false)
        w.unmount()
      })

      it('leaves a tap alone when the textarea was not being typed in', async () => {
        const w = render()
        await w.find('textarea').setValue('hello')
        const send = w.find('button[type="submit"]').element as HTMLButtonElement

        expect(touchend(send).defaultPrevented).toBe(false)
        w.unmount()
      })

      it('leaves the model button to take the keyboard away, the sheet being its own', async () => {
        const w = render()
        ;(w.find('textarea').element as HTMLTextAreaElement).focus()
        const model = w.find('button[aria-haspopup="dialog"]').element as HTMLButtonElement
        const click = vi.spyOn(model, 'click')

        touchend(model)

        expect(click).toHaveBeenCalledOnce()
        w.unmount()
      })
    })
  })

  it('keeps the focus after a send on a pointer that is not coarse', async () => {
    const w = render()
    const textarea = w.find('textarea')
    await textarea.setValue('hello')
    ;(textarea.element as HTMLTextAreaElement).focus()
    await w.find('form').trigger('submit')
    expect(w.emitted('send')).toHaveLength(1)
    expect(document.activeElement).toBe(textarea.element)
    w.unmount()
  })

  it('stays open on a desktop, where there is no line to fold to', () => {
    const w = render()
    expect(bar(w).attributes('data-expanded')).toBeDefined()
    expect(hidden(signature(w).element)).toBe(false)
    w.unmount()
  })

  it('is always open when it is not collapsible', () => {
    phone()
    const w = render({ collapsible: false })
    expect(bar(w).attributes('data-expanded')).toBeDefined()
    w.unmount()
  })
})

describe('Composer dictation', () => {
  const recorder = { stop: vi.fn(), cancel: vi.fn() }

  function dictating(features: Record<string, unknown> = { dictation: true, dictation_max_seconds: 120, dictation_external: true }) {
    vi.stubGlobal('MediaRecorder', class {})
    vi.stubGlobal('navigator', { mediaDevices: { getUserMedia: vi.fn() } })
    const w = render()
    useAuthStore().session = { uploads, features } as never
    return w
  }
  const settle = async () => {
    for (let i = 0; i < 20; i++) await Promise.resolve()
    await flush()
  }

  beforeEach(() => {
    recorder.stop.mockReset().mockResolvedValue(new Blob(['sound']))
    recorder.cancel.mockReset()
    dictation.startRecording.mockReset().mockResolvedValue(recorder)
    dictation.transcribe.mockReset().mockResolvedValue('il fait beau')
  })
  afterEach(() => vi.unstubAllGlobals())

  it('has no microphone button on an instance that does not transcribe', async () => {
    const w = dictating({ dictation: false })
    await flush()

    expect(w.find('[data-dictate]').exists()).toBe(false)
  })

  it('says the recording leaves the instance, then puts what was said at the caret without sending', async () => {
    const w = dictating()
    await flush()
    const textarea = w.find('textarea')
    await textarea.setValue('Demain matin.')
    textarea.element.setSelectionRange(6, 6)

    await w.find('[data-dictate]').trigger('click')
    await settle()

    expect(w.find('[data-dictate]').attributes('aria-pressed')).toBe('true')
    expect(w.find('[data-dictation]').text()).toContain('chat.composer.dictation.external')

    await w.find('[data-dictate]').trigger('click')
    await settle()

    expect(textarea.element.value).toBe('Demain il fait beau matin.')
    expect(textarea.element.selectionStart).toBe(19)
    expect(w.find('[data-dictation]').exists()).toBe(false)
    expect(w.emitted('send')).toBeUndefined()
  })

  it('shows why a dictation failed where an upload says it', async () => {
    dictation.startRecording.mockRejectedValue({ reason: 'denied' })
    const w = dictating()
    await flush()

    await w.find('[data-dictate]').trigger('click')
    await settle()

    expect(w.find('[role="alert"]').text()).toBe('chat.composer.dictation.error.denied')
    expect(w.find('[data-dictation]').exists()).toBe(false)
  })

  it('throws the recording away on cancel', async () => {
    const w = dictating()
    await flush()
    await w.find('[data-dictate]').trigger('click')
    await settle()

    await w.find('[data-dictation] button').trigger('click')
    await settle()

    expect(recorder.cancel).toHaveBeenCalledOnce()
    expect(dictation.transcribe).not.toHaveBeenCalled()
    expect(w.find('textarea').element.value).toBe('')
  })
})
