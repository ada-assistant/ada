export function initials(user: { first_name?: string | null; last_name?: string | null; email?: string | null } | null | undefined): string {
  const letters = `${user?.first_name?.[0] ?? ''}${user?.last_name?.[0] ?? user?.email?.[0] ?? ''}`.toUpperCase()
  return letters || '?'
}
