import axios from 'axios'
import { api } from '../../../lib/api/client'

export type CalendarDownloadStatus = 'idle' | 'loading' | 'success' | 'error' | 'unavailable'

type DownloadTarget = {
  createObjectURL: (blob: Blob) => string
  revokeObjectURL: (url: string) => void
  click: (url: string, filename: string) => void
}

export function isFutureReleaseDate(value: string | null, now = new Date()): value is string {
  const match = value?.match(/^(\d{4})-(\d{2})-(\d{2})$/)
  if (!match) return false
  const parsed = new Date(`${value}T00:00:00Z`)
  if (Number.isNaN(parsed.getTime()) || parsed.toISOString().slice(0, 10) !== value) return false
  return value > now.toISOString().slice(0, 10)
}

function browserTarget(): DownloadTarget {
  return {
    createObjectURL: blob => URL.createObjectURL(blob),
    revokeObjectURL: url => URL.revokeObjectURL(url),
    click: (url, filename) => {
      const link = document.createElement('a')
      link.href = url
      link.download = filename
      link.hidden = true
      document.body.append(link)
      link.click()
      link.remove()
    },
  }
}

export function saveCalendarBlob(blob: Blob, filename: string, target = browserTarget()): void {
  const url = target.createObjectURL(blob)
  try {
    target.click(url, filename)
  } finally {
    target.revokeObjectURL(url)
  }
}

export async function downloadReleaseCalendar(tmdbId: number, save = saveCalendarBlob): Promise<void> {
  const response = await api.get<Blob>(`/api/v1/movies/${tmdbId}/calendar.ics`, { responseType: 'blob' })
  if (!(response.data instanceof Blob) || !response.data.type.toLowerCase().startsWith('text/calendar')) {
    throw new Error('Calendar response was invalid.')
  }
  save(response.data, `vybe-movie-${tmdbId}-release.ics`)
}

export function calendarDownloadStatus(error: unknown): Extract<CalendarDownloadStatus, 'error' | 'unavailable'> {
  return axios.isAxiosError(error) && error.response?.status === 409 ? 'unavailable' : 'error'
}

export function calendarButtonLabel(status: CalendarDownloadStatus): string {
  if (status === 'loading') return 'Preparing calendar…'
  if (status === 'error') return 'Retry calendar download'
  if (status === 'unavailable') return 'Retry calendar availability'
  return 'Add release to calendar'
}
