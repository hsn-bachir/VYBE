import { useState } from 'react'
import { Button } from '../../../components/ui/Button'
import {
  calendarButtonLabel,
  calendarDownloadStatus,
  downloadReleaseCalendar,
  isFutureReleaseDate,
  type CalendarDownloadStatus,
} from '../api/releaseCalendar'
import type { MovieDetails } from '../types/movie.types'

export function ReleaseCalendarAction({ movie }: { movie: MovieDetails }) {
  const [status, setStatus] = useState<CalendarDownloadStatus>('idle')
  if (!isFutureReleaseDate(movie.release_date)) return null

  async function download() {
    if (status === 'loading') return
    setStatus('loading')
    try {
      await downloadReleaseCalendar(movie.tmdb_id)
      setStatus('success')
    } catch (error) {
      setStatus(calendarDownloadStatus(error))
    }
  }

  return <div className="release-calendar-action">
    <Button type="button" className="ghost" onClick={() => void download()} disabled={status === 'loading'} aria-describedby="release-calendar-help release-calendar-feedback">
      <span aria-hidden="true">＋</span> {calendarButtonLabel(status)}
    </Button>
    <p id="release-calendar-help">Download an .ics event to import into a compatible calendar application.</p>
    <div id="release-calendar-feedback" aria-live="polite">
      {status === 'success' && <p role="status">Calendar file downloaded.</p>}
      {status === 'error' && <p role="alert">The calendar file could not be downloaded. Try again.</p>}
      {status === 'unavailable' && <p role="alert">This release is no longer available to add. Refresh the movie and try again.</p>}
    </div>
  </div>
}
