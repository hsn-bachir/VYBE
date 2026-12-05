import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { MemoryRouter } from 'react-router-dom'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '../../../lib/api/client'
import {
  discussionHistory,
  joinDiscussionRoom,
  leaveDiscussionRoom,
  sendDiscussionMessage,
} from '../api/discussionsApi'
import { DiscussionEntry } from '../components/DiscussionEntry'
import { MessageComposer } from '../components/MessageComposer'
import { MessageList } from '../components/MessageList'
import { connectionState } from '../lib/discussionEcho'
import {
  hideDiscussionMessage,
  markOptimisticFailed,
  mergeDiscussionMessages,
  optimisticMessage,
  removeOptimistic,
  upsertOptimistic,
} from '../lib/messageState'
import type { DiscussionAuthor, DiscussionMessage } from '../types/discussion.types'

const author: DiscussionAuthor = { id: 7, username: 'viewer', avatar_url: null }
const message = (id: number, nonce = `00000000-0000-4000-8000-${String(id).padStart(12, '0')}`): DiscussionMessage => ({
  id,
  room_id: 2,
  visibility: 'visible',
  body: `Message ${id}`,
  client_nonce: nonce,
  author,
  created_at: `2026-12-01T10:00:${String(id).padStart(2, '0')}Z`,
})
const client = () => new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: Infinity } } })
const render = (node: React.ReactNode, cache = client()) => renderToStaticMarkup(
  <QueryClientProvider client={cache}><MemoryRouter>{node}</MemoryRouter></QueryClientProvider>,
)

beforeEach(() => vi.restoreAllMocks())

describe('discussion REST boundary', () => {
  it('uses Core only, obtains CSRF for writes and preserves the client nonce', async () => {
    const room = { data: { id: 2 } }
    const response = { data: message(4), meta: { idempotent_replay: false } }
    const get = vi.spyOn(api, 'get').mockResolvedValue({ data: {} })
    const post = vi.spyOn(api, 'post').mockResolvedValueOnce({ data: room }).mockResolvedValueOnce({ data: response })
    const nonce = message(4).client_nonce!

    await joinDiscussionRoom(27205)
    await sendDiscussionMessage(2, 'A message', nonce)

    expect(get).toHaveBeenCalledTimes(2)
    expect(get).toHaveBeenNthCalledWith(1, '/sanctum/csrf-cookie')
    expect(post).toHaveBeenNthCalledWith(1, '/api/v1/movies/27205/discussion-room/join', undefined, { signal: undefined })
    expect(post).toHaveBeenNthCalledWith(2, '/api/v1/discussion-rooms/2/messages', { body: 'A message', client_nonce: nonce })
  })

  it('uses bounded cursor parameters and the authenticated leave endpoint', async () => {
    const get = vi.spyOn(api, 'get').mockResolvedValue({ data: { data: [], meta: {} } })
    const remove = vi.spyOn(api, 'delete').mockResolvedValue({ data: undefined })
    await discussionHistory(2, { beforeId: 40, limit: 30 })
    await leaveDiscussionRoom(2)
    expect(get).toHaveBeenNthCalledWith(1, '/api/v1/discussion-rooms/2/messages', {
      params: { before_id: 40, after_id: undefined, limit: 30 }, signal: undefined,
    })
    expect(get).toHaveBeenNthCalledWith(2, '/sanctum/csrf-cookie')
    expect(remove).toHaveBeenCalledWith('/api/v1/discussion-rooms/2/membership')
  })

  it('reuses valid CSRF and refreshes a rejected send once with the same nonce', async () => {
    vi.stubGlobal('document', { cookie: 'XSRF-TOKEN=fixture' })
    try {
      const nonce = message(4).client_nonce!
      const get = vi.spyOn(api, 'get').mockResolvedValue({ data: {} })
      const response = { data: message(4), meta: { idempotent_replay: false } }
      const post = vi.spyOn(api, 'post').mockResolvedValue({ data: response })
      await expect(sendDiscussionMessage(2, 'A message', nonce)).resolves.toEqual(response)
      expect(get).not.toHaveBeenCalled()

      post.mockRejectedValueOnce({ isAxiosError: true, response: { status: 419 } })
      await expect(sendDiscussionMessage(2, 'A message', nonce)).resolves.toEqual(response)
      expect(get).toHaveBeenCalledExactlyOnceWith('/sanctum/csrf-cookie')
      expect(post.mock.calls).toEqual(Array(3).fill([
        '/api/v1/discussion-rooms/2/messages', { body: 'A message', client_nonce: nonce },
      ]))
    } finally {
      vi.unstubAllGlobals()
    }
  })
})

