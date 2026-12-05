import { api } from '../../../lib/api/client'

export type ReviewLanguage = 'en' | 'fr' | 'ar' | 'es'

export async function withdrawReviewAnalysis(movie: number, isCurrent: () => boolean): Promise<void> {
  await api.get('/sanctum/csrf-cookie')
  if (!isCurrent()) throw new Error('Your account changed. Please retry.')
  await api.delete(`/api/v1/me/reviews/${movie}/sentiment-consent`)
}

export async function requestReviewAnalysis(movie: number, values: { bodyFingerprint: string; language: ReviewLanguage }, isCurrent: () => boolean): Promise<void> {
  if (!/^[a-f0-9]{64}$/.test(values.bodyFingerprint) || !['en', 'fr', 'ar', 'es'].includes(values.language)) throw new Error('Refresh your review before requesting analysis.')
  await api.get('/sanctum/csrf-cookie')
  if (!isCurrent()) throw new Error('Your account changed. Please retry.')
  await api.post(`/api/v1/me/reviews/${movie}/sentiment-consent`, {
    consent: true, acknowledgement: 'send-my-current-review-to-azure', body_fingerprint: values.bodyFingerprint, language: values.language,
  })
}
