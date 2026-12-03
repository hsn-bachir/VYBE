import { normalizePeopleQuery, validPeopleQuery } from '../../follows/api/followsApi'
import type { ActivityKind } from '../types/activity.types'

export function activityView(params: URLSearchParams): 'following' | 'people' | null {
  if ([...params.keys()].some(key => !['view', 'q', 'people_page', 'kind', 'cursor'].includes(key) || params.getAll(key).length !== 1)) return null
  const view = params.get('view')
  return view === null || view === 'following' ? 'following' : view === 'people' ? 'people' : null
}
export function activityViewParams(params: URLSearchParams, view: 'following' | 'people') {
  const next = new URLSearchParams(params)
  if (view === 'following') next.delete('view'); else next.set('view', 'people')
  return next
}
export function activityFilterParams(params: URLSearchParams, kind: ActivityKind | null) {
  const next = new URLSearchParams(params); next.delete('cursor')
  if (kind === null) next.delete('kind'); else next.set('kind', kind)
  return next
}
export function peopleSearchParams(params: URLSearchParams, draft: string): URLSearchParams | null {
  const query = normalizePeopleQuery(draft)
  if (query !== '' && !validPeopleQuery(query)) return null
  const next = activityViewParams(params, 'people'); next.delete('people_page')
  if (query === '') next.delete('q'); else next.set('q', query)
  return next
}
