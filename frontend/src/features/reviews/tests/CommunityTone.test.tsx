import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { MemoryRouter } from 'react-router-dom'
import { expect, it, vi } from 'vitest'
import { api } from '../../../lib/api/client'
import { authKey } from '../../auth/hooks/useAuth'
import CommunityToneSection from '../components/CommunityToneSection'
import { requestReviewAnalysis } from '../api/sentimentApi'

const fingerprint = 'a'.repeat(64)
const summary = { counts: { positive: 0, neutral: 0, negative: 0, uncertain: 0, unavailable: 1 }, coverage: { eligible: 1, analyzed: 0 } }
function render(status: string = 'awaiting_consent', hasReview = true, previousAttemptUnverified = false, withSummary = true) {
  const client = new QueryClient({ defaultOptions: { queries: { staleTime: Infinity, retry: false } } })
  client.setQueryData(authKey, { id: 7, email_verified_at: '2026-11-27T00:00:00Z' })
  client.setQueryData(['me', 7, 'access'], { account_status: 'active' })
  client.setQueryData(['me', 7, 550, 'sentiment'], { has_review: hasReview, visible: true, status, body_fingerprint: hasReview ? fingerprint : null, previous_attempt_unverified: previousAttemptUnverified })
  if (withSummary) client.setQueryData(['movies', 550, 'sentiment'], summary)
  return renderToStaticMarkup(<QueryClientProvider client={client}><MemoryRouter><CommunityToneSection movie={550} /></MemoryRouter></QueryClientProvider>)
}

it('shows loading and insufficient data without a false community conclusion', () => {
  expect(render('awaiting_consent', true, false, false)).toContain('Loading community tone')
  expect(render()).toContain('Insufficient analyzed reviews')
  expect(render()).toContain('not a star rating or a moderation decision')
})

it('shows an accessible, disabled-by-default consent form only for an eligible review', () => {
  const html = render()
  expect(html).toContain('Review language')
  expect(html).toContain('Choose a language')
  expect(html).toContain('type="checkbox"')
  expect(html).toContain('I agree to send my current review text to Microsoft Azure AI Language')
  expect(html).toMatch(/<button[^>]*disabled=""[^>]*>Send my review for analysis<\/button>/)
  expect(render('awaiting_consent', false)).not.toContain('Send my review for analysis')
})

it('distinguishes unverified prior attempt, pending, analyzing, completed and failed states', () => {
  expect(render('awaiting_consent', true, true)).toContain('previous analysis attempt could not be verified')
  expect(render('pending')).toContain('Waiting for the analysis worker')
  expect(render('analyzing')).toContain('Analysis is in progress')
  expect(render('analyzed')).toContain('Analysis complete')
  expect(render('failed')).toContain('previous analysis failed')
  expect(render('unsupported')).toContain('Azure did not support the selected language')
  expect(render('analyzed')).not.toContain('Send my review for analysis')
})

it('requires current review fingerprint and account before posting explicit consent', async () => {
  const get = vi.spyOn(api, 'get').mockResolvedValue({})
  const post = vi.spyOn(api, 'post').mockResolvedValue({})
  await expect(requestReviewAnalysis(550, { bodyFingerprint: '', language: 'en' }, () => true)).rejects.toThrow('Refresh your review')
  expect(get).not.toHaveBeenCalled()
  await expect(requestReviewAnalysis(550, { bodyFingerprint: fingerprint, language: 'en' }, () => false)).rejects.toThrow('account changed')
  expect(post).not.toHaveBeenCalled()
  await requestReviewAnalysis(550, { bodyFingerprint: fingerprint, language: 'en' }, () => true)
  expect(get).toHaveBeenCalledWith('/sanctum/csrf-cookie')
  expect(post).toHaveBeenCalledWith('/api/v1/me/reviews/550/sentiment-consent', {
    consent: true, acknowledgement: 'send-my-current-review-to-azure', body_fingerprint: fingerprint, language: 'en',
  })
  vi.restoreAllMocks()
})
