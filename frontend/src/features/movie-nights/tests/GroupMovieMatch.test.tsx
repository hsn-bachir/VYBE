// @vitest-environment happy-dom

import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act } from 'react'
import { createRoot } from 'react-dom/client'
import { MemoryRouter } from 'react-router-dom'
import { expect, it, vi } from 'vitest'
import { GroupMovieMatch } from '../components/GroupMovieMatch'

const mocks = vi.hoisted(() => ({ match: vi.fn(), consent: vi.fn(async () => ({ enabled: false })) }))
vi.mock('../api/movieNightApi', () => ({ movieNightApi: { match: mocks.match, matchConsent: mocks.consent } }))
vi.mock('../hooks/cache', () => ({
  nightKeys: { event: (owner: number, id: number) => ['movie-nights', owner, id] },
  guardedRequest: (_client: unknown, _owner: number, _id: number, run: (context: object) => unknown) => run({}),
}))

it('waits for the generate button and offers a retry after a failed request', async () => {
  const globals = globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
  const previous = globals.IS_REACT_ACT_ENVIRONMENT
  globals.IS_REACT_ACT_ENVIRONMENT = true
  const container = document.createElement('div')
  const root = createRoot(container)
  document.body.append(container)
  const client = new QueryClient()
  let rejectRequest!: (error: Error) => void
  mocks.match.mockImplementationOnce(() => new Promise((_, reject) => { rejectRequest = reject }))
  mocks.match.mockResolvedValueOnce({ data: [], meta: { mode: 'general', explanation: 'Popular movies.' } })
  const findButton = (name: string) => Array.from(container.querySelectorAll('button')).find(button => button.textContent === name)!
  try {
    await act(async () => root.render(<QueryClientProvider client={client}><MemoryRouter>
      <GroupMovieMatch owner={1} id={4} busy={false} shortlisted={[]} />
    </MemoryRouter></QueryClientProvider>))
    expect(mocks.match).not.toHaveBeenCalled()
    await act(async () => {
      const generate = findButton('Generate suggestions')
      generate.click()
      generate.click()
    })
    expect(mocks.match).toHaveBeenCalledTimes(1)
    expect(findButton('Finding movies…').disabled).toBe(true)
    await act(async () => rejectRequest(new Error('Catalog unavailable')))
    expect(container.querySelector('[role="alert"]')).not.toBeNull()
    await act(async () => findButton('Generate suggestions').click())
    expect(mocks.match).toHaveBeenCalledTimes(2)
    expect(container.querySelector('[role="alert"]')).toBeNull()
    expect(container.textContent).toContain('No more suggestions are available for this shortlist.')
  } finally {
    await act(async () => root.unmount())
    client.clear()
    container.remove()
    globals.IS_REACT_ACT_ENVIRONMENT = previous
  }
})
