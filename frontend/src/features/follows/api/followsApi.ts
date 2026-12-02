import axios from 'axios'
import { api } from '../../../lib/api/client'
import { publicProfileId } from '../../profile/api/publicProfileApi'
import { publicPage, publicPerPage } from '../../collections/api/publicCollectionsApi'
import type { FollowCounts, FollowDirection, FollowPage, FollowRelationship, PeoplePage } from '../types/follow.types'

const validId = (id: number) => publicProfileId(String(id)) === id
export const normalizePeopleQuery = (query: string) => query.trim().toLowerCase()
export const validPeopleQuery = (query: string | null) => query === null || /^[a-z0-9_]{2,30}$/.test(query)
export function peopleFailure(error: unknown) {
  const status = axios.isAxiosError(error) ? error.response?.status : undefined
  if (status === 429) return followFailure(error)
  if (status === 401 || status === 403) return { ...followFailure(error), title: 'People access changed' }
  if (status === 422) return { title: 'Invalid people search', message: 'Check the username prefix and page number.', retry: false }
  if (status === 404) return { title: 'People discovery unavailable', message: 'People discovery is not available right now.', retry: false }
  return { title: 'People couldn’t load', message: 'Please try again when your connection is ready.', retry: true }
}
export async function readPeople(query: string | null, page: number, signal?: AbortSignal): Promise<PeoplePage> {
  if (!validPeopleQuery(query) || publicPage(String(page)) !== page) throw new Error('Invalid people search.')
  const payload = (await api.get<PeoplePage>('/api/v1/me/people', { params: { ...(query === null ? {} : { q: query }), page, per_page: 20 }, signal })).data
  if (!payload || !Array.isArray(payload.data) || payload.data.length > 20 || payload.meta?.page !== page || payload.meta.per_page !== 20 || ![payload.meta.total_pages, payload.meta.total_results].every(value => Number.isSafeInteger(value) && value >= 0)) throw new Error('People discovery is unavailable.')
  return { data: payload.data.map(item => {
    const member = item?.member
    if (!member || !validId(member.id) || typeof member.username !== 'string' || !(member.avatar_url === null || typeof member.avatar_url === 'string')) throw new Error('People discovery is unavailable.')
    return { member: { id: member.id, username: member.username, avatar_url: member.avatar_url }, relationship: relationship(item.relationship, member.id) }
  }), meta: { page, per_page: 20, total_pages: payload.meta.total_pages, total_results: payload.meta.total_results } }
}
function target(id: number) { if (!validId(id)) throw new Error('Invalid member link.') }
function relationship(data: FollowRelationship, id: number): FollowRelationship {
  if (!data || data.target_id !== id || [data.is_following, data.can_follow, data.can_unfollow].some(value => typeof value !== 'boolean')) throw new Error('Relationship unavailable.')
  return { target_id: data.target_id, is_following: data.is_following, can_follow: data.can_follow, can_unfollow: data.can_unfollow }
}
export async function readFollowCounts(id: number, signal?: AbortSignal): Promise<FollowCounts> {
  target(id)
  const { data } = (await api.get<{ data: FollowCounts }>(`/api/v1/users/${id}/follow-counts`, { signal })).data
  if (!data || ![data.followers_count, data.following_count].every(value => Number.isSafeInteger(value) && value >= 0)) throw new Error('Follow counts unavailable.')
  return { followers_count: data.followers_count, following_count: data.following_count }
}
export async function readFollowPage(id: number, direction: FollowDirection, page: number, perPage: number, signal?: AbortSignal): Promise<FollowPage> {
  target(id)
  if (!['followers', 'following'].includes(direction) || publicPage(String(page)) !== page || publicPerPage(String(perPage)) !== perPage) throw new Error('Invalid relationship page.')
  const payload = (await api.get<FollowPage>(`/api/v1/users/${id}/${direction}`, { params: { page, per_page: perPage }, signal })).data
  if (!payload || !Array.isArray(payload.data) || payload.meta?.page !== page || payload.meta.per_page !== perPage
    || ![payload.meta.total_pages, payload.meta.total_results].every(value => Number.isSafeInteger(value) && value >= 0)) throw new Error('Relationship list unavailable.')
  return { data: payload.data.map(member => {
    if (!member || !validId(member.id) || typeof member.username !== 'string' || !(member.avatar_url === null || typeof member.avatar_url === 'string')) throw new Error('Member unavailable.')
    return { id: member.id, username: member.username, avatar_url: member.avatar_url }
  }), meta: { page, per_page: perPage, total_pages: payload.meta.total_pages, total_results: payload.meta.total_results } }
}
export async function readFollowRelationship(id: number, signal?: AbortSignal): Promise<FollowRelationship> {
  target(id)
  return relationship((await api.get<{ data: FollowRelationship }>(`/api/v1/me/following/${id}`, { signal })).data.data, id)
}
export async function changeFollow(id: number, follow: boolean, isCurrent: () => boolean): Promise<FollowRelationship | null> {
  target(id)
  if (!isCurrent()) throw new Error('The signed-in account changed.')
  await api.get('/sanctum/csrf-cookie')
  if (!isCurrent()) throw new Error('The signed-in account changed.')
  if (follow) return relationship((await api.put<{ data: FollowRelationship }>(`/api/v1/me/following/${id}`)).data.data, id)
  await api.delete(`/api/v1/me/following/${id}`)
  return null
}
export function followFailure(error: unknown) {
  const status = axios.isAxiosError(error) ? error.response?.status : undefined
  if (status === 404) return { title: 'Member unavailable', message: 'This member’s relationships are not available to view.', retry: false }
  if (status === 422) return { title: 'Invalid relationship link', message: 'Check the member link and page number.', retry: false }
  if (status === 429) return { title: 'A moment between scenes', message: 'Too many requests. Please wait a minute before trying again.', retry: false }
  if (status === 401 || status === 403) return { title: 'Relationship access changed', message: 'Your session or account permissions changed. Sign in or refresh your session before trying again.', retry: false }
  return { title: 'Relationships couldn’t load', message: 'Please try again when your connection is ready.', retry: true }
}
