import { queryOptions } from '@tanstack/react-query'
import { publicProfileReviews } from '../api/publicProfileReviewsApi'
import { publicReviewKeys } from './publicProfileReviewCache'
import { publicPage } from '../../collections/api/publicCollectionsApi'
import { publicProfileId } from '../../profile/api/publicProfileApi'

export const publicProfileReviewsOptions = (id: number, page: number) => queryOptions({
  queryKey: publicReviewKeys.page(id, page), queryFn: ({ signal }) => publicProfileReviews(id, page, signal),
  enabled: publicProfileId(String(id)) === id && publicPage(String(page)) === page,
  staleTime: 0, gcTime: 0, retry: false, retryOnMount: false, refetchOnMount: 'always', refetchOnWindowFocus: true, refetchOnReconnect: false,
})
