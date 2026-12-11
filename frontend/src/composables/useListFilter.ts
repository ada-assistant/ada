import { computed, ref, type Ref } from 'vue'
import { normalize } from '@/lib/text'

/** Client-side search over a listing: case- and accent-insensitive "contains" on the given terms. */
export function useListFilter<T>(items: Ref<T[]>, terms: (item: T) => string) {
  const query = ref('')
  const filtered = computed(() => {
    const needle = normalize(query.value.trim())
    return needle === '' ? items.value : items.value.filter((item) => normalize(terms(item)).includes(needle))
  })
  return { query, filtered }
}
