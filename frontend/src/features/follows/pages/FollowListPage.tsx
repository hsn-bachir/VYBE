import { useQuery } from '@tanstack/react-query'
import { Link, useLocation, useParams, useSearchParams } from 'react-router-dom'
import { Avatar } from '../../../components/ui/Avatar'
import { MoviePagination } from '../../movies/components/MoviePagination'
import { MovieState } from '../../movies/components/MovieState'
import { publicProfileId } from '../../profile/api/publicProfileApi'
import { publicProfileOptions } from '../../profile/hooks/usePublicProfile'
import { publicPage, publicPerPage } from '../../collections/api/publicCollectionsApi'
import { followFailure } from '../api/followsApi'
import { followListOptions } from '../hooks/useFollows'
import type { FollowDirection } from '../types/follow.types'
import '../follows.css'

function Members({ id, direction, page, perPage }: { id: number; direction: FollowDirection; page: number; perPage: number }) {
  const result = useQuery(followListOptions(id, direction, page, perPage))
  if (result.isError) {
    const failure = followFailure(result.error)
    return <MovieState title={failure.title} retry={failure.retry ? () => void result.refetch() : undefined}>{failure.message}</MovieState>
  }
  if (result.isPending) return <ul className="follow-members" aria-label="Loading members">{[1, 2, 3, 4, 5].map(i => <li className="follow-member follow-member-loading" key={i} aria-hidden="true"><span className="user-avatar skeleton" /><span className="skeleton" /></li>)}</ul>
  return <><p className="text-muted" role="status">{result.data.meta.total_results} {direction}</p>
    {result.data.data.length ? <ul className="follow-members">{result.data.data.map(member => <li key={member.id}><Link className="follow-member" to={`/users/${member.id}`} aria-label={`View @${member.username}’s public profile`}><Avatar username={member.username} url={member.avatar_url} /><span>@{member.username}</span></Link></li>)}</ul>
      : <MovieState title={page > 1 ? 'No members on this page.' : direction === 'followers' ? 'No followers yet.' : 'Not following anyone yet.'}>{page > 1 ? <Link to={`/users/${id}/${direction}`}>Go to the first page</Link> : 'Eligible public members will appear here.'}</MovieState>}
    <MoviePagination page={page} totalPages={Math.min(result.data.meta.total_pages, 10000)} preserveState />
  </>
}
function PublicMembers({ id, direction, page, perPage }: { id: number; direction: FollowDirection; page: number; perPage: number }) {
  const identity = useQuery(publicProfileOptions(id))
  if (identity.isError) {
    const failure = followFailure(identity.error)
    return <MovieState title={failure.title} retry={failure.retry ? () => void identity.refetch() : undefined}>{failure.message}</MovieState>
  }
  if (identity.isPending) return <p role="status">Loading member…</p>
  return <><header className="follow-list-heading"><p className="eyebrow">VYBE community</p><h1 tabIndex={-1}>{direction === 'followers' ? 'Followers' : 'Following'} <span className="text-muted">@{identity.data.username}</span></h1><p className="follow-disclosure">Followers and following are publicly visible.</p></header><Members id={id} direction={direction} page={page} perPage={perPage} /></>
}
export default function FollowListPage() {
  const { id: raw } = useParams()
  const location = useLocation()
  const [params] = useSearchParams()
  const id = publicProfileId(raw), page = publicPage(params.get('page')), perPage = publicPerPage(params.get('per_page'))
  const direction: FollowDirection = location.pathname.endsWith('/followers') ? 'followers' : 'following'
  const valid = id !== null && page !== null && perPage !== null && [...params.keys()].every(key => ['page', 'per_page'].includes(key))
    && params.getAll('page').length <= 1 && params.getAll('per_page').length <= 1
  return <section className="follow-list-page">
    {id !== null && <Link className="follow-back text-link" to={`/users/${id}`} state={location.state}>← Back to profile</Link>}
    {!valid ? <MovieState title="Invalid relationship link">Check the member ID and page number.</MovieState> : <PublicMembers key={`${id}:${direction}`} id={id} direction={direction} page={page} perPage={perPage} />}
  </section>
}
