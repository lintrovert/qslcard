// Main navigation in titled sections. `spa` entries are Vue pages (client routing); the rest are ordinary links.
// `feature` hides an entry while the site reports that feature as unavailable; a section whose entries are all hidden
// is left out with its title. `children` makes a collapsible group (its own href is only a key); the group is shown while
// one of its entries is.
import { FileText, Globe2, House, Image, Inbox, Map, MapPin, MapPinned, Radio, Send, ServerCog, UserCog, type LucideIcon } from 'lucide-vue-next'

// `admin`: only for the system administrator (系统设置)
export interface NavEntry { href: string; label: string; icon: LucideIcon; feature?: 'wavelog' | 'requests'; spa?: boolean; also?: string[]; admin?: boolean; children?: NavEntry[] }
export type NavSectionKey = 'home' | 'cards' | 'log' | 'requests' | 'system'
export interface NavSection { key: NavSectionKey; title: string; entries: NavEntry[] }

const sections: NavSection[] = [
  // the home page stands alone above the titled sections
  { key: 'home', title: '', entries: [{ href: '/', label: '首页', icon: House, spa: true, also: ['/index.html'] }] },
  { key: 'cards', title: 'QSL 卡片', entries: [
    { href: '/shipments', label: '卡片寄送', icon: Send, spa: true, also: ['/reply-plans'] },
    { href: '/received', label: '收到的 QSL', icon: Image, spa: true },
  ] },
  { key: 'log', title: '通联日志', entries: [
    { href: '/logbook', label: 'LogBook', icon: Radio, feature: 'wavelog', spa: true, also: ['/qso-receipt', '/wavelog'] },
    { href: '#maps', label: '地图', icon: Map, children: [
      { href: '/qso-map', label: 'QSO 地图', icon: MapPinned, feature: 'wavelog', spa: true },
      { href: '/dxcc', label: 'DXCC 地图', icon: Globe2, feature: 'wavelog', spa: true },
      { href: '/card-map', label: '卡片地图', icon: MapPin, spa: true },
    ] },
  ] },
  { key: 'requests', title: '访客申请', entries: [
    { href: '/request', label: '来卡申请', icon: FileText, feature: 'requests' },
    { href: '/eqsl', label: 'eQSL卡申请凭证', icon: Inbox, feature: 'requests', spa: true },
  ] },
  // 用户设置: this account's own settings (mail templates included); 系统设置: accounts, permissions and site-wide matters
  { key: 'system', title: '设置', entries: [
    { href: '/account', label: '用户设置', icon: UserCog, spa: true, also: ['/integration', '/notifications'] },
    { href: '/system', label: '系统设置', icon: ServerCog, spa: true, admin: true, also: ['/platform'] },
  ] },
]
export const navSections = sections
