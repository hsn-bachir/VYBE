import { useCallback, useLayoutEffect, useRef, type ReactNode } from 'react'
import { NavLink, useLocation } from 'react-router-dom'

// The indicator belongs to the persistent navigation, not to the selected link.
export function SlidingNavigation({ label, children, className = 'secondary-navigation', variant = 'page' }: {
  label: string; children: ReactNode; className?: string; variant?: 'page' | 'scope' | 'chips'
}) {
  const location = useLocation()
  const nav = useRef<HTMLElement>(null)
  const indicator = useRef<HTMLSpanElement>(null)
  const position = useCallback((snap = false) => {
    const bar = nav.current
    const line = indicator.current
    if (!bar || !line) return
    const active = bar.querySelector<HTMLAnchorElement>(':scope > a[aria-current="page"]')
    if (!active || !active.offsetWidth) {
      delete bar.dataset.indicatorReady
      line.style.opacity = '0'
      return
    }
    const height = variant === 'page' ? 2 : active.offsetHeight
    const y = active.offsetTop + (variant === 'page' ? active.offsetHeight - height : 0)
    const transform = `translate(${active.offsetLeft}px, ${y}px)`
    const width = `${active.offsetWidth}px`
    const lineHeight = `${height}px`
    if (line.style.transform === transform && line.style.width === width && line.style.height === lineHeight && bar.dataset.indicatorReady) return
    if (snap || !bar.dataset.indicatorReady) line.dataset.snap = 'true'
    line.style.transform = transform
    line.style.width = width
    line.style.height = lineHeight
    line.style.opacity = '1'
    bar.dataset.indicatorReady = 'true'
    if (line.dataset.snap) {
      line.getBoundingClientRect()
      delete line.dataset.snap
    }
  }, [variant])

  useLayoutEffect(() => { position() }, [location.pathname, location.search, children, position])
  useLayoutEffect(() => {
    const bar = nav.current
    if (!bar) return
    const resize = () => position(true)
    if (typeof ResizeObserver === 'undefined') {
      window.addEventListener('resize', resize)
      return () => window.removeEventListener('resize', resize)
    }
    const observer = new ResizeObserver(resize)
    observer.observe(bar)
    bar.querySelectorAll('a').forEach(link => observer.observe(link))
    return () => observer.disconnect()
  }, [position])

  return <nav ref={nav} className={`${className} sliding-navigation`} data-variant={variant} aria-label={label}>
    <span ref={indicator} className="sliding-nav-indicator" aria-hidden="true" />
    {children}
  </nav>
}

export function SecondaryNavigation({ label, items, variant = 'page' }: { label: string; items: { to: string; label: string; includeChildren?: boolean }[]; variant?: 'page' | 'scope' }) {
  return <SlidingNavigation label={label} variant={variant}>
    {items.map(item => <NavLink key={item.to} to={item.to} end={!item.includeChildren}>{item.label}</NavLink>)}
  </SlidingNavigation>
}
