<script setup lang="ts">
// 用户设置 → 数据: the business operation log of this account (loaded when opened), with its retention period and
// archives (AuditRetention). The site-wide encrypted backups
// are in 系统设置 → 数据备份 (BackupCard).
import { reactive } from 'vue'
import { ClipboardList, RefreshCw } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import SettingsCard from './SettingsCard.vue'
import AuditRetention, { type ArchivedItem } from './AuditRetention.vue'

// ---- business log (loaded when opened) ----
const entityNames: Record<string, string> = { card: '寄送记录', plan: '申请', qso: 'QSO', qso_receipt: 'QSO 收卡', template: '邮件模板', settings: '设置', eqsl_proof: 'eQSL 凭证' }
const fieldNames: Record<string, string> = {
  call_sign: '呼号', sent_date: '寄出日期', address: '地址', received_date: '签收日期', return_address: '回邮地址', incoming_card_received: '来卡状态', visitor_message: '留言', status: '状态', notification: '通知邮箱',
  incoming_details: '来卡详情', recipient_name: '收件人', email: '邮箱', planned_date: '计划日期', approval: '审核', received: '收妥', replied: '已回卡', scheduled: '排期', notes: '备注', dispatched_date: '实际寄出日期',
  notice_status: '邮件状态', sync_status: '同步状态', reply_plan: '回卡安排', enabled: '开关', bilingual: '双语', eqsl_enabled: 'eQSL 开关', eqsl_notice: 'eQSL 提示', map_type: '地图类型', tile_url: '瓦片地址', attribution: '署名', show_labels: '标签', map_qso: 'QSO 地图', map_dxcc: 'DXCC 地图', map_cards: '卡片地图', use_site_map: '使用站点地图', own_mailbox: '发信邮箱', auth_type: '登录方式', oauth: '账号授权', oauth_google: 'Google OAuth 应用', oauth_microsoft: 'Microsoft OAuth 应用', transport: '发信方式', from_address: '发件人邮箱', provider: '邮箱服务商', host: 'SMTP 服务器', port: '端口', encryption: '加密方式', username: '账号', password: '密码', from_name: '发件人名称', retention_days: '保留期', show_time: '显示通联时间', search_enabled: '呼号查询', map_enabled: '网格地图', recent_count: '每页 QSO 数',
}
const kinds: Record<string, string> = { qr: '含二维码', address: '仅地址', bundle_one: '一张卡列出全部 QSO', bundle_each: '每个 QSO 一张卡', paper: '纸卡', eqsl: 'eQSL', D: '直邮回卡', B: '卡片局回卡', create: '新增', update: '修改', delete: '删除',
  requests: '来卡申请', request_previews: '来卡申请查询', confirm: '访客扫码签收', eqsl_upload: 'eQSL 凭证图片', request_alert: '新申请提醒（发给本站）', registration_code: '注册验证码' }
// QSO fields, labelled as in the LogBook editor
const qsoFieldNames: Record<string, string> = {
  station_id: '台站', call: '呼号', time_on: '通联时间（UTC）', band: '波段', freq_hz: '频率（MHz）', freq_rx_hz: '接收频率（MHz）', mode: '模式', submode: '子模式', rst_sent: '发出信号报告',
  rst_rcvd: '收到信号报告', gridsquare: '对方网格', tx_pwr: '发射功率（W）', name: '对方姓名', qth: '对方 QTH', comment: '备注', notes: '笔记',
}
interface AuditItem { id: string; actor?: string; entity: string; entity_id?: string; action: string; details?: { record_no?: string; call_sign?: string; fields?: string[]; count?: number; kind?: string; received?: boolean; sent_date?: string; status?: string }; created_at: string }
const audit = reactive({ open: false, busy: false, entity: '', cursor: null as string | null, items: [] as AuditItem[], actions: {} as Record<string, string>, message: '' })
const field = (name: string, entity = '') => (entity === 'qso' && qsoFieldNames[name] && t(qsoFieldNames[name])) || (fieldNames[name] && t(fieldNames[name])) || (/^(subject|body)_(zh|en|ja|fr|ru)$/.test(name) ? t(name.startsWith('subject') ? '主题' : '正文') + '·' + name.slice(-2) : name)
function describe(item: AuditItem) {
  const d = item.details || {}, parts: string[] = []
  const target = [d.record_no, d.call_sign].filter(Boolean).join(' ')
  if (target) parts.push(target); else if (item.entity_id) parts.push(t(entityNames[item.entity] || item.entity) + ' #' + item.entity_id)
  if (Array.isArray(d.fields)) parts.push(d.fields.length ? t('修改：') + d.fields.map(name => field(name, item.entity)).join(t('、')) : t('无字段变化'))
  if (d.count !== undefined) parts.push(item.action === 'audit_archive' ? t('{0} 条', [d.count]) : item.action === 'plan_delete' ? t('Wavelog 申请 {0} 条', [d.count])
    : String(d.kind || '').startsWith('bundle_') ? t('一并发卡 {0} 个 QSO', [d.count]) : t('{0} 张', [d.count]))
  if (d.kind) parts.push(t(kinds[d.kind] || d.kind))
  if (d.received !== undefined) parts.push(t(d.received ? '已收到' : '未收到'))
  if (d.sent_date) parts.push(t('寄出 {0}', [d.sent_date]))
  if (d.status && !Array.isArray(d.fields)) parts.push(t('状态 {0}', [d.status]))
  return parts.join(' · ') + (item.actor ? ' · ' + (item.actor === 'visitor' ? t('访客') : item.actor) : '')
}
async function loadAudit(reset: boolean) {
  if (audit.busy) return
  audit.busy = true; audit.message = t('正在读取')
  if (reset) { audit.cursor = null; audit.items = [] }
  try {
    const query = new URLSearchParams()
    if (audit.entity) query.set('entity', audit.entity)
    if (!reset && audit.cursor) query.set('before', audit.cursor)
    const data = await api<{ items: AuditItem[]; next_before: string | null; actions?: Record<string, string> }>('/business-audit.php' + (query.toString() ? '?' + query : ''), { cache: 'no-store' })
    if (!Array.isArray(data?.items)) throw new Error(t('操作记录响应无效。'))
    audit.actions = data.actions || audit.actions
    audit.items = [...audit.items, ...data.items]; audit.cursor = data.next_before
    audit.message = audit.items.length ? '' : t('暂无业务操作记录。')
  } catch (error) { audit.message = (error as Error).message }
  finally { audit.busy = false }
}
const archived = (item: ArchivedItem) => item as unknown as AuditItem
const when = (value: string) => { const date = new Date(value); return Number.isNaN(date.getTime()) ? t('时间未知') : date.toLocaleString() }

