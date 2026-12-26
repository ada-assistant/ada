import { StreamLanguage, type StreamParser } from '@codemirror/language'
import type { Extension } from '@codemirror/state'

type Load = () => Promise<Extension>

// each grammar is its own chunk, fetched when a file of that language is shown
const legacy =
  <M>(load: () => Promise<M>, pick: (module: M) => StreamParser<unknown>): Load =>
  async () =>
    StreamLanguage.define(pick(await load()))

const javascript =
  (options: { jsx?: boolean; typescript?: boolean } = {}): Load =>
  async () =>
    (await import('@codemirror/lang-javascript')).javascript(options)

const shell = legacy(() => import('@codemirror/legacy-modes/mode/shell'), (m) => m.shell)
const clike = () => import('@codemirror/legacy-modes/mode/clike')
const c = legacy(clike, (m) => m.c)
const yaml = legacy(() => import('@codemirror/legacy-modes/mode/yaml'), (m) => m.yaml)
const css: Load = async () => (await import('@codemirror/lang-css')).css()
const html: Load = async () => (await import('@codemirror/lang-html')).html()
const xml: Load = async () => (await import('@codemirror/lang-xml')).xml()

const LANGUAGES: Record<string, Load> = {
  sh: shell,
  bash: shell,
  zsh: shell,
  ps1: legacy(() => import('@codemirror/legacy-modes/mode/powershell'), (m) => m.powerShell),
  py: legacy(() => import('@codemirror/legacy-modes/mode/python'), (m) => m.python),
  rb: legacy(() => import('@codemirror/legacy-modes/mode/ruby'), (m) => m.ruby),
  go: legacy(() => import('@codemirror/legacy-modes/mode/go'), (m) => m.go),
  rs: legacy(() => import('@codemirror/legacy-modes/mode/rust'), (m) => m.rust),
  swift: legacy(() => import('@codemirror/legacy-modes/mode/swift'), (m) => m.swift),
  c,
  h: c,
  cpp: legacy(clike, (m) => m.cpp),
  cs: legacy(clike, (m) => m.csharp),
  java: legacy(clike, (m) => m.java),
  kt: legacy(clike, (m) => m.kotlin),
  sql: legacy(() => import('@codemirror/legacy-modes/mode/sql'), (m) => m.standardSQL),
  yaml,
  yml: yaml,
  toml: legacy(() => import('@codemirror/legacy-modes/mode/toml'), (m) => m.toml),
  ini: legacy(() => import('@codemirror/legacy-modes/mode/properties'), (m) => m.properties),
  js: javascript(),
  jsx: javascript({ jsx: true }),
  ts: javascript({ typescript: true }),
  tsx: javascript({ jsx: true, typescript: true }),
  json: javascript(),
  php: async () => (await import('@codemirror/lang-php')).php(),
  css,
  scss: css,
  html,
  vue: html,
  xml,
  svg: xml,
}

/** The highlighting of a file by its extension; a language nothing here knows stays plain text. */
export async function codeLanguage(filename: string): Promise<Extension> {
  const dot = filename.lastIndexOf('.')
  const extension = dot < 0 ? '' : filename.slice(dot + 1).toLowerCase()
  return Object.hasOwn(LANGUAGES, extension) ? LANGUAGES[extension]() : []
}
