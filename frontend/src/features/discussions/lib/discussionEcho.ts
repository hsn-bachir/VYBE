import type { ChannelAuthorizationData } from 'pusher-js/types/src/core/auth/options'
import { api } from '../../../lib/api/client'
import type { DiscussionConnectionState, DiscussionMessage, DiscussionRoomStatus } from '../types/discussion.types'

export interface DiscussionRealtimeHandlers {
  onState: (state: DiscussionConnectionState) => void
  onMessage: (message: DiscussionMessage) => void
  onHidden: (event: { room_id: number; message_id: number; hidden_at?: string | null }) => void
  onRoom: (event: { room_id: number; status: DiscussionRoomStatus; updated_at: string }) => void
  onPresence: (count: number) => void
  onAccessError: (error: unknown) => void
  onConnected: () => void
}

type EchoInstance = import('laravel-echo').default<'reverb'>
let echoPromise: Promise<EchoInstance> | null = null

const environment = {
  key: import.meta.env.VITE_REVERB_APP_KEY,
  host: import.meta.env.VITE_REVERB_HOST,
  port: import.meta.env.VITE_REVERB_PORT,
  scheme: import.meta.env.VITE_REVERB_SCHEME,
}
const value = (name: keyof typeof environment): string => String(environment[name] ?? '').trim()
const port = (fallback: number): number => {
  const parsed = Number(value('port'))
  return Number.isInteger(parsed) && parsed > 0 && parsed <= 65535 ? parsed : fallback
}

export function publicRealtimeConfigured(): boolean {
  return value('key') !== '' && value('host') !== ''
}

async function echoClient(): Promise<EchoInstance> {
  if (echoPromise) return echoPromise
  echoPromise = Promise.all([import('laravel-echo'), import('pusher-js')]).then(([echoModule, pusherModule]) => {
    const Echo = echoModule.default
    const Pusher = pusherModule.default
    const secure = value('scheme').toLowerCase() === 'https'
    return new Echo({
      broadcaster: 'reverb',
      Pusher,
      key: value('key'),
      wsHost: value('host'),
      wsPort: port(secure ? 443 : 8080),
      wssPort: port(443),
      forceTLS: secure,
      enabledTransports: ['ws', 'wss'],
      disableStats: true,
      authorizer: channel => ({
        authorize: async (socketId, callback) => {
          try {
            await api.get('/sanctum/csrf-cookie')
            const response = await api.post<ChannelAuthorizationData>('/broadcasting/auth', {
              socket_id: socketId,
              channel_name: channel.name,
            })
            callback(null, response.data)
          } catch (error) {
            callback(error instanceof Error ? error : new Error('Channel authorization failed.'), null)
          }
        },
      }),
    })
  }).catch(error => {
    echoPromise = null
    throw error
  })
  return echoPromise
}

export function connectionState(previous: string, current: string): DiscussionConnectionState {
  if (current === 'connected') return 'live'
  if (current === 'unavailable' || current === 'failed') return 'unavailable'
  if (current === 'disconnected') return 'offline'
  return previous === 'connected' ? 'reconnecting' : 'connecting'
}

export async function subscribeToDiscussion(channelName: string, handlers: DiscussionRealtimeHandlers): Promise<() => void> {
  const echo = await echoClient()
  let members = 0
  const connection = echo.connector.pusher.connection
  const stateHandler = ({ previous, current }: { previous: string; current: string }) => {
    handlers.onState(current === 'connected' ? 'connecting' : connectionState(previous, current))
  }
  connection.bind('state_change', stateHandler)
  handlers.onState(connection.state === 'connected' ? 'connecting' : connectionState('', connection.state))

  const channel = echo.join(channelName)
    .here((users: unknown[]) => {
      members = users.length
      handlers.onPresence(members)
      handlers.onState('live')
      handlers.onConnected()
    })
    .joining(() => { members += 1; handlers.onPresence(members) })
    .leaving(() => { members = Math.max(0, members - 1); handlers.onPresence(members) })
    .listen('.discussion.message.created', handlers.onMessage)
    .listen('.discussion.message.hidden', handlers.onHidden)
    .listen('.discussion.room.updated', handlers.onRoom)
    .error(handlers.onAccessError)

  return () => {
    channel.stopListening('.discussion.message.created')
      .stopListening('.discussion.message.hidden')
      .stopListening('.discussion.room.updated')
    connection.unbind('state_change', stateHandler)
    echo.leave(channelName)
    echo.disconnect()
    echoPromise = null
  }
}
