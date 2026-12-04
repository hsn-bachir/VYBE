import type { ClientDiscussionMessage, DiscussionAuthor, DiscussionMessage } from '../types/discussion.types'

const nonceKey = (message: ClientDiscussionMessage | DiscussionMessage) =>
  message.author && message.client_nonce ? `${message.author.id}:${message.client_nonce}` : null

export function optimisticMessage(roomId: number, author: DiscussionAuthor, body: string, nonce: string, now = new Date()): ClientDiscussionMessage {
  return {
    id: `optimistic:${nonce}`,
    room_id: roomId,
    visibility: 'visible',
    body,
    client_nonce: nonce,
    author,
    created_at: now.toISOString(),
    send_state: 'sending',
  }
}

export function mergeDiscussionMessages(current: ClientDiscussionMessage[], incoming: DiscussionMessage[]): ClientDiscussionMessage[] {
  const confirmed = new Map<number, ClientDiscussionMessage>()
  const optimistic = new Map<string, ClientDiscussionMessage>()

  for (const message of current) {
    if (typeof message.id === 'number') confirmed.set(message.id, message)
    else {
      const key = nonceKey(message)
      if (key) optimistic.set(key, message)
    }
  }

  for (const message of incoming) {
    confirmed.set(message.id, message)
    const key = nonceKey(message)
    if (key) optimistic.delete(key)
  }

  return [
    ...Array.from(confirmed.values()).sort((a, b) => Number(a.id) - Number(b.id)),
    ...Array.from(optimistic.values()),
  ]
}

export function upsertOptimistic(current: ClientDiscussionMessage[], message: ClientDiscussionMessage): ClientDiscussionMessage[] {
  const key = nonceKey(message)
  return [...current.filter(existing => nonceKey(existing) !== key), message]
}

export function markOptimisticFailed(current: ClientDiscussionMessage[], nonce: string): ClientDiscussionMessage[] {
  return current.map(message => message.client_nonce === nonce && typeof message.id === 'string'
    ? { ...message, send_state: 'failed' }
    : message)
}

export function removeOptimistic(current: ClientDiscussionMessage[], nonce: string): ClientDiscussionMessage[] {
  return current.filter(message => !(message.client_nonce === nonce && typeof message.id === 'string'))
}

export function hideDiscussionMessage(current: ClientDiscussionMessage[], messageId: number, hiddenAt?: string | null): ClientDiscussionMessage[] {
  return current.map(message => message.id === messageId ? {
    id: message.id,
    room_id: message.room_id,
    visibility: 'hidden',
    hidden_at: hiddenAt ?? new Date().toISOString(),
    created_at: message.created_at,
  } : message)
}

export function latestConfirmedMessageId(messages: ClientDiscussionMessage[]): number | null {
  const ids = messages.flatMap(message => typeof message.id === 'number' ? [message.id] : [])
  return ids.length ? Math.max(...ids) : null
}

export function reconcileDiscussionVisibility(
  current: ClientDiscussionMessage[], ids: number[], authorized: DiscussionMessage[],
): ClientDiscussionMessage[] {
  const found = new Set(authorized.map(message => message.id))
  const checked = new Set(ids)
  const redacted = current.map(message => typeof message.id === 'number' && checked.has(message.id) && !found.has(message.id)
    ? { id: message.id, room_id: message.room_id, visibility: 'hidden' as const, created_at: message.created_at }
    : message)
  return mergeDiscussionMessages(redacted, authorized)
}
