import { Button } from '../../../components/ui/Button'

export function MessageComposer({ draft, onDraft, onSend, onRetry, sending, canSend, failed, unavailableReason }: {
  draft: string
  onDraft: (value: string) => void
  onSend: () => void
  onRetry: () => void
  sending: boolean
  canSend: boolean
  failed: boolean
  unavailableReason?: string
}) {
  const remaining = 1000 - Array.from(draft).length
  return <section className="discussion-composer" aria-labelledby="discussion-composer-heading">
    <h2 id="discussion-composer-heading">Add to the conversation</h2>
    {unavailableReason && <p className="discussion-readonly" role="status">{unavailableReason}</p>}
    <label htmlFor="discussion-message">Message</label>
    <textarea id="discussion-message" value={draft} maxLength={1000} disabled={!canSend}
      placeholder="Share a thought about the movie…" onChange={event => onDraft(event.target.value)}
      onKeyDown={event => {
        if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
          event.preventDefault(); if (canSend && !sending && draft.trim()) onSend()
        }
      }} aria-describedby="discussion-composer-help discussion-character-count" />
    <div className="discussion-composer-meta"><p id="discussion-composer-help">Enter sends. Shift+Enter adds a new line.</p><span id="discussion-character-count">{remaining} characters remaining</span></div>
    <div className="discussion-composer-actions"><Button disabled={!canSend || sending || !draft.trim() || remaining < 0} onClick={onSend}>{sending ? 'Sending…' : 'Send message'}</Button>
      {failed && <><Button className="ghost" disabled={!canSend || sending} onClick={onRetry}>Retry same message</Button><p role="alert">The message was not sent. Retry sends the same message without clearing the current draft.</p></>}
    </div>
  </section>
}
