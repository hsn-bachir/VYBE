import type { QueryClient } from '@tanstack/react-query'

export const publicReviewKeys = {
  author: (id: number) => ['public-profile-reviews', id] as const,
  page: (id: number, page: number) => ['public-profile-reviews', id, page] as const,
}
// Subject omitted only for moderation, whose response does not include the author.
// Cancel before resetting active observers so late responses cannot restore revoked content.
export async function refreshPublicReviews(client: QueryClient, current: () => boolean, subject?: number) {
  const filter = { queryKey: subject === undefined ? ['public-profile-reviews'] : publicReviewKeys.author(subject) }
  await client.cancelQueries(filter)
  if (!current()) return false
  client.removeQueries({ ...filter, type: 'inactive' })
  void client.resetQueries({ ...filter, type: 'active' })
  return true
}
