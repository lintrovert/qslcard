// 系统设置 → 站点功能: the site-wide switches (backend/lib/site-features.php), grouped as the tab shows them. Labels
// are also used by the platform log and by the notes other settings show when a feature is off for the whole site.
import { site, siteLoaded } from './site'

export type SiteFeature = 'requests' | 'eqsl' | 'public_log' | 'gallery' | 'widgets' | 'notifications' | 'receipt_alerts' | 'wavelog_sync' | 'registration' | 'invites'
export interface SiteFeatureInfo { key: SiteFeature; label: string; text: string }

export const siteFeatureGroups: { title: string; items: SiteFeatureInfo[] }[] = [
  { title: '访客与公开页面', items: [
    { key: 'requests', label: '访客来卡申请', text: '访客可在申请页为自己申请 QSL 卡（含 Eyeball 卡）。关闭后申请页和 QSL 申请控件暂停，已收到的申请照常处理。' },
    { key: 'eqsl', label: 'eQSL 卡申请', text: '访客申请时可选择 eQSL 并上传发卡凭证；各账号仍需在自己的来卡申请设置中开启。' },
    { key: 'public_log', label: '公开日志', text: '允许各账号开放自己的公开日志（通联日志）；关闭会立即关闭所有公开日志和 QSO 日志控件。' },
    { key: 'gallery', label: '公开收卡图库', text: '系统管理员自己站点的公开收卡图库，与“收到的 QSL”页上的“开放公开图库”是同一个开关。' },
    { key: 'widgets', label: '外站控件', text: 'QSL 申请、QSO 日志和电台状态控件可嵌入 QRZ.com 等外站；关闭后所有控件只显示“已关闭”。' },
  ] },
  { title: '邮件', items: [
    { key: 'notifications', label: '寄卡邮件通知', text: '卡片寄出后给对方发邮件通知。关闭后不再发送，手动发送也不行。' },
    { key: 'receipt_alerts', label: '签收提醒', text: '对方扫码确认收到卡片时，邮件提醒卡片主人。关闭后不再发送。' },
  ] },
  { title: '同步', items: [
    { key: 'wavelog_sync', label: 'Wavelog 实时同步', text: '约每分钟自动与 Wavelog 同步一次。关闭后只在点“刷新”时同步，本站的修改会在下次同步时写入。' },
  ] },
  { title: '注册', items: [
    { key: 'registration', label: '开放注册', text: '任何人都可以在注册页申请账号，需系统管理员审核。' },
    { key: 'invites', label: '邀请码', text: '可以用邀请码注册（免审核），有邀请权限的成员可以生成邀请码。' },
  ] },
]

export const siteFeatureLabels: Record<string, string> = Object.fromEntries(siteFeatureGroups.flatMap(group => group.items.map(item => [item.key, item.label])))

/** True once the site says this feature is switched off for the whole site (never while unknown). */
export const siteFeatureOff = (key: SiteFeature) => siteLoaded.value && site.site_features?.[key] === false
