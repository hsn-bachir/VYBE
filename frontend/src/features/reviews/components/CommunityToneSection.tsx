import { useState } from 'react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { api } from '../../../lib/api/client'
import { Button } from '../../../components/ui/Button'
import { useAuth, authKey } from '../../auth/hooks/useAuth'
import { useAccess } from '../../auth/hooks/useAccess'
import { requestReviewAnalysis, withdrawReviewAnalysis, type ReviewLanguage } from '../api/sentimentApi'
import '../reviews.css'

type ToneSummary = { counts: Record<'positive' | 'neutral' | 'negative' | 'uncertain' | 'unavailable', number> | null; coverage: { eligible: number; analyzed: number } }
type OwnTone = { has_review: boolean; visible: boolean; status: string; body_fingerprint: string | null; previous_attempt_unverified: boolean }
const languages: { code: ReviewLanguage; name: string }[] = [
  { code: 'en', name: 'English' }, { code: 'fr', name: 'French' }, { code: 'ar', name: 'Arabic' }, { code: 'es', name: 'Spanish' },
]
const statusText: Record<string, string> = {
  pending: 'Waiting for the analysis worker.', analyzing: 'Analysis is in progress.', analyzed: 'Analysis complete.',
  mixed: 'Mixed tone; no single label was assigned.', low_confidence: 'The reading was uncertain.',
}

function ConsentForm({ movie, owner, tone }: { movie: number; owner: number; tone: OwnTone }) {
  const client = useQueryClient()
  const [language, setLanguage] = useState<ReviewLanguage | ''>('')
  const [agreed, setAgreed] = useState(false)
  const consent = useMutation({ mutationFn: () => requestReviewAnalysis(movie, {
    bodyFingerprint: tone.body_fingerprint ?? '', language: language as ReviewLanguage,
  }, () => client.getQueryData<{ id: number } | null>(authKey)?.id === owner),
  onSuccess: () => { setAgreed(false); void client.invalidateQueries({ queryKey: ['me', owner, movie, 'sentiment'] }); void client.invalidateQueries({ queryKey: ['movies', movie, 'sentiment'] }) } })
  return <form onSubmit={event => { event.preventDefault(); if (agreed && language && tone.body_fingerprint && !consent.isPending) consent.mutate() }}>
    {tone.previous_attempt_unverified && <p role="status">A previous analysis attempt could not be verified. No further text will be sent without a new agreement.</p>}
    {tone.status === 'failed' && <p role="status">The previous analysis failed. Your review remains published.</p>}
    {tone.status === 'unsupported' && <p role="status">Azure did not support the selected language. You may choose another language.</p>}
    <p>Optional: your current published review text will be sent to Microsoft Azure AI Language only after you agree below. Editing your review requires new consent.</p>
    <label className="tone-language">Review language
      <select value={language} onChange={event => setLanguage(event.target.value as ReviewLanguage)} required>
        <option value="">Choose a language</option>{languages.map(item => <option key={item.code} value={item.code}>{item.name}</option>)}
      </select>
    </label>
    <label className="tone-agreement"><input type="checkbox" checked={agreed} onChange={event => setAgreed(event.target.checked)} />
      <span>I agree to send my current review text to Microsoft Azure AI Language for sentiment analysis.</span>
    </label>
    <Button type="submit" disabled={!agreed || !language || !tone.body_fingerprint || consent.isPending}>{consent.isPending ? 'Requesting analysis…' : 'Send my review for analysis'}</Button>
    {consent.isError && <p role="alert">Could not request analysis. Your review is still published. Check your review and try again.</p>}
  </form>
}

export default function CommunityToneSection({ movie }: { movie: number }) {
  const auth = useAuth()
  const owner = auth.data?.email_verified_at ? auth.data.id : 0
  const access = useAccess(auth.data?.id, !!auth.data?.email_verified_at)
  const client = useQueryClient()
  const summaryKey = ['movies', movie, 'sentiment'] as const
  const ownKey = ['me', owner, movie, 'sentiment'] as const
  const summary = useQuery({ queryKey: summaryKey, queryFn: async ({ signal }) => (await api.get<{ data: ToneSummary }>(`/api/v1/movies/${movie}/sentiment`, { signal })).data.data, staleTime: 30_000, retry: false })
  const own = useQuery({ queryKey: ownKey, queryFn: async ({ signal }) => (await api.get<{ data: OwnTone }>(`/api/v1/me/reviews/${movie}/sentiment`, { signal })).data.data,
    enabled: owner > 0, retry: false, refetchInterval: query => ['pending', 'analyzing'].includes(query.state.data?.status ?? '') ? 5000 : false })
  const counts = summary.data?.counts
  const status = own.data?.status
  const canRequest = status === 'awaiting_consent' || status === 'failed' || status === 'unsupported'
  const active = access.data?.account_status === 'active'
  const withdraw = useMutation({
    mutationFn: () => withdrawReviewAnalysis(movie, () => client.getQueryData<{ id: number } | null>(authKey)?.id === owner),
    onSuccess: async () => {
      await Promise.all([client.invalidateQueries({ queryKey: ownKey }), client.invalidateQueries({ queryKey: summaryKey })])
    },
  })
  return <section className="community-reviews" aria-labelledby="community-tone-heading">
    <div className="section-heading"><div><p className="eyebrow">A different lens</p><h2 id="community-tone-heading">Community Tone<span className="accent-period">.</span></h2></div></div>
    <p className="reviews-intro">An optional AI reading of review text. It is not a star rating or a moderation decision.</p>
    {summary.isPending ? <p role="status">Loading community tone…</p> : summary.isError ? <div role="alert"><p>Community tone is unavailable.</p><Button type="button" onClick={() => void summary.refetch()}>Retry community tone</Button></div>
      : summary.data && (!counts || summary.data.coverage.analyzed < 3 ? <p>Insufficient analyzed reviews to describe community tone. {summary.data.coverage.analyzed} of {summary.data.coverage.eligible} visible reviews analyzed.</p>
        : <div><ul aria-label="Review tone counts" className="genre-list">{(['positive', 'neutral', 'negative', 'uncertain'] as const).map(label => <li key={label}>{label}: {counts?.[label] ?? 0}</li>)}</ul><p>{summary.data.coverage.analyzed} of {summary.data.coverage.eligible} visible reviews analyzed. {counts?.unavailable ?? 0} unavailable.</p></div>)}
    {owner > 0 && (active || access.data?.account_status === 'restricted') && (own.isPending ? <p role="status">Checking your review’s analysis status…</p>
      : own.isError ? <div role="alert"><p>Could not check your analysis status.</p><Button type="button" onClick={() => void own.refetch()}>Retry status</Button></div>
        : own.data?.has_review && own.data.visible && <div className="review-personal-actions tone-consent">
          {canRequest && active && !withdraw.isPending ? <ConsentForm key={`${owner}:${movie}:${own.data.body_fingerprint}`} movie={movie} owner={owner} tone={own.data} />
            : <p role="status">{statusText[status ?? ''] ?? 'Analysis is unavailable.'}</p>}
          {status !== 'awaiting_consent' && <Button disabled={withdraw.isPending} onClick={() => withdraw.mutate()}>
            {withdraw.isPending ? 'Withdrawing…' : 'Withdraw analysis consent'}
          </Button>}
          {withdraw.isError && <p role="alert">Could not withdraw consent. Try again.</p>}
        </div>)}
  </section>
}
