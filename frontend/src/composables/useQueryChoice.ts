import { computed, type WritableComputedRef } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { keepScroll } from '@/lib/pageScroll'

/** A listing's view (tab, filter, sort) kept in the query string so a way back restores it; the first choice is the default and stays out of the URL. */
export function useQueryChoice<T extends string>(key: string, choices: readonly [T, ...T[]]): WritableComputedRef<T> {
  const route = useRoute()
  const router = useRouter()
  return computed({
    get: () => choices.find((choice) => choice === route.query[key]) ?? choices[0],
    set: (value) => {
      const query = { ...route.query }
      if (value === choices[0]) delete query[key]
      else query[key] = value
      keepScroll()
      void router.replace({ query })
    },
  })
}
