import { createTailwindMerge, getDefaultConfig } from 'tailwind-merge'

type ClassValue = string | false | null | undefined

// the named sizes of app.css's @theme: unknown to tailwind-merge, `text-meta` would read as a colour and lose to `text-ink`.
// createTailwindMerge and not extendTailwindMerge, whose config merger costs bytes the entry bundle does not have
const merge = createTailwindMerge(() => {
  const config = getDefaultConfig()
  return { ...config, theme: { ...config.theme, text: [...config.theme.text, '3xs', '2xs', 'caption', 'meta', 'body-sm', 'ui', 'body', 'title'] } }
})

export function cn(...values: ClassValue[]): string {
  return merge(values.filter(Boolean) as string[])
}
