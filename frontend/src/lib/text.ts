/** Lowercased, accent-stripped: "Éléphant" matches "ele". */
export function normalize(value: string): string {
  return value.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase()
}
