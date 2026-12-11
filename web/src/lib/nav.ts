// Main navigation in titled sections. `spa` entries are Vue pages (client routing); the rest are ordinary links.
// `feature` hides an entry while the site reports that feature as unavailable; a section whose entries are all hidden
// is left out with its title. `children` makes a collapsible group (its own href is only a key); the group is shown while
// one of its entries is.
import { FileText, Globe2, Image, Inbox, Mail, Map, MapPin, MapPinned, Radio, Send, Settings, Users, type LucideIcon } from 'lucide-vue-next'

export interface NavEntry { href: string; label: string; icon: LucideIcon; feature?: 'wavelog' | 'requests'; spa?: boolean; also?: string[]; children?: NavEntry[] }
export type NavSectionKey = 'cards' | 'log' | 'requests' | 'system'
export interface NavSection { key: NavSectionKey; title: string; entries: NavEntry[] }

const sections: NavSection[] = [
  { key: 'cards', title: 'QSL 卡片', entries: [
    { href: '/shipments', label: '卡片寄送', icon: Send, spa: true, also: ['/reply-plans', '/'] },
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
  { key: 'system', title: '系统管理', entries: [
    { href: '/account', label: '设置', icon: Settings, spa: true, also: ['/integration'] },
    { href: '/notifications', label: '邮件模板', icon: Mail, spa: true },
    { href: '/platform', label: '账号平台', icon: Users, spa: true },
  ] },
]
export const navSections = sections
