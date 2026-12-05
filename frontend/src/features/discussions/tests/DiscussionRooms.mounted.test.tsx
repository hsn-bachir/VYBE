// @vitest-environment happy-dom

import { act, useEffect } from 'react'
import { createRoot } from 'react-dom/client'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { discussionKeys } from '../api/discussionsApi'
import { MessageComposer } from '../components/MessageComposer'
import { MessageList } from '../components/MessageList'
import { useDiscussionRoom } from '../hooks/useDiscussionRoom'
import type { DiscussionAuthor, DiscussionMessage, DiscussionRoom } from '../types/discussion.types'
import type { DiscussionRealtimeHandlers } from '../lib/discussionEcho'

const apiMocks = vi.hoisted(() => ({
  join: vi.fn(),
  room: vi.fn(),
  history: vi.fn(),
  send: vi.fn(),
  leave: vi.fn(),
}))
const echoMocks = vi.hoisted(() => ({
  subscribe: vi.fn(),
  cleanup: vi.fn(),
  handlers: null as DiscussionRealtimeHandlers | null,
}))

vi.mock('../api/discussionsApi', async importOriginal => {
  const actual = await importOriginal<typeof import('../api/discussionsApi')>()
  return {
    ...actual,
    joinDiscussionRoom: apiMocks.join,
    discussionRoom: apiMocks.room,
    discussionHistory: apiMocks.history,
    sendDiscussionMessage: apiMocks.send,
    leaveDiscussionRoom: apiMocks.leave,
  }
})
vi.mock('../lib/discussionEcho', async importOriginal => {
  const actual = await importOriginal<typeof import('../lib/discussionEcho')>()
  return {
    ...actual,
    publicRealtimeConfigured: () => true,
    subscribeToDiscussion: vi.fn(async (_channel: string, handlers: DiscussionRealtimeHandlers) => {
      echoMocks.handlers = handlers
      return echoMocks.cleanup
    }),
  }
})

const owner: DiscussionAuthor = { id: 7, username: 'viewer', avatar_url: null }
const message = (id: number, body = `Message ${id}`): DiscussionMessage => ({
  id,
  room_id: 2,
  visibility: 'visible',
  body,
  client_nonce: `00000000-0000-4000-8000-${String(id).padStart(12, '0')}`,
  author: owner,
  created_at: `2026-12-02T10:00:${String(id).padStart(2, '0')}Z`,
})
const room = (status: 'open' | 'closed' = 'open'): DiscussionRoom => ({
  id: 2,
  tmdb_id: 27205,
  status,
  membership: { status: 'active', joined_at: '2026-12-02T09:00:00Z', can_send: status === 'open' },
  realtime: { configured: true, transport: 'reverb', channel: 'discussion.room.2', connection_state: 'client_required' },
  created_at: '2026-12-02T09:00:00Z',
  updated_at: '2026-12-02T09:00:00Z',
})
const history = (data: DiscussionMessage[], hasMore = false) => ({
  data,
  meta: {
    has_more: hasMore,
    next_before_id: data[0]?.id ?? null,
    latest_id: data.at(-1)?.id ?? null,
  },
})
const client = () => new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: Infinity }, mutations: { retry: false } } })

type Snapshot = ReturnType<typeof useDiscussionRoom>
let latest: Snapshot | null = null

function Harness({ onAccessLost }: { onAccessLost: () => void }) {
  const discussion = useDiscussionRoom(27205, owner, onAccessLost)
  useEffect(() => { latest = discussion }, [discussion])
  return <div data-testid="discussion-state">
    <span data-testid="access">{discussion.accessLost ?? ''}</span>
    <span data-testid="status">{discussion.room?.status ?? ''}</span>
    {discussion.messages.map(row => <span data-testid="message" key={String(row.id)}>{row.body ?? 'hidden'}</span>)}
  </div>
}

async function mounted(node: React.ReactNode, queryClient = client()) {
  const container = document.createElement('div')
  document.body.append(container)
  const root = createRoot(container)
  await act(async () => { root.render(<QueryClientProvider client={queryClient}>{node}</QueryClientProvider>) })
  return { container, queryClient, root }
}

async function eventually(check: () => void) {
  let failure: unknown
  for (let attempt = 0; attempt < 30; attempt += 1) {
    await act(async () => { await new Promise(resolve => setTimeout(resolve, 0)) })
    try { check(); return } catch (error) { failure = error }
  }
  throw failure
}

