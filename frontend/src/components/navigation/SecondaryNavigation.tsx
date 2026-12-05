import { NavLink } from 'react-router-dom'

export function SecondaryNavigation({ label, items, variant = 'page' }: { label: string; items: { to: string; label: string; includeChildren?: boolean }[]; variant?: 'page' | 'scope' }) {
  return <nav className="secondary-navigation" data-variant={variant} aria-label={label}>
    {items.map(item => <NavLink key={item.to} to={item.to} end={!item.includeChildren}>{item.label}</NavLink>)}
  </nav>
}
