import { useEffect, useRef, useState } from 'react'
import { Button } from '../../../components/ui/Button'
import { Avatar } from '../../../components/ui/Avatar'
import type { ClientDiscussionMessage } from '../types/discussion.types'

/* oxlint-disable react/set-state-in-effect -- announcements and scroll position follow external message arrivals */

const time = (value: string) => {
  const parsed = new Date(value)
  return Number.isNaN(parsed.getTime()) ? '' : new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(parsed)
}

export function MessageList({ messages, liveMessage, loadingOlder, canLoadOlder, onLoadOlder }: {
  messages: ClientDiscussionMessage[]
  liveMessage?: ClientDiscussionMessage | null
  loadingOlder: boolean
  canLoadOlder: boolean
  onLoadOlder: () => void
}) {
  const list = useRef<HTMLDivElement>(null)
  const lastLiveMessage = useRef<number | string | null>(null)
  const [newMessages, setNewMessages] = useState(false)
  const [announcement, setAnnouncement] = useState('')
  useEffect(() => {
    if (!liveMessage || lastLiveMessage.current === liveMessage.id) return
    lastLiveMessage.current = liveMessage.id
    const element = list.current
    setAnnouncement(`New message from ${liveMessage.author?.username ?? 'a former member'}.`)
    if (!element) return
    const nearBottom = element.scrollHeight - element.scrollTop - element.clientHeight < 96
    if (nearBottom) element.scrollTo({ top: element.scrollHeight, behavior: 'smooth' })
    else setNewMessages(true)
  }, [liveMessage])

  return <section className="discussion-history" aria-labelledby="discussion-history-heading">
    <div className="discussion-history-heading"><h2 id="discussion-history-heading">Conversation</h2>
      {canLoadOlder && <Button className="compact ghost" disabled={loadingOlder} onClick={onLoadOlder}>{loadingOlder ? 'Loading…' : 'Load older messages'}</Button>}
    </div>
    <p className="sr-only" aria-live="polite" aria-atomic="true">{announcement}</p>
    <div className="discussion-message-list" ref={list} role="log" aria-live="off" tabIndex={0}>
      {messages.length === 0 ? <div className="discussion-empty"><p>No messages yet.</p><span>Start with what stayed with you after the credits.</span></div>
        : messages.map(message => <article className={`discussion-message ${message.send_state ? `is-${message.send_state}` : ''}`} key={String(message.id)}>
          {message.visibility === 'hidden' ? <p className="discussion-tombstone">A moderator removed this message.</p> : <>
            <Avatar username={message.author?.username ?? 'Former member'} url={message.author?.avatar_url ?? null} />
            <div><header><strong>@{message.author?.username ?? 'former-member'}</strong><time dateTime={message.created_at}>{time(message.created_at)}</time></header>
              <p>{message.body}</p>{message.send_state && <small role="status">{message.send_state === 'sending' ? 'Sending…' : 'Not sent. Your draft is preserved below.'}</small>}
            </div>
          </>}
        </article>)}
    </div>
    {newMessages && <Button className="discussion-new-messages" onClick={() => {
      list.current?.scrollTo({ top: list.current.scrollHeight, behavior: 'smooth' }); setNewMessages(false)
    }}>Jump to new messages</Button>}
  </section>
}