function accessError(status: number, code?: string) {
  return { isAxiosError: true, response: { status, data: code ? { code } : {} } }
}

beforeEach(() => {
  ;(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true
  latest = null
  echoMocks.handlers = null
  echoMocks.cleanup.mockReset()
  apiMocks.join.mockReset().mockResolvedValue(room())
  apiMocks.room.mockReset().mockResolvedValue(room())
  apiMocks.history.mockReset().mockImplementation((_roomId: number, options: { afterId?: number }) => {
    if (options.afterId === 1) return Promise.resolve(history([message(2)], true))
    if (options.afterId === 2) return Promise.resolve(history([message(3)]))
    return Promise.resolve(history([message(1, 'Private saved message')]))
  })
  apiMocks.send.mockReset()
  apiMocks.leave.mockReset()
  Object.defineProperty(HTMLElement.prototype, 'scrollTo', { configurable: true, value: vi.fn() })
})

afterEach(() => {
  document.body.replaceChildren()
})

describe('mounted discussion lifecycle', () => {
  it('purges rendered messages, drafts, subscription state and owner cache on access loss', async () => {
    const lost = vi.fn()
    const cache = client()
    const view = await mounted(<Harness onAccessLost={lost} />, cache)
    await eventually(() => {
      expect(view.container.textContent).toContain('Private saved message')
      expect(echoMocks.handlers).not.toBeNull()
    })

    await act(async () => { echoMocks.handlers!.onAccessError(accessError(403, 'ROOM_MEMBERSHIP_BANNED')) })
    await eventually(() => {
      expect(view.container.textContent).not.toContain('Private saved message')
      expect(view.container.textContent).toContain('no longer allowed')
      expect(cache.getQueryCache().findAll({ queryKey: discussionKeys.root(owner.id) })).toHaveLength(0)
      expect(echoMocks.cleanup).toHaveBeenCalledTimes(1)
      expect(lost).toHaveBeenCalledTimes(1)
    })
    await act(async () => view.root.unmount())
  })

  it('catches up every bounded after-id page and deduplicates reconnect rows', async () => {
    const view = await mounted(<Harness onAccessLost={() => {}} />)
    await eventually(() => expect(echoMocks.handlers).not.toBeNull())
    await act(async () => { echoMocks.handlers!.onConnected() })
    await eventually(() => {
      expect(view.container.querySelectorAll('[data-testid="message"]')).toHaveLength(3)
      expect(view.container.textContent).toContain('Message 3')
    })
    expect(apiMocks.history).toHaveBeenCalledWith(2, expect.objectContaining({ afterId: 1, limit: 50 }))
    expect(apiMocks.history).toHaveBeenCalledWith(2, expect.objectContaining({ afterId: 2, limit: 50 }))
    await act(async () => view.root.unmount())
    expect(echoMocks.cleanup).toHaveBeenCalledTimes(1)
  })

  it('recovers the first messages on reconnect when no history cursor exists', async () => {
    apiMocks.history.mockReset().mockResolvedValueOnce(history([])).mockResolvedValue(history([message(1)]))
    const view = await mounted(<Harness onAccessLost={() => {}} />)
    await eventually(() => {
      expect(echoMocks.handlers).not.toBeNull()
      expect(apiMocks.history).toHaveBeenCalledTimes(1)
    })
    await act(async () => { echoMocks.handlers!.onConnected() })
    await eventually(() => expect(view.container.textContent).toContain('Message 1'))
    expect(apiMocks.history).toHaveBeenCalledTimes(2)
    await act(async () => view.root.unmount())
  })

  it('redacts a previously loaded message hidden while offline and recovers it after an offline restore', async () => {
    let visible = true
    apiMocks.history.mockImplementation((_roomId: number, options: { ids?: number[]; afterId?: number }) =>
      Promise.resolve(history(options.afterId || !visible ? [] : [message(1, 'Previously loaded')])) )
    const view = await mounted(<Harness onAccessLost={() => {}} />)
    await eventually(() => expect(view.container.textContent).toContain('Previously loaded'))
    visible = false
    await act(async () => { echoMocks.handlers!.onConnected() })
    await eventually(() => expect(view.container.textContent).toContain('hidden'))
    expect(view.container.textContent).not.toContain('Previously loaded')
    expect(latest?.messages[0]).not.toHaveProperty('body')
    visible = true
    await act(async () => { echoMocks.handlers!.onConnected() })
    await eventually(() => expect(view.container.textContent).toContain('Previously loaded'))
    expect(apiMocks.history).toHaveBeenCalledWith(2, { ids: [1] })
    await act(async () => view.root.unmount())
  })

  it('applies body-free hide events, refetches restores, and refreshes close/reopen state', async () => {
    const view = await mounted(<Harness onAccessLost={() => {}} />)
    await eventually(() => expect(view.container.textContent).toContain('Private saved message'))

    await act(async () => { echoMocks.handlers!.onHidden({ room_id: 2, message_id: 1, hidden_at: '2026-12-02T11:00:00Z' }) })
    expect(view.container.textContent).not.toContain('Private saved message')
    expect(view.container.textContent).toContain('hidden')

    apiMocks.history.mockImplementation(() => Promise.resolve(history([message(1, 'Restored safely')])))
    await act(async () => { echoMocks.handlers!.onHidden({ room_id: 2, message_id: 1, hidden_at: null }) })
    await eventually(() => expect(view.container.textContent).toContain('Restored safely'))

    apiMocks.room.mockResolvedValue(room('closed'))
    await act(async () => { echoMocks.handlers!.onRoom({ room_id: 2, status: 'closed', updated_at: '2026-12-02T12:00:00Z' }) })
    await eventually(() => expect(latest?.room?.status).toBe('closed'))
    apiMocks.room.mockResolvedValue(room('open'))
    await act(async () => { echoMocks.handlers!.onRoom({ room_id: 2, status: 'open', updated_at: '2026-12-02T12:01:00Z' }) })
    await eventually(() => expect(latest?.room?.status).toBe('open'))
    await act(async () => view.root.unmount())
  })
})

describe('mounted discussion accessibility and input behavior', () => {
  it('never announces older history as new and announces only a live DTO', async () => {
    const first = message(2)
    const view = await mounted(<MessageList messages={[first]} liveMessage={null} loadingOlder={false} canLoadOlder onLoadOlder={() => {}} />)
    const announcement = () => view.container.querySelector('[aria-live="polite"]')?.textContent
    expect(announcement()).toBe('')

    await act(async () => { view.root.render(<MessageList messages={[message(1), first]} liveMessage={null} loadingOlder={false} canLoadOlder={false} onLoadOlder={() => {}} />) })
    expect(announcement()).toBe('')

    const live = message(3)
    await act(async () => { view.root.render(<MessageList messages={[message(1), first, live]} liveMessage={live} loadingOlder={false} canLoadOlder={false} onLoadOlder={() => {}} />) })
    expect(announcement()).toBe('New message from viewer.')
    await act(async () => view.root.unmount())
  })

  it('supports Enter, Shift+Enter, retry, and a disabled muted state', async () => {
    const send = vi.fn()
    const retry = vi.fn()
    const view = await mounted(<MessageComposer draft="A thought" onDraft={() => {}} onSend={send} onRetry={retry}
      sending={false} canSend failed={false} />)
    const textarea = view.container.querySelector('textarea')!
    await act(async () => { textarea.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true })) })
    expect(send).toHaveBeenCalledTimes(1)
    await act(async () => { textarea.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', shiftKey: true, bubbles: true })) })
    expect(send).toHaveBeenCalledTimes(1)

    await act(async () => { view.root.render(<MessageComposer draft="A thought" onDraft={() => {}} onSend={send} onRetry={retry}
      sending={false} canSend failed />) })
    await act(async () => { Array.from(view.container.querySelectorAll('button')).find(button => button.textContent === 'Retry same message')?.click() })
    expect(retry).toHaveBeenCalledTimes(1)

    await act(async () => { view.root.render(<MessageComposer draft="A thought" onDraft={() => {}} onSend={send} onRetry={retry}
      sending={false} canSend={false} failed unavailableReason="You are muted in this room. Reading remains available." />) })
    expect(view.container.textContent).toContain('You are muted')
    expect(view.container.querySelector('textarea')?.disabled).toBe(true)
    expect(view.container.querySelector('button')?.disabled).toBe(true)
    await act(async () => view.root.unmount())
  })
})
