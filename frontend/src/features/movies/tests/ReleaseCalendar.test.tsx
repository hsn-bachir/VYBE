import { renderToStaticMarkup } from 'react-dom/server'
import { beforeEach, expect, it, vi } from 'vitest'
import { api } from '../../../lib/api/client'
import {
  calendarButtonLabel,
  calendarDownloadStatus,
  downloadReleaseCalendar,
  isFutureReleaseDate,
  saveCalendarBlob,
} from '../api/releaseCalendar'
import { ReleaseCalendarAction } from '../components/ReleaseCalendarAction'
import type { MovieDetails } from '../types/movie.types'

const movie: MovieDetails = {
  tmdb_id: 27205, title: 'Future film', original_title: null, overview: null, poster_path: null,
  backdrop_path: null, release_date: '2099-12-31', runtime: 120, original_language: 'en', genres: [],
  tmdb_rating: 8, tmdb_vote_count: 100,
}

beforeEach(() => vi.restoreAllMocks())

it('shows a native keyboard-accessible action only for a valid future date', () => {
  const html = renderToStaticMarkup(<ReleaseCalendarAction movie={movie} />)
  expect(html).toMatch(/<button[^>]*type="button"[^>]*>.*Add release to calendar.*<\/button>/)
  expect(html).toContain('compatible calendar application')
  expect(renderToStaticMarkup(<ReleaseCalendarAction movie={{ ...movie, release_date: '2020-01-01' }} />)).toBe('')
  expect(renderToStaticMarkup(<ReleaseCalendarAction movie={{ ...movie, release_date: '2099-02-30' }} />)).toBe('')
})

it('validates future dates in UTC without accepting malformed calendar dates', () => {
  const now = new Date('2026-11-27T23:59:59Z')
  expect(isFutureReleaseDate('2026-11-28', now)).toBe(true)
  expect(isFutureReleaseDate('2026-11-27', now)).toBe(false)
  expect(isFutureReleaseDate('2026-02-29', now)).toBe(false)
  expect(isFutureReleaseDate(null, now)).toBe(false)
})

it('downloads through Core and uses the bounded safe filename', async () => {
  const blob = new Blob(['BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n'], { type: 'text/calendar; charset=UTF-8' })
  vi.spyOn(api, 'get').mockResolvedValue({ data: blob })
  const save = vi.fn()
  await downloadReleaseCalendar(27205, save)
  expect(api.get).toHaveBeenCalledWith('/api/v1/movies/27205/calendar.ics', { responseType: 'blob' })
  expect(save).toHaveBeenCalledWith(blob, 'vybe-movie-27205-release.ics')
})

it('rejects a malformed response and distinguishes unavailable from provider errors', async () => {
  vi.spyOn(api, 'get').mockResolvedValue({ data: new Blob(['not a calendar'], { type: 'text/plain' }) })
  await expect(downloadReleaseCalendar(27205, vi.fn())).rejects.toThrow('Calendar response was invalid')
  expect(calendarDownloadStatus({ isAxiosError: true, response: { status: 409 } })).toBe('unavailable')
  expect(calendarDownloadStatus(new Error('offline'))).toBe('error')
  expect(calendarButtonLabel('loading')).toContain('Preparing')
  expect(calendarButtonLabel('error')).toContain('Retry')
  expect(calendarButtonLabel('unavailable')).toContain('Retry')
})

it('always revokes the temporary object URL, including when activation fails', () => {
  const calls: string[] = []
  const target = {
    createObjectURL: () => { calls.push('create'); return 'blob:test' },
    click: () => { calls.push('click') },
    revokeObjectURL: () => { calls.push('revoke') },
  }
  saveCalendarBlob(new Blob(), 'release.ics', target)
  expect(calls).toEqual(['create', 'click', 'revoke'])
  target.click = () => { throw new Error('click failed') }
  expect(() => saveCalendarBlob(new Blob(), 'release.ics', target)).toThrow('click failed')
  expect(calls.at(-1)).toBe('revoke')
})
