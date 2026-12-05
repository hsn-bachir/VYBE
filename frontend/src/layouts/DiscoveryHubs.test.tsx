import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { renderToStaticMarkup } from 'react-dom/server'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { expect, it } from 'vitest'
import { authKey } from '../features/auth/hooks/useAuth'
import { postAuthPath } from '../features/auth/guards/access'
import { DiscoverHub, DiscoverLocationView } from './DiscoveryHubs'

it.each(['weather', 'cinemas'] as const)('keeps the %s tab selected for guests and renders the protected content only for verified sessions', kind => {
  const client = new QueryClient()
  const render = () => renderToStaticMarkup(<QueryClientProvider client={client}>
    <MemoryRouter initialEntries={['/discover/' + kind]}><Routes><Route path="/discover" element={<DiscoverHub />}><Route path={kind} element={<DiscoverLocationView kind={kind}>
      <p>Protected location panel</p>
    </DiscoverLocationView>} /></Route></Routes></MemoryRouter>
  </QueryClientProvider>)
  client.setQueryData(authKey, null)
  const preview = render()
  const label = kind === 'weather' ? 'Weather Picks' : 'Nearby Cinemas'
  expect(preview).toContain('<h1 id="discover-title">Find your next')
  expect(preview.match(/id="discover-title"/g)).toHaveLength(1)
  expect(preview).toMatch(new RegExp('aria-current="page"[^>]*>' + label))
  expect(preview).toContain('href="/login"')
  expect(preview).not.toContain('Protected location panel')
  client.setQueryData(authKey, { id: 7, email_verified_at: '2026-01-01' })
  expect(render()).toContain('Protected location panel')
})

it('keeps a safe Discover destination through the sign-in guard', () => {
  expect(postAuthPath('/discover/cinemas?source=preview#map')).toBe('/discover/cinemas?source=preview#map')
  expect(postAuthPath('/discover/weather')).toBe('/discover/weather')
  for (const value of ['https://example.test', '//example.test', '/a/..//example.test', '/\\example.test', '/auth/social/username', '/a/../login']) {
    expect(postAuthPath(value)).toBe('/')
  }
})
