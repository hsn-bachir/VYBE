import type { User } from '../types/auth.types'
import type { Access } from '../hooks/useAccess'

export function canEnterAdmin(access: Access): boolean {
  return ['admin', 'moderator'].includes(access.role) && ['active', 'restricted'].includes(access.account_status)
}

export function accessDestination(user: User | null, protectedRoute: boolean): string | null {
  if (!user) return protectedRoute ? '/login' : null
  return user.email_verified_at ? null : '/verify-email'
}
export function postAuthPath(value: unknown): string {
  if (typeof value !== 'string' || !/^\/(?!\/)[^\r\n\\]*$/.test(value)) return '/'
  const target = new URL(value, 'https://vybe.invalid')
  if (target.pathname.startsWith('//') || /^\/(?:login|register|auth\/social\/username)(?:\/|$)/.test(target.pathname)) return '/'
  return target.pathname + target.search + target.hash
}
