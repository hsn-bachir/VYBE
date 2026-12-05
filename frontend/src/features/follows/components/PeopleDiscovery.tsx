import { useId, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { Link, useLocation, useSearchParams } from 'react-router-dom'
import { Avatar } from '../../../components/ui/Avatar'
import { Button } from '../../../components/ui/Button'
import { MoviePagination } from '../../movies/components/MoviePagination'
import { MovieState } from '../../movies/components/MovieState'
import { publicPage } from '../../collections/api/publicCollectionsApi'
import { useLibraryAccessError } from '../../library/hooks/useLibrary'
import { peopleSearchParams } from '../../activity/hooks/activityNavigation'
import { peopleFailure, normalizePeopleQuery, validPeopleQuery } from '../api/followsApi'
import { peopleOptions } from '../hooks/peopleCache'
import { FollowButton } from './FollowButton'
import '../follows.css'

export function PeopleDiscovery({ viewer }: { viewer: number }) {
  const [params, setParams] = useSearchParams()
  const location = useLocation()
  const raw = params.get('q'), query = raw === null ? null : normalizePeopleQuery(raw)
  const page = publicPage(params.get('people_page'))
  const [state, setState] = useState({ source: query, draft: query ?? '' })
  const [feedback, setFeedback] = useState('')
  const [error, setError] = useState('')
  if (state.source !== query) { setState({ source: query, draft: query ?? '' }); setError(''); setFeedback('') }
  const result = useQuery({ ...peopleOptions(viewer, query, page ?? 1), enabled: page !== null && validPeopleQuery(query) && viewer > 0 })
  useLibraryAccessError(result.error, viewer)
  const id = useId()
  const submit = (draft: string) => {
    const next = peopleSearchParams(params, draft)
    if (!next) { setError('Use 2–30 letters, numbers or underscores.'); return }
    setError(''); setFeedback(''); setParams(next)
    if (page === 1 && query === next.get('q')) void result.refetch()
  }
  const failure = result.isError ? peopleFailure(result.error) : null
  const first = new URLSearchParams(params); first.delete('people_page')
  return <section className="people-discovery" aria-labelledby="people-heading">
    <div className="section-heading"><div><h2 id="people-heading">Discover People<span className="accent-period">.</span></h2><p className="text-muted">Find other VYBE members by username. Members choose which activity they share.</p></div></div>
    <form className="people-search" role="search" onSubmit={event => { event.preventDefault(); submit(state.draft) }}>
      <label htmlFor={id}>Username starts with</label>
      <div className="people-search-controls"><input id={id} type="search" name="q" maxLength={30} autoComplete="off" value={state.draft} aria-describedby={`${id}-hint`} onChange={event => { setState({ source: query, draft: event.target.value }); setError('') }} />
        <Button type="submit" className="primary">Search</Button><Button type="button" onClick={() => { setState({ source: null, draft: '' }); submit('') }}>Clear search</Button></div>
      <p id={`${id}-hint`} className="text-muted">{normalizePeopleQuery(state.draft).length === 1 ? 'Enter at least two characters to search.' : 'Search by prefix using 2–30 letters, numbers or underscores.'}</p>
      {error && <p role="alert">{error}</p>}
    </form>
    <p className="follow-feedback" role="status">{feedback}</p>
    {!validPeopleQuery(query) || page === null ? <MovieState title="Invalid people search"><Link to={`/community/people?${peopleSearchParams(params, '')}`}>Clear search and open the first page</Link></MovieState>
      : failure ? <MovieState title={failure.title} retry={failure.retry ? () => void result.refetch() : undefined}>{failure.message}</MovieState>
        : result.isPending || result.isFetching ? <p role="status">Finding VYBE members…</p>
          : result.data && <>
            {result.data.data.length ? <ul className="follow-members">{result.data.data.map(({ member, relationship }) => <li className="people-member" key={member.id}>
              <Link className="follow-member" to={`/users/${member.id}`} state={{ publicProfileFrom: location.pathname + location.search }} aria-label={`View @${member.username}’s public profile`}><Avatar username={member.username} url={member.avatar_url} /><span>@{member.username}</span></Link>
              <FollowButton viewer={viewer} id={member.id} username={member.username} relationship={relationship} onConfirmed={follow => setFeedback(`${follow ? 'Following' : 'Unfollowed'} @${member.username}.`)} />
            </li>)}</ul> : <MovieState compact title={page > 1 ? 'No members on this page.' : query === null ? 'No other public members yet.' : 'No matching members.'}>Try another username prefix or clear your search.</MovieState>}
            <MoviePagination page={page} totalPages={Math.min(10000, result.data.meta.total_pages)} preserveState pageParam="people_page" label="People pages" />
          </>}
    {page !== null && page > 1 && <Link className="text-link" to={`${location.pathname}?${first}`} state={location.state}>First people page</Link>}
  </section>
}
