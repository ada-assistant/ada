import { Language, LanguageSupport } from '@codemirror/language'
import { describe, expect, it } from 'vitest'
import { codeLanguage } from './codeLanguage'

describe('codeLanguage', () => {
  it('highlights by the extension, whatever its case', async () => {
    expect(await codeLanguage('backup.sh')).toBeInstanceOf(Language)
    expect(await codeLanguage('Main.PY')).toBeInstanceOf(Language)
    expect(await codeLanguage('app.ts')).toBeInstanceOf(LanguageSupport)
  })

  it('loads every grammar it declares', async () => {
    const extensions = 'sh bash zsh ps1 py rb go rs swift c h cpp cs java kt sql yaml yml toml ini js jsx ts tsx json php css scss html vue xml svg'
    for (const extension of extensions.split(' ')) expect(await codeLanguage(`file.${extension}`), extension).not.toEqual([])
  })

  it('leaves what it does not know as plain text', async () => {
    expect(await codeLanguage('notes.txt')).toEqual([])
    expect(await codeLanguage('sh')).toEqual([])
    expect(await codeLanguage('a.constructor')).toEqual([])
  })
})
