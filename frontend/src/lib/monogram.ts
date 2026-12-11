/** Two initials of a label: first and last word, or the first two letters of a single word. */
export function monogram(label: string | null | undefined): string {
  const text = (label ?? '').trim()
  if (text === '') return '?'
  const words = text.split(/[\s\-_]+/u).filter(Boolean)
  const initials = words.length >= 2 ? `${[...words[0]][0]}${[...words[words.length - 1]][0]}` : [...text].slice(0, 2).join('')
  return initials.toUpperCase()
}
