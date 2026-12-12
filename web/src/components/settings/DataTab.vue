<script setup lang="ts">
// "Data": encrypted server-side backups (system administrator only; never downloadable or restorable from the
// web) and the business operation log. Rules as public/account-backup.js and the business part of account-audit.js.
import { computed, onMounted, reactive } from 'vue'
import { Archive, ClipboardList, KeyRound, RefreshCw, ShieldCheck, Trash2 } from 'lucide-vue-next'
import { api, ApiError } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import SettingsCard from './SettingsCard.vue'

// ---- backups ----
interface Backup { name: string; size?: number; created_at: string; databases?: number; tables?: number; rows?: number; files?: number; sha256?: string; verify_ok?: boolean | null }
interface BackupState { directory_ready: boolean; key_ready: boolean; free_bytes?: number | null; items: Backup[]; result?: { rows?: number } }
const backup = reactive({ shown: false, busy: false, state: null as BackupState | null, status: '', error: false })
const size = (bytes?: number | null) => (bytes == null ? '' : bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(bytes / 1024)) + ' KB')
const keyState = computed(() => {
  const s = backup.state
  if (!s) return ''
  if (!s.directory_ready) return t('备份目录尚未就绪，请联系服务器管理员创建网站目录外的备份目录。')
  if (!s.key_ready) return t('尚未生成备份密钥。生成后请通过服务器 SSH 将密钥文件复制到离线安全位置；网页不会显示密钥。')
  return t('备份密钥已就绪（保存在服务器，网页不显示）。') + (s.free_bytes != null ? ' ' + t('剩余空间：') + size(s.free_bytes) : '')
})
const request = (body?: unknown) => api<BackupState>('/backups.php', body ? { method: 'POST', body: JSON.stringify(body) } : { cache: 'no-store' }, true)
async function run(label: string, action: () => Promise<string>) {
  if (backup.busy) return
  backup.busy = true; backup.status = t(label); backup.error = false
  try { backup.status = await action() } catch (error) { backup.status = (error as Error).message; backup.error = true }
  finally { backup.busy = false; try { backup.state = await request() } catch { /* keep the last list */ } }
}
const initKey = () => run('正在生成', async () => { backup.state = await request({ action: 'init_key' }); return t('备份密钥已生成。请尽快通过 SSH 复制到离线安全位置。') })
function create() {
  if (!confirm(t('备份期间站点会短暂处于维护状态。现在开始备份？'))) return
  void run('正在备份并校验，请勿关闭页面', async () => { const d = await request({ action: 'create' }); backup.state = d; return t('备份完成并已校验：{0} 行。', [d.result?.rows]) })
}
const verify = (item: Backup) => run('正在校验', async () => { const d = await request({ action: 'verify', name: item.name }); backup.state = d; return t('校验通过：{0} 行。', [d.result?.rows]) })
function remove(item: Backup) {
  const typed = prompt(t('删除后无法恢复。请输入完整文件名确认删除：') + '\n' + item.name)
  if (typed === null) return
  void run('正在删除', async () => { backup.state = await request({ action: 'delete', name: item.name, confirm: typed.trim() }); return t('已删除。') })
}
const refresh = () => run('正在读取', async () => { backup.state = await request(); return '' })
const facts = (item: Backup) => {
  const parts = [new Date(item.created_at).toLocaleString(), size(item.size)]
  if (item.rows != null) parts.push(t('{0} 个库 / {1} 表 / {2} 行 / {3} 文件', [item.databases, item.tables, item.rows, item.files]))
  parts.push(item.verify_ok === true ? t('校验通过') : item.verify_ok === false ? t('校验失败，勿依赖') : t('未校验'))
  return parts.join(' · ')
}
function onBackupToggle(open: boolean) { if (open && !backup.state) void refresh() }

