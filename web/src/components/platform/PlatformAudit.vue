<script setup lang="ts">
// Platform operation log (system administrator): filter by action and account, page through with cursors.
// Loaded only when opened. Rules as the old public/platform-audit.js. Retention period and archives: AuditRetention.
import { ref, watch } from 'vue'
import { ArrowLeft, ArrowRight, RefreshCw, ScrollText } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import type { Member } from './MemberCard.vue'
import { siteFeatureLabels } from '@/lib/site-features'
import AuditRetention, { type ArchivedItem } from '@/components/settings/AuditRetention.vue'

const props = defineProps<{ users: Member[] }>()
interface Row { id: string; actor: string; actor_name?: string; actor_callsign?: string; target: string; target_name?: string; target_callsign?: string; action: string; details?: Record<string, unknown>; created_at: string }
const open = ref(false), busy = ref(false), message = ref('')
const action = ref(''), user = ref('')
const actions = ref<Record<string, string>>({}), rows = ref<Row[]>([])
let cursors = [''], next: string | null = null, serial = 0, controller: AbortController | undefined
const page = ref(0), hasNext = ref(false)

const people: Record<string, string> = { root: '系统管理员', system: '系统' }
const fields: Record<string, string> = { status: '状态', until: '封禁截止（UTC）', enabled: '启用', days: '有效天数', permissions: '功能权限', method: '注册方式', expires_at: '到期时间（UTC）', mb: '配额（MB，0 不限，空为默认）', email_verified: '邮箱已验证', features: '站点功能', retention_days: '保留天数（0 为永久保留）', count: '条数' }
const values: Record<string, string> = { active: '已启用', pending: '待开通', banned: '已封禁', deleted: '已删除', admin: '管理员创建', public: '公开注册', invite: '邀请码注册' }
const features: Record<string, string> = { cards: '寄送记录', gallery: '收卡图库与图片', wavelog: 'Wavelog 日志', requests: '访客来卡申请', notifications: '寄卡邮件通知', map: '地图设置', address: '回邮地址设置' }
const text = (value: unknown) => (value === null ? t('长期') : typeof value === 'boolean' ? t(value ? '是' : '否') : t(values[String(value)] || String(value)))
function person(row: Row, prefix: 'actor' | 'target') {
  const id = row[prefix]
  return (people[id] && t(people[id])) || [row[`${prefix}_name`], row[`${prefix}_callsign`]].filter(Boolean).join(' · ') || id
}
const target = (row: Row) => (row.target === 'platform' ? t('全平台') : row.target.length === 64 ? t('邀请码 {0}', [row.target.slice(0, 12)]) : person(row, 'target'))
const detail = (row: Row) => Object.entries(row.details || {}).map(([key, value]) => key === 'permissions'
  ? t('功能权限：') + Object.entries(value as Record<string, boolean>).map(([name, on]) => t(features[name] || name) + ' ' + text(on)).join(t('、'))
  : key === 'features' ? t('站点功能：') + Object.entries(value as Record<string, boolean>).map(([name, on]) => t(siteFeatureLabels[name] || name) + ' ' + t(on ? '开' : '关')).join(t('、'))
  : t(fields[key] || key) + t('：') + text(value)).join(' · ')

async function load() {
  if (!open.value) return
  controller?.abort(); controller = new AbortController()
  const mine = ++serial
  busy.value = true; message.value = t('正在读取操作记录'); rows.value = []; hasNext.value = false
  try {
    const query = new URLSearchParams({ action: action.value, user: user.value, before: cursors[page.value] })
    const data = await api<{ items: Row[]; next_before: string | null; actions: Record<string, string> }>('/platform-audit.php?' + query, { signal: controller.signal, cache: 'no-store' })
    if (mine !== serial) return
    actions.value = data.actions || {}; rows.value = data.items || []; next = data.next_before; hasNext.value = !!next
    message.value = rows.value.length ? '' : t('暂无操作记录')
  } catch (error) { if (mine === serial && (error as Error).name !== 'AbortError') message.value = (error as Error).message }
  finally { if (mine === serial) busy.value = false }
}
const archived = (item: ArchivedItem) => item as unknown as Row
function reset() { cursors = ['']; page.value = 0; next = null; void load() }
function go(by: number) { if (by > 0 && next) { cursors[page.value + 1] = next; page.value++ } else if (by < 0 && page.value > 0) page.value--; else return; void load() }
watch(() => props.users, () => { if (open.value) reset() })
function onToggle(event: Event) { open.value = (event.target as HTMLDetailsElement).open; if (open.value) reset() }
</script>

