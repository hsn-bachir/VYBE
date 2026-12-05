import type { CSSProperties, ReactNode } from 'react'
import SpotlightCard from '../../../components/react-bits/SpotlightCard'
import '../discover.css'

export function DiscoverSearchPanel({ children, caption, label, className = '' }: {
  children: ReactNode; caption: string; label: string; className?: string
}) {
  return <SpotlightCard className={`discover-search-panel ${className}`.trim()} spotlightColor="var(--color-primary)" style={{ '--spotlight-card-surface': 'var(--color-surface)', '--spotlight-card-border': 'var(--color-border)', '--spotlight-card-shadow': 'none' } as CSSProperties}>
    <div className="search-panel-caption"><span>{caption}</span><span>{label}</span></div>
    {children}
  </SpotlightCard>
}
