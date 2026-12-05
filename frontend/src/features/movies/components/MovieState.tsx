import type { ReactNode } from 'react'
import { Button } from '../../../components/ui/Button'
import symbol from '../../../assets/symbol.svg'

export function MovieState({ title, children, retry, compact = false }: { title: string; children: ReactNode; retry?: () => void; compact?: boolean }) {
  return <div className={compact ? 'movie-state movie-state-compact' : 'movie-state'} role={retry ? 'alert' : 'status'}>
    {compact ? <img className="state-symbol" src={symbol} alt="" /> : <span className="state-orbit" aria-hidden="true">✦</span>}
    <h2>{title}</h2><p>{children}</p>{retry && <Button onClick={retry}>Try again <span aria-hidden="true">↗</span></Button>}
  </div>
}
