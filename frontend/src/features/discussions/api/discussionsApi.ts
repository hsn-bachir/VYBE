import axios from 'axios'
import { api, errorDetails } from '../../../lib/api/client'
import { withSessionCsrf } from '../../../lib/api/sessionCsrf'
import type { DiscussionHistory, DiscussionRoom, DiscussionSendResponse } from '../types/discussion.types'

export const discussionKeys = {
  root: (owner: number) => ['discussions', owner] as const,
  room: (owner: number, tmdbId: number) => ['discussions', owner, 'movie', tmdbId, 'room'] as const,
  history: (owner: number, roomId: number) => ['discussions', owner, 'room', roomId, 'history'] as const,
}

async function csrf(): Promise<void> {
  await api.get('/sanctum/csrf-cookie')
}

export async function joinDiscussionRoom(tmdbId: number, signal?: AbortSignal): Promise<DiscussionRoom> {
  await csrf()
  return (await api.post<{ data: DiscussionRoom }>(`/api/v1/movies/${tmdbId}/discussion-room/join`, undefined, { signal })).data.data
}

export async function discussionRoom(roomId: number, signal?: AbortSignal): Promise<DiscussionRoom> {
  return (await api.get<{ data: DiscussionRoom }>(`/api/v1/discussion-rooms/${roomId}`, { signal })).data.data
}

export async function discussionHistory(roomId: number, options: {
  beforeId?: number
  afterId?: number
  limit?: number
  ids?: number[]
  signal?: AbortSignal
} = {}): Promise<DiscussionHistory> {
  return (await api.get<DiscussionHistory>(`/api/v1/discussion-rooms/${roomId}/messages`, {
    params: options.ids ? { ids: options.ids } : {
      before_id: options.beforeId,
      after_id: options.afterId,
      limit: options.limit ?? 30,
    },
    signal: options.signal,
  })).data
}

export async function sendDiscussionMessage(roomId: number, body: string, clientNonce: string): Promise<DiscussionSendResponse> {
  return (await withSessionCsrf(() => api.post<DiscussionSendResponse>(`/api/v1/discussion-rooms/${roomId}/messages`, {
    body,
    client_nonce: clientNonce,
  }))).data
}

export async function leaveDiscussionRoom(roomId: number): Promise<void> {
  await csrf()
  await api.delete(`/api/v1/discussion-rooms/${roomId}/membership`)
}

export function discussionError(error: unknown): { status?: number; code?: string; message: string } {
  if (!axios.isAxiosError(error)) return { message: errorDetails(error).message }
  const status = error.response?.status
  const code = typeof error.response?.data?.code === 'string' ? error.response.data.code : undefined
  const message = code === 'ACCOUNT_RESTRICTED'
    ? 'This restricted account can only revisit discussions it already joined.'
    : code === 'ROOM_MEMBERSHIP_BANNED'
      ? 'You are no longer allowed to read this discussion.'
      : code === 'ROOM_MEMBERSHIP_MUTED'
        ? 'You can read this room, but you cannot send messages.'
        : code === 'ROOM_CLOSED'
          ? 'This discussion is closed and is now read-only.'
          : code === 'MESSAGE_NONCE_CONFLICT'
            ? 'That retry no longer matches the original message. Copy your draft and send it as a new message.'
            : status === 404
              ? 'This discussion is not available to your account.'
              : status === 429
                ? 'Too many discussion requests. Wait a moment and try again.'
                : errorDetails(error).message
  return { status, code, message }
}
