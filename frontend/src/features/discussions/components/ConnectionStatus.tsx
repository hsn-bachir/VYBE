import type { DiscussionConnectionState } from '../types/discussion.types'

const labels: Record<DiscussionConnectionState, string> = {
  connecting: 'Connecting to live updates…',
  live: 'Live updates connected',
  reconnecting: 'Reconnecting. New messages may be delayed.',
  offline: 'Offline. Your draft stays on this device.',
  unavailable: 'Live updates unavailable. Saved history and manual retry still work.',
}

export function ConnectionStatus({ state, members }: { state: DiscussionConnectionState; members: number }) {
  return <div className={`discussion-connection is-${state}`} role="status" aria-live="polite">
    <span aria-hidden="true" />{labels[state]}
    {state === 'live' && members > 0 && <small>{members} {members === 1 ? 'viewer' : 'viewers'} here</small>}
  </div>
}
