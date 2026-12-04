import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import {
  discussionError,
  discussionHistory,
  discussionKeys,
  discussionRoom,
  joinDiscussionRoom,
  leaveDiscussionRoom,
  sendDiscussionMessage,
} from '../api/discussionsApi'
import { publicRealtimeConfigured, subscribeToDiscussion } from '../lib/discussionEcho'
import {
  hideDiscussionMessage,
  latestConfirmedMessageId,
  markOptimisticFailed,
  mergeDiscussionMessages,
  optimisticMessage,
  reconcileDiscussionVisibility,
  removeOptimistic,
  upsertOptimistic,
} from '../lib/messageState'
import type {
  ClientDiscussionMessage,
  DiscussionAuthor,
  DiscussionConnectionState,
  DiscussionRoom,
} from '../types/discussion.types'

/* oxlint-disable react/set-state-in-effect -- query/socket effects intentionally reconcile external state */

type SendAttempt = { body: string; nonce: string }

export function useDiscussionRoom(tmdbId: number, owner: DiscussionAuthor, onAccessLost: () => void) {
  const client = useQueryClient()
  const [messages, setMessages] = useState<ClientDiscussionMessage[]>([])
  const messagesRef = useRef<ClientDiscussionMessage[]>([])
  const [roomOverride, setRoomOverride] = useState<DiscussionRoom | null>(null)
  const [connection, setConnection] = useState<DiscussionConnectionState>('connecting')
  const [presence, setPresence] = useState(0)
  const [accessLost, setAccessLost] = useState<string | null>(null)
  const [failedAttempt, setFailedAttempt] = useState<SendAttempt | null>(null)
  const [liveMessage, setLiveMessage] = useState<ClientDiscussionMessage | null>(null)
  const accessLostRef = useRef(false)
  const visibilityVersion = useRef(new Map<number, number>())
  const catchingUp = useRef(false)

  const roomQuery = useQuery({
    queryKey: discussionKeys.room(owner.id, tmdbId),
    queryFn: ({ signal }) => joinDiscussionRoom(tmdbId, signal),
    retry: false,
    staleTime: 0,
    enabled: !accessLost,
  })
  const room = roomOverride ?? roomQuery.data ?? null
  const roomId = room?.id ?? null

  const history = useInfiniteQuery({
    queryKey: discussionKeys.history(owner.id, room?.id ?? 0),
    queryFn: ({ pageParam, signal }) => discussionHistory(room!.id, { beforeId: pageParam, limit: 30, signal }),
    initialPageParam: undefined as number | undefined,
    getNextPageParam: page => page.meta.has_more && page.meta.next_before_id ? page.meta.next_before_id : undefined,
    enabled: !!room?.id && !accessLost,
    retry: false,
  })
  const realtimeConfigured = room?.realtime.configured ?? false
  const realtimeChannel = room?.realtime.channel ?? null
  const refetchHistory = history.refetch

  const clearPrivateRoomState = useCallback((message: string) => {
    if (accessLostRef.current) return
    accessLostRef.current = true
    setAccessLost(message)
    setConnection('unavailable')
    setPresence(0)
    setMessages([])
    messagesRef.current = []
    setRoomOverride(null)
    setFailedAttempt(null)
    setLiveMessage(null)
    onAccessLost()
    void client.cancelQueries({ queryKey: discussionKeys.root(owner.id) })
    client.removeQueries({ queryKey: discussionKeys.root(owner.id) })
  }, [client, onAccessLost, owner.id])

  const revokeIfAccessLost = useCallback((error: unknown, includeForbidden = false): boolean => {
    const details = discussionError(error)
    const lost = details.status === 401 || details.status === 404 || (includeForbidden && details.status === 403)
      || details.code === 'ACCOUNT_BANNED'
      || details.code === 'ACCOUNT_DEACTIVATED'
      || details.code === 'ROOM_MEMBERSHIP_BANNED'
    if (lost) clearPrivateRoomState(details.message)
    return lost
  }, [clearPrivateRoomState])

  useEffect(() => {
    const incoming = history.data?.pages.slice().reverse().flatMap(page => page.data) ?? []
    if (accessLostRef.current || !incoming.length) return
    setMessages(current => mergeDiscussionMessages(current, incoming))
  }, [history.data])
  useEffect(() => { messagesRef.current = messages }, [messages])
  useEffect(() => { if (!accessLostRef.current && roomQuery.data) setRoomOverride(roomQuery.data) }, [roomQuery.data])

  const recheckMessages = useCallback(async (ids: number[]) => {
    if (!roomId || !ids.length || accessLostRef.current) return
    const versions = new Map(ids.map(id => [id, visibilityVersion.current.get(id)]))
    const page = await discussionHistory(roomId, { ids })
    if (accessLostRef.current) return
    const currentIds = ids.filter(id => visibilityVersion.current.get(id) === versions.get(id))
    const checked = new Set(currentIds)
    setMessages(current => reconcileDiscussionVisibility(current, currentIds, page.data.filter(message => checked.has(message.id))))
  }, [roomId])

  const catchUp = useCallback(async () => {
    if (!roomId || accessLostRef.current || catchingUp.current) return
    catchingUp.current = true
    const loaded = messagesRef.current.flatMap(message => typeof message.id === 'number' ? [message.id] : [])
    const cursorAtReconnect = latestConfirmedMessageId(messagesRef.current)
    try {
      const currentRoom = await discussionRoom(roomId)
      if (accessLostRef.current) return
      setRoomOverride(currentRoom)
      if (loaded.length > 250) {
        const discard = new Set(loaded.splice(0, loaded.length - 250))
        setMessages(current => current.filter(message => typeof message.id !== 'number' || !discard.has(message.id)))
      }
      for (let offset = 0; offset < loaded.length; offset += 50) {
        await recheckMessages(loaded.slice(offset, offset + 50))
        if (accessLostRef.current) return
      }
      let cursor = cursorAtReconnect
      if (cursor === null) {
        await refetchHistory()
        return
      }
      for (let pageNumber = 0; pageNumber < 20; pageNumber += 1) {
        const page = await discussionHistory(roomId, { afterId: cursor, limit: 50 })
        if (accessLostRef.current) return
        setMessages(current => mergeDiscussionMessages(current, page.data))
        const next = page.meta.latest_id
        if (!page.meta.has_more || next === null || next <= cursor) break
        cursor = next
      }
    } catch (error) {
      if (!revokeIfAccessLost(error, true)) setConnection('unavailable')
    } finally {
      catchingUp.current = false
    }
  }, [recheckMessages, refetchHistory, revokeIfAccessLost, roomId])

  useEffect(() => {
    if (history.error) revokeIfAccessLost(history.error, true)
  }, [history.error, revokeIfAccessLost])

  useEffect(() => {
    if (roomQuery.error) revokeIfAccessLost(roomQuery.error, true)
  }, [revokeIfAccessLost, roomQuery.error])

  useEffect(() => {
    if (!accessLost) return
    void client.cancelQueries({ queryKey: discussionKeys.root(owner.id) }).then(() => {
      client.removeQueries({ queryKey: discussionKeys.root(owner.id) })
    })
  }, [accessLost, client, owner.id])

  useEffect(() => {
    if (!roomId || !realtimeConfigured || !realtimeChannel || accessLost) {
      setConnection('unavailable')
      return
    }
    if (!publicRealtimeConfigured()) {
      setConnection('unavailable')
      return
    }
    let disposed = false
    let cleanup: (() => void) | undefined
    setConnection('connecting')
    void subscribeToDiscussion(realtimeChannel, {
      onState: state => { if (!disposed) setConnection(state) },
      onMessage: message => {
        if (disposed || accessLostRef.current) return
        setMessages(current => mergeDiscussionMessages(current, [message]))
        setLiveMessage(current => current?.id === message.id ? current : message)
      },
      onHidden: event => {
        if (disposed || event.room_id !== roomId) return
        const id = event.message_id
        visibilityVersion.current.set(id, (visibilityVersion.current.get(id) ?? 0) + 1)
        if (event.hidden_at === null) {
          if (messagesRef.current.some(message => message.id === id)) {
            void recheckMessages([id]).catch(error => {
              if (!revokeIfAccessLost(error, true)) setConnection('unavailable')
            })
          } else void refetchHistory()
        } else {
          setMessages(current => hideDiscussionMessage(current, id, event.hidden_at))
          setLiveMessage(current => current?.id === id ? null : current)
        }
      },
      onRoom: event => {
        if (disposed || event.room_id !== roomId) return
        setRoomOverride(current => current ? { ...current, status: event.status, updated_at: event.updated_at } : current)
        void catchUp()
      },
      onPresence: count => { if (!disposed) setPresence(count) },
      onAccessError: error => {
        if (disposed) return
        if (!revokeIfAccessLost(error, true)) {
          setConnection('unavailable')
          void catchUp()
        }
      },
      onConnected: () => { if (!disposed) void catchUp() },
    }).then(stop => {
      if (disposed) stop()
      else cleanup = stop
    }).catch(() => { if (!disposed) setConnection('unavailable') })

    return () => { disposed = true; cleanup?.() }
  }, [accessLost, catchUp, realtimeChannel, realtimeConfigured, recheckMessages, refetchHistory, revokeIfAccessLost, roomId])

  const send = useMutation({
    mutationFn: (attempt: SendAttempt) => sendDiscussionMessage(room!.id, attempt.body, attempt.nonce),
    onMutate: attempt => {
      setFailedAttempt(attempt)
      setMessages(current => upsertOptimistic(current, optimisticMessage(room!.id, owner, attempt.body, attempt.nonce)))
    },
    onSuccess: (response, attempt) => {
      if (accessLostRef.current) return
      setMessages(current => mergeDiscussionMessages(current, [response.data]))
      setFailedAttempt(current => current?.nonce === attempt.nonce ? null : current)
    },
    onError: (error, attempt) => {
      if (!revokeIfAccessLost(error)) setMessages(current => markOptimisticFailed(current, attempt.nonce))
    },
  })

  const leave = useMutation({
    mutationFn: () => leaveDiscussionRoom(room!.id),
    onSuccess: async () => {
      await client.cancelQueries({ queryKey: discussionKeys.root(owner.id) })
      client.removeQueries({ queryKey: discussionKeys.root(owner.id) })
    },
  })

  const orderedMessages = useMemo(() => messages, [messages])
  const clearFailedAttempt = () => {
    const nonce = failedAttempt?.nonce
    setFailedAttempt(null)
    if (nonce) setMessages(current => removeOptimistic(current, nonce))
  }

  useEffect(() => () => {
    void client.cancelQueries({ queryKey: discussionKeys.root(owner.id) })
    client.removeQueries({ queryKey: discussionKeys.root(owner.id) })
  }, [client, owner.id])

  return {
    roomQuery,
    room,
    history,
    messages: orderedMessages,
    liveMessage,
    connection,
    presence,
    accessLost,
    failedAttempt,
    send,
    leave,
    retryRealtime: catchUp,
    clearFailedAttempt,
  }
}
