import { useRouter } from 'vue-router'
import { ApiError } from '@/api/client'

/**
 * For an action that needs a recent sign-in: tells whether `error` is the API asking for one, and
 * if so sends the user through the login form, to come back to `redirect`.
 */
export function useReauth(redirect: string): (error: unknown) => Promise<boolean> {
  const router = useRouter()

  return async (error) => {
    if (!(error instanceof ApiError && error.status === 403 && error.code === 'reauth_required')) return false
    await router.push({ name: 'login', query: { reauth: '1', redirect } })
    return true
  }
}
