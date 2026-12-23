// 系统设置 → 站点功能: the site-wide switches (backend/lib/site-features.php), grouped as the tab shows them. Labels
// are also used by the platform log and by the notes other settings show when a feature is off for the whole site.
import { site, siteLoaded } from './site'

export type SiteFeature = 'requests' | 'eqsl' | 'public_log' | 'gallery' | 'widgets' | 'notifications' | 'receipt_alerts' | 'card_scan' | 'registration' | 'invites'
export interface SiteFeatureInfo { key: SiteFeature; label: string; text: string }

export const siteFeatureGroups: { title: string; items: SiteFeatureInfo[] }[] = [
  { title: '访客与公开页面', items: [
    { key: 'requests', label: '访客来卡申请', text: '访客可在申请页申请 QSL 卡（含 Eyeball 卡）。关闭后，申请页和 QSL 申请控件暂停，已收到的申请照常处理。' },
    { key: 'eqsl', label: 'eQSL 卡申请', text: '访客申请时可选择 eQSL 并上传发卡凭证；各账号仍需在来卡申请设置中单独开启。' },
    { key: 'public_log', label: '公开日志', text: '允许各账号开放公开日志；关闭后立即停用所有公开日志和 QSO 日志控件。' },
    { key: 'gallery', label: '公开收卡图库', text: '系统管理员站点的公开收卡图库，与“收到的 QSL”页的“开放公开图库”为同一开关。' },
    { key: 'widgets', label: '外站控件', text: 'QSL 申请和 QSO 日志控件可嵌入 QRZ.com 等外部网站；关闭后两个控件仅显示“已关闭”。' },
  ] },
  { title: '邮件', items: [
    { key: 'notifications', label: '寄卡邮件通知', text: '卡片寄出后向对方发送邮件通知。关闭后，自动发送和手动发送均停用。' },
    { key: 'receipt_alerts', label: '签收提醒', text: '对方扫码签收后，向卡片所有者发送邮件提醒。关闭后不再发送。' },
  ] },
  { title: '收卡', items: [
    { key: 'card_scan', label: '拍照录卡', text: '拍摄收到的 QSL 卡，由各账号配置的识别服务读取卡面内容，与日志核对后登记收卡。关闭后不再调用识别服务。' },
  ] },
  { title: '注册', items: [
    { key: 'registration', label: '开放注册', text: '任何人均可在注册页申请账号，需经系统管理员审核。' },
    { key: 'invites', label: '邀请码', text: '允许使用邀请码注册（免审核）；具有邀请权限的成员可生成邀请码。' },
  ] },
]

export const siteFeatureLabels: Record<string, string> = Object.fromEntries(siteFeatureGroups.flatMap(group => group.items.map(item => [item.key, item.label])))

/** True once the site says this feature is switched off for the whole site (never while unknown). */
export const siteFeatureOff = (key: SiteFeature) => siteLoaded.value && site.site_features?.[key] === false
