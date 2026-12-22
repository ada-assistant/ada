import { asObject, parseJsonObject, toJson, type ConfigObject } from '@/stores/adminConfig'

// one reasoning level as its form edits it; `rest` carries the keys no field edits
export type ReasoningMode = { name: string; label: string; description: string; options: string; default: boolean; internal: boolean; rest: ConfigObject }

const FIELDS = ['label', 'description', 'options', 'default', 'internal']

export function toModes(reasoning: unknown): ReasoningMode[] {
  return Object.entries(asObject(reasoning)).map(([name, raw]) => {
    const mode = asObject(raw)
    return {
      name,
      label: String(mode.label ?? ''),
      description: String(mode.description ?? ''),
      options: toJson(mode.options),
      default: mode.default === true,
      internal: mode.internal === true,
      rest: Object.fromEntries(Object.entries(mode).filter(([key]) => !FIELDS.includes(key))),
    }
  })
}

// `invalid` and `duplicate` build the message of the Error a wrong level throws
export function toReasoning(modes: ReasoningMode[], invalid: (name: string) => string, duplicate: (name: string) => string): ConfigObject {
  const reasoning: ConfigObject = {}
  for (const mode of modes) {
    const name = mode.name.trim()
    if (name in reasoning) throw new Error(duplicate(name))
    reasoning[name] = {
      ...mode.rest,
      ...(mode.label.trim() !== '' ? { label: mode.label.trim() } : {}),
      ...(mode.description.trim() !== '' ? { description: mode.description.trim() } : {}),
      ...(mode.default ? { default: true } : {}),
      ...(mode.internal ? { internal: true } : {}),
      options: parseJsonObject(mode.options, invalid(name)),
    }
  }
  return reasoning
}