// ---- business log (loaded when opened) ----
const entityNames: Record<string, string> = { card: '寄送记录', plan: '申请', qso: 'QSO', qso_receipt: 'QSO 收卡', template: '邮件模板', settings: '设置', eqsl_proof: 'eQSL 凭证' }
const fieldNames: Record<string, string> = {
  call_sign: '呼号', sent_date: '寄出日期', address: '地址', received_date: '签收日期', return_address: '回邮地址', incoming_card_received: '来卡状态', visitor_message: '留言', status: '状态', notification: '通知邮箱',
  incoming_details: '来卡详情', recipient_name: '收件人', email: '邮箱', planned_date: '计划日期', approval: '审核', received: '收妥', replied: '已回卡', scheduled: '排期', notes: '备注', dispatched_date: '实际寄出日期',
  notice_status: '邮件状态', sync_status: '同步状态', reply_plan: '回卡安排', enabled: '开关', bilingual: '双语', eqsl_enabled: 'eQSL 开关', eqsl_notice: 'eQSL 提示', map_type: '地图类型', tile_url: '瓦片地址', attribution: '署名', show_labels: '标签', map_qso: 'QSO 地图', map_dxcc: 'DXCC 地图', map_cards: '卡片地图', show_time: '显示通联时间', search_enabled: '呼号查询', map_enabled: '网格地图', recent_count: '每页 QSO 数',
}
const kinds: Record<string, string> = { qr: '含二维码', address: '仅地址', paper: '纸卡', eqsl: 'eQSL', D: '直邮回卡', B: '卡片局回卡', create: '新增', update: '修改', delete: '删除' }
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
  if (d.count !== undefined) parts.push(t('{0} 张', [d.count]))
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
const when = (value: string) => { const date = new Date(value); return Number.isNaN(date.getTime()) ? t('时间未知') : date.toLocaleString() }

onMounted(async () => {
  try { backup.state = await request(); backup.shown = true }
  catch (error) { if (![401, 403].includes((error as ApiError).status)) { backup.shown = true; backup.status = (error as Error).message; backup.error = true } }
})
</script>

<template>
  <div class="grid gap-5">
    <div id="backupSection" :hidden="!backup.shown">
      <SettingsCard id="backupDetails" collapsible :title="t('数据备份')" :icon="Archive" @toggle="onBackupToggle">
        <p class="text-xs leading-relaxed text-muted-foreground">{{ t('在服务器上生成全站加密备份（含所有账号的数据库、图片和加密配置），生成后立即独立校验。备份保存在网站目录之外，网页不能下载，也不能从网页恢复；恢复请按《备份与恢复》文档在服务器命令行操作。备份进行期间站点会短暂显示“正在备份维护”。') }}</p>
        <p id="backupKeyState" class="flex items-start gap-2 rounded-lg bg-muted/50 px-3.5 py-2.5 text-sm empty:hidden"><KeyRound v-if="keyState" class="mt-0.5 size-4 shrink-0 text-muted-foreground" />{{ keyState }}</p>
        <div class="flex flex-wrap gap-2">
          <Button id="backupInitKey" :hidden="!backup.state || backup.state.key_ready || !backup.state.directory_ready" variant="outline" :disabled="backup.busy" @click="initKey"><KeyRound />{{ t('生成备份密钥') }}</Button>
          <Button id="backupCreate" :disabled="backup.busy || !backup.state?.key_ready || !backup.state?.directory_ready" @click="create"><Archive />{{ t('立即备份') }}</Button>
          <Button id="backupRefresh" variant="ghost" :disabled="backup.busy" @click="refresh"><RefreshCw />{{ t('刷新') }}</Button>
        </div>
        <p id="backupStatus" role="status" aria-live="polite" :class="['text-sm empty:hidden', backup.error ? 'text-destructive' : 'text-muted-foreground']">{{ backup.status }}</p>
        <div id="backupList" class="grid gap-2">
          <p v-if="backup.state && !backup.state.items?.length" class="text-xs text-muted-foreground">{{ t('还没有网页创建的备份。') }}</p>
          <div v-for="item in backup.state?.items || []" :key="item.name" class="grid gap-2 rounded-lg border px-3.5 py-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-center">
            <div class="grid min-w-0 gap-1">
              <strong class="font-mono text-sm [overflow-wrap:anywhere]">{{ item.name }}</strong>
              <div :class="['text-xs', item.verify_ok === false ? 'text-destructive' : 'text-muted-foreground']">{{ facts(item) }}</div>
              <code v-if="item.sha256" class="text-[11px] break-all text-muted-foreground">SHA-256 {{ item.sha256 }}</code>
            </div>
            <div class="flex gap-1.5">
              <Button variant="outline" size="sm" :disabled="backup.busy" @click="verify(item)"><ShieldCheck />{{ t('重新校验') }}</Button>
              <Button variant="ghost" size="sm" class="text-destructive hover:bg-destructive/10 hover:text-destructive" :disabled="backup.busy" @click="remove(item)"><Trash2 />{{ t('删除') }}</Button>
            </div>
          </div>
        </div>
      </SettingsCard>
    </div>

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
    </SettingsCard>
  </div>
</template>
