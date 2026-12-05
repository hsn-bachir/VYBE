import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router-dom'
import { Button } from '../../../components/ui/Button'
import { VybeLoader } from '../../../components/branding/VybeLoader'
import { useAuth } from '../../auth/hooks/useAuth'
import { useMovieDetails, validMovieId } from '../../movies/hooks/useMovies'
import { discussionError } from '../api/discussionsApi'
import { ConnectionStatus } from '../components/ConnectionStatus'
import { MessageComposer } from '../components/MessageComposer'
import { MessageList } from '../components/MessageList'
import { useDiscussionRoom } from '../hooks/useDiscussionRoom'
import '../discussion.css'

export default function DiscussionRoomPage() {
  const { tmdbId = '' } = useParams()
  const numericId = Number(tmdbId)
  const auth = useAuth()
  const movie = useMovieDetails(tmdbId)
  const navigate = useNavigate()
  const [draft, setDraft] = useState('')
  const [online, setOnline] = useState(() => typeof navigator === 'undefined' || navigator.onLine)
  const owner = useMemo(() => auth.data ? { id: auth.data.id, username: auth.data.username, avatar_url: auth.data.avatar_url } : null, [auth.data])
  const clearDraft = useCallback(() => setDraft(''), [])

  useEffect(() => {
    const connected = () => setOnline(true)
    const disconnected = () => setOnline(false)
    window.addEventListener('online', connected)
    window.addEventListener('offline', disconnected)
    return () => { window.removeEventListener('online', connected); window.removeEventListener('offline', disconnected) }
  }, [])

  if (!validMovieId(tmdbId) || !owner) return <div className="discussion-page"><h1>Discussion unavailable</h1><Link to="/discover">Back to discovery</Link></div>
  return <DiscussionRoomContent tmdbId={numericId} title={movie.data?.data.title ?? 'Movie discussion'} owner={owner} draft={draft}
    setDraft={setDraft} online={online} onLeave={() => navigate(`/movies/${numericId}`)} onAccessLost={clearDraft} />
}

function DiscussionRoomContent({ tmdbId, title, owner, draft, setDraft, online, onLeave, onAccessLost }: {
  tmdbId: number
  title: string
  owner: { id: number; username: string; avatar_url: string | null }
  draft: string
  setDraft: (value: string) => void
  online: boolean
  onLeave: () => void
  onAccessLost: () => void
}) {
  const discussion = useDiscussionRoom(tmdbId, owner, onAccessLost)
  const sending = useRef(false)
  const roomError = discussion.roomQuery.error ? discussionError(discussion.roomQuery.error) : null
  const sendError = discussion.send.error ? discussionError(discussion.send.error) : null
  const membership = discussion.room?.membership
  const unavailableReason = discussion.accessLost
    ?? (!membership ? 'Moderators can observe this room, but an ordinary membership is required to send.'
      : membership.status === 'muted' ? 'You are muted in this room. Reading remains available.'
        : discussion.room?.status === 'closed' ? 'This room is closed. Its history remains available.'
          : !online ? 'You are offline. Your draft will remain here until you reconnect.' : undefined)
  const canSend = !!membership?.can_send && discussion.room?.status === 'open' && online && !discussion.accessLost

  if (discussion.roomQuery.isPending) return <VybeLoader label="Opening the discussion…" />
  if (discussion.accessLost) return <section className="discussion-page discussion-state" role="alert"><p className="eyebrow">Live community</p><h1>Discussion access changed</h1><p>{discussion.accessLost}</p><Link className="text-link" to={`/movies/${tmdbId}`}>Return to {title}</Link></section>
  if (roomError || !discussion.room) return <section className="discussion-page discussion-state" role="alert"><p className="eyebrow">Live community</p><h1>Discussion unavailable</h1><p>{roomError?.message ?? 'This room could not be opened.'}</p><div><Button onClick={() => void discussion.roomQuery.refetch()}>Try again</Button> <Link className="text-link" to={`/movies/${tmdbId}`}>Back to {title}</Link></div></section>

  const submit = (retry = false) => {
    const existing = retry ? discussion.failedAttempt : null
    const body = existing?.body ?? draft.trim()
    const nonce = existing?.nonce ?? crypto.randomUUID()
    if (!body || !canSend || discussion.send.isPending || sending.current) return
    sending.current = true
    if (!retry) {
      if (discussion.send.isError) discussion.clearFailedAttempt()
      setDraft('')
    }
    void discussion.send.mutateAsync({ body, nonce })
      .catch(() => undefined)
      .finally(() => { sending.current = false })
  }

  return <article className="discussion-page">
    <header className="discussion-hero"><div><Link className="cinematic-back text-link" to={`/movies/${tmdbId}`}>← Back to {title}</Link><p className="eyebrow">Live community</p><h1>{title}</h1><p>Talk about the movie in real time. Messages are persisted by VYBE so reconnecting viewers can catch up.</p></div>
      <div className="discussion-hero-actions"><ConnectionStatus state={online ? discussion.connection : 'offline'} members={discussion.presence} />
        {membership && <Button className="compact ghost" disabled={discussion.leave.isPending} onClick={() => discussion.leave.mutate(undefined, { onSuccess: onLeave })}>{discussion.leave.isPending ? 'Leaving…' : 'Leave room'}</Button>}</div>
    </header>
    <div className="discussion-retry">{discussion.connection !== 'live' && <p>REST history remains the source of truth while live updates are delayed.</p>}<Button className="compact ghost" onClick={() => void discussion.retryRealtime()}>Check for saved messages</Button></div>
    {discussion.history.isPending ? <div className="discussion-history-loading" role="status">Loading saved messages…</div>
      : discussion.history.isError ? <div className="discussion-state" role="alert"><p>{discussionError(discussion.history.error).message}</p><Button onClick={() => void discussion.history.refetch()}>Retry history</Button></div>
        : <MessageList messages={discussion.messages} liveMessage={discussion.liveMessage} loadingOlder={discussion.history.isFetchingNextPage} canLoadOlder={!!discussion.history.hasNextPage} onLoadOlder={() => void discussion.history.fetchNextPage()} />}
    <MessageComposer draft={draft} onDraft={setDraft}
      onSend={() => submit(false)} onRetry={() => submit(true)} sending={discussion.send.isPending} canSend={canSend}
      failed={!!discussion.failedAttempt && discussion.send.isError} unavailableReason={unavailableReason} />
    {sendError && <p className="discussion-send-error" role="alert">{sendError.message}</p>}
    {discussion.leave.isError && <p className="discussion-send-error" role="alert">{discussionError(discussion.leave.error).message}</p>}
    <p className="discussion-privacy">Presence is temporary and approximate. VYBE does not store your online status. REST—not the WebSocket—is the authoritative message path.</p>
  </article>
}
