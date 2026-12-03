export type DiscussionMembershipStatus = 'active' | 'muted' | 'banned'
export type DiscussionRoomStatus = 'open' | 'closed'

export interface DiscussionAuthor {
  id: number
  username: string
  avatar_url: string | null
}

export interface DiscussionMessage {
  id: number
  room_id: number
  visibility: 'visible' | 'hidden'
  body?: string
  client_nonce?: string
  author?: DiscussionAuthor | null
  hidden_at?: string | null
  created_at: string
}

export interface ClientDiscussionMessage extends Omit<DiscussionMessage, 'id'> {
  id: number | `optimistic:${string}`
  send_state?: 'sending' | 'failed'
}

export interface DiscussionRoom {
  id: number
  tmdb_id: number
  status: DiscussionRoomStatus
  membership: null | {
    status: DiscussionMembershipStatus
    joined_at: string
    can_send: boolean
  }
  realtime: {
    configured: boolean
    transport: 'reverb' | null
    channel: string | null
    connection_state: 'client_required' | 'disabled'
  }
  created_at: string
  updated_at: string
}

export interface DiscussionHistory {
  data: DiscussionMessage[]
  meta: {
    has_more: boolean
    next_before_id: number | null
    latest_id: number | null
  }
}

export interface DiscussionSendResponse {
  data: DiscussionMessage
  meta: { idempotent_replay: boolean }
}

export type DiscussionConnectionState = 'connecting' | 'live' | 'reconnecting' | 'offline' | 'unavailable'