</script>

<template>
  <div class="grid gap-5">
    <SettingsCard id="businessAuditDetails" collapsible :title="t('业务操作记录')" :description="t('记录寄送、申请、收卡、图片、邮件模板和设置的变更：谁、何时、对哪条记录、改了哪些字段。不记录地址、邮箱和留言内容。')" :icon="ClipboardList" @toggle="open => { audit.open = open; if (open) loadAudit(true) }">
      <div class="flex flex-wrap items-end gap-2">
        <Field :label="t('类别')" for="businessAuditEntity" class="min-w-44">
          <NativeSelect id="businessAuditEntity" v-model="audit.entity" :disabled="audit.busy" @change="loadAudit(true)">
            <option value="">{{ t('全部') }}</option><option value="card">{{ t('寄送记录') }}</option><option value="plan">{{ t('申请与回卡') }}</option><option value="qso">{{ t('QSO 收卡') }}</option><option value="template">{{ t('邮件模板') }}</option><option value="settings">{{ t('设置') }}</option>
          </NativeSelect>
        </Field>
        <Button id="businessAuditRefresh" variant="ghost" :disabled="audit.busy" @click="loadAudit(true)"><RefreshCw />{{ t('刷新记录') }}</Button>
      </div>
      <p id="businessAuditStatus" role="status" aria-live="polite" class="text-sm text-muted-foreground empty:hidden">{{ audit.message }}</p>
      <div id="businessAuditList" class="grid divide-y rounded-lg border empty:hidden">
        <div v-for="item in audit.items" :key="item.id" class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 px-3.5 py-2.5 text-sm">
          <div class="min-w-0 flex-1 [overflow-wrap:anywhere]"><strong class="font-medium">{{ t(audit.actions[item.action] || item.action) }}</strong><span class="text-muted-foreground">{{ ' ' + describe(item) }}</span></div>
          <time class="text-xs text-muted-foreground tabular-nums">{{ when(item.created_at) }}</time>
        </div>
      </div>
      <div><Button id="businessAuditMore" :hidden="!audit.cursor" variant="outline" size="sm" :disabled="audit.busy" @click="loadAudit(false)">{{ t('加载更早记录') }}</Button></div>
      <AuditRetention log="business" id-prefix="businessAudit" :active="audit.open" :filters="{ entity: audit.entity }" @changed="loadAudit(true)">
        <template #row="{ item, actions }">
          <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1 px-3.5 py-2.5 text-sm">
            <div class="min-w-0 flex-1 [overflow-wrap:anywhere]"><strong class="font-medium">{{ t(actions[item.action] || item.action) }}</strong><span class="text-muted-foreground">{{ ' ' + describe(archived(item)) }}</span></div>
            <time class="text-xs text-muted-foreground tabular-nums">{{ when(item.created_at) }}</time>
          </div>
        </template>
      </AuditRetention>
    </SettingsCard>
  </div>
</template>