<template>
  <details id="platformAudit" class="platform-audit group overflow-hidden rounded-xl border bg-card shadow-xs" :aria-busy="busy || undefined" @toggle="onToggle">
    <summary class="flex cursor-pointer list-none items-center gap-3 px-5 py-4 select-none hover:bg-muted/40 [&::-webkit-details-marker]:hidden">
      <ScrollText class="size-4.5 text-muted-foreground" /><h2 class="flex-1 text-sm font-semibold">{{ t('平台操作记录') }}</h2>
    </summary>
    <div class="grid gap-4 border-t px-5 py-5">
      <form class="audit-filters flex flex-wrap items-end gap-3" @submit.prevent="reset">
        <Field :label="t('操作类型')" for="auditAction" class="min-w-44 flex-1">
          <NativeSelect id="auditAction" v-model="action" @change="reset"><option value="">{{ t('全部操作') }}</option><option v-for="(label, key) in actions" :key="key" :value="key">{{ t(label) }}</option></NativeSelect>
        </Field>
        <Field :label="t('相关账号')" for="auditUser" class="min-w-44 flex-1">
          <NativeSelect id="auditUser" v-model="user" @change="reset">
            <option value="">{{ t('全部账号') }}</option><option value="root">{{ t('系统管理员') }}</option><option value="system">{{ t('系统') }}</option>
            <option v-for="member in users" :key="member.id" :value="member.id">{{ member.username + (member.callsign ? ' · ' + member.callsign : '') }}</option>
          </NativeSelect>
        </Field>
        <Button type="submit" variant="outline"><RefreshCw />{{ t('刷新记录') }}</Button>
      </form>
      <p id="auditStatus" role="status" class="text-sm text-muted-foreground empty:hidden">{{ message }}</p>
      <ol id="auditRows" class="audit-rows grid divide-y rounded-lg border empty:hidden">
        <li v-for="row in rows" :key="row.id" class="grid gap-1 px-3.5 py-3 text-sm">
          <div class="flex flex-wrap items-baseline justify-between gap-x-3"><strong class="font-medium">{{ t(actions[row.action] || row.action) }}</strong><time :datetime="row.created_at.replace(' ', 'T') + 'Z'" class="text-xs text-muted-foreground tabular-nums">{{ row.created_at }} UTC</time></div>
          <p class="text-xs text-muted-foreground [overflow-wrap:anywhere]">{{ t('操作人：{0} · 对象：{1}', [person(row, 'actor'), target(row)]) }}</p>
          <p v-if="detail(row)" class="text-xs [overflow-wrap:anywhere]">{{ detail(row) }}</p>
        </li>
      </ol>
      <div class="flex items-center justify-center gap-3">
        <Button id="auditPrevious" variant="outline" size="sm" :disabled="busy || page === 0" @click="go(-1)"><ArrowLeft />{{ t('上一页') }}</Button>
        <span id="auditPage" class="text-sm text-muted-foreground tabular-nums">{{ busy ? '' : t('第 {0} 页', [page + 1]) }}</span>
        <Button id="auditNext" variant="outline" size="sm" :disabled="busy || !hasNext" @click="go(1)">{{ t('下一页') }}<ArrowRight /></Button>
      </div>
      <AuditRetention log="platform" id-prefix="platformAudit" :active="open" :filters="{ action, user }" @changed="reset">
        <template #row="{ item, actions: labels }">
          <div class="grid gap-1 px-3.5 py-3 text-sm">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3"><strong class="font-medium">{{ t(labels[item.action] || item.action) }}</strong><time :datetime="item.created_at.replace(' ', 'T') + 'Z'" class="text-xs text-muted-foreground tabular-nums">{{ item.created_at }} UTC</time></div>
            <p class="text-xs text-muted-foreground [overflow-wrap:anywhere]">{{ t('操作人：{0} · 对象：{1}', [person(archived(item), 'actor'), target(archived(item))]) }}</p>
            <p v-if="detail(archived(item))" class="text-xs [overflow-wrap:anywhere]">{{ detail(archived(item)) }}</p>
          </div>
        </template>
      </AuditRetention>
    </div>
  </details>
</template>