describe('optimistic and reconnect reconciliation', () => {
  it('reuses one optimistic nonce and reconciles REST, duplicate and out-of-order events once', () => {
    const nonce = '00000000-0000-4000-8000-000000000123'
    const optimistic = optimisticMessage(2, author, 'Pending', nonce)
    let state = upsertOptimistic([], optimistic)
    state = upsertOptimistic(state, { ...optimistic, send_state: 'failed' })
    expect(state).toHaveLength(1)

    state = mergeDiscussionMessages(state, [{ ...message(12, nonce), body: 'Pending' }, message(10), message(11)])
    state = mergeDiscussionMessages(state, [message(11), message(10)])
    expect(state.map(row => row.id)).toEqual([10, 11, 12])
    expect(state.find(row => row.id === 12)?.send_state).toBeUndefined()
  })

  it('marks a failed attempt, removes it when edited and never retains hidden text', () => {
    const nonce = '00000000-0000-4000-8000-000000000124'
    let state = [optimisticMessage(2, author, 'Draft', nonce)]
    state = markOptimisticFailed(state, nonce)
    expect(state[0].send_state).toBe('failed')
    expect(removeOptimistic(state, nonce)).toEqual([])

    const hidden = hideDiscussionMessage([message(7)], 7, '2026-12-01T11:00:00Z')[0]
    expect(hidden.visibility).toBe('hidden')
    expect(hidden.body).toBeUndefined()
    expect(hidden.author).toBeUndefined()
  })

  it('maps actual socket states honestly', () => {
    expect(connectionState('', 'connecting')).toBe('connecting')
    expect(connectionState('connecting', 'connected')).toBe('live')
    expect(connectionState('connected', 'connecting')).toBe('reconnecting')
    expect(connectionState('connected', 'disconnected')).toBe('offline')
    expect(connectionState('connecting', 'failed')).toBe('unavailable')
  })
})

describe('accessible discussion presentation', () => {
  it('shows guest, verification and authenticated entry actions without exposing room data', () => {
    const guest = client()
    guest.setQueryData(['auth', 'me'], null)
    expect(render(<DiscussionEntry movie={27205} title="Inception" />, guest)).toContain('Sign in to join')

    const verified = client()
    verified.setQueryData(['auth', 'me'], { id: 7, username: 'viewer', avatar_url: null, email_verified_at: '2026-01-01' })
    const html = render(<DiscussionEntry movie={27205} title="Inception" />, verified)
    expect(html).toContain('href="/movies/27205/discussion"')
    expect(html).toContain('Open discussion')
  })

  it('keeps old history out of the polite live region and exposes keyboard controls', () => {
    const html = render(<MessageList messages={[message(1), message(2)]} loadingOlder={false} canLoadOlder onLoadOlder={() => {}} />)
    expect(html).toContain('role="log"')
    expect(html).toContain('aria-live="off"')
    expect(html).toContain('Load older messages')
    expect(html).toContain('tabindex="0"')
  })

  it('renders a labelled, bounded composer with clear offline and retry states', () => {
    const html = render(<MessageComposer draft="Saved draft" onDraft={() => {}} onSend={() => {}} onRetry={() => {}}
      sending={false} canSend={false} failed unavailableReason="You are offline." />)
    expect(html).toContain('maxLength="1000"')
    expect(html).toContain('You are offline.')
    expect(html).toContain('Retry same message')
    expect(html).toContain('Shift+Enter adds a new line')
  })
})
