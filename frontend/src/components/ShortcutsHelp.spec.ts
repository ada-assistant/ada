import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { defineComponent, h, nextTick } from 'vue'
import { useShortcut } from '@/composables/useShortcuts'
import ShortcutsHelp from './ShortcutsHelp.vue'

describe('ShortcutsHelp', () => {
  it('lists what the registry holds, in the order it was declared', async () => {
    HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
      this.setAttribute('open', '')
    }
    const Host = defineComponent({
      setup() {
        useShortcut({ id: 'new', keys: 'mod+shift+o', run: () => undefined })
        useShortcut({ id: 'focus', keys: ['/', 'shift+escape'], run: () => undefined })
        useShortcut({ id: 'secret', keys: 'mod+j', hidden: true, run: () => undefined })
        return () => h(ShortcutsHelp, { open: true })
      },
    })

    const w = mount(Host, { global: { stubs: { Icon: true } }, attachTo: document.body })
    await nextTick()
    const rows = w.findAll('dl > div')

    expect(rows.map((row) => row.find('dt').text())).toEqual(['shortcuts.new', 'shortcuts.focus'])
    expect(rows[0].findAll('kbd').map((k) => k.text())).toEqual(['⌘ / Ctrl', '⇧', 'O'])
    expect(rows[1].findAll('kbd').map((k) => k.text())).toEqual(['/', '⇧', 'Esc'])
    w.unmount()
  })
})
