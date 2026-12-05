import type { QueryClient } from '@tanstack/react-query'
import type { ActivityKind } from '../types/activity.types'

export const activityKeys = {
  everyone: (cursor: string | null, kind: ActivityKind | null) => ['community-activity', kind, cursor, 20] as const,
  public: (subject: number, cursor: string | null, kind: ActivityKind | null = null) => ['public-activity', subject, kind, cursor, 20] as const,
  following: (owner: number, cursor: string | null, kind: ActivityKind | null = null) => ['me', owner, 'activity', kind, cursor, 20] as const,
  privacy: (owner: number) => ['me', owner, 'activity-privacy'] as const,
  write: (owner: number) => ['me', owner, 'activity-privacy-write'] as const,
}
export async function refreshActivity(client: QueryClient, current: () => boolean, actor?: number) {
  if (!current()) return false
  const filter = { predicate: ({ queryKey: k }: { queryKey: readonly unknown[] }) => k[0] === 'community-activity' || k[0] === 'public-activity' && (actor === undefined || k[1] === actor) || k[0] === 'me' && k[2] === 'activity' }
  await client.cancelQueries(filter)
  if (!current()) return false
  client.removeQueries({ ...filter, type: 'inactive' })
  void client.resetQueries({ ...filter, type: 'active' })
  return current()
}
