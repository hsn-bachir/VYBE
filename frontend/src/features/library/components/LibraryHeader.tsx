import { SecondaryNavigation } from '../../../components/navigation/SecondaryNavigation'
import '../library.css'

export function LibraryHeader() {
  return <>
    <div className="hub-heading"><h1>My Library<span className="accent-period">.</span></h1><p>Manage saved films and your own collections.</p></div>
    <SecondaryNavigation label="Personal library" items={[
      { to: '/library', label: 'Overview' }, { to: '/library/watchlist', label: 'Watchlist' },
      { to: '/library/watched', label: 'Watched' }, { to: '/library/collections', label: 'Personal Collections', includeChildren: true },
    ]} />
  </>
}
