<script setup lang="ts">
// One member station: status, contact, image quota, Wavelog sharing, approve / ban / delete, feature permissions
// and the right to create invite codes. Every change goes through `act` (the page reloads the list afterwards).
import { computed, ref } from 'vue'
import { Ban, CheckCircle2, HardDrive, Link2, ShieldOff, Trash2, UserRound } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Input from '@/components/ui/Input.vue'
import DateTimeParts from '@/components/DateTimeParts.vue'

export interface Member {
  id: string; username: string; callsign?: string; email?: string; email_verified_at?: string | null; status: string; ban_until?: string | null
  permissions: Record<string, boolean>; can_invite: number | string | boolean; storage_quota_mb?: number | null; storage_estimate_bytes?: number | null
}
const props = defineProps<{ user: Member; features: Record<string, string>; defaultQuota: number; act: (data: Record<string, unknown>) => Promise<unknown>; note: (text: string) => void }>()

const names: Record<string, string> = { pending: '待审核', provisioning: '开通未完成', active: '已启用', disabled: '已停用', banned: '已封禁', deleted: '已删除' }
const tone = computed(() => (({ active: 'success', pending: 'warning', provisioning: 'warning', banned: 'danger', disabled: 'neutral', deleted: 'neutral' } as const)[props.user.status as 'active'] || 'neutral'))
const deleted = computed(() => props.user.status === 'deleted')
const mb = (bytes: number) => (bytes / 1048576).toFixed(1) + ' MB'
const limit = computed(() => props.user.storage_quota_mb ?? props.defaultQuota)
const usage = computed(() => (props.user.storage_estimate_bytes == null ? t('尚未开通，暂无用量')
  : limit.value > 0 ? t('约已用 {0} / {1} MB', [mb(props.user.storage_estimate_bytes), limit.value]) : t('约已用 {0} / 不限', [mb(props.user.storage_estimate_bytes)])))

const quota = ref(props.user.storage_quota_mb == null ? '' : String(props.user.storage_quota_mb))
const until = ref(''), stations = ref(''), sharing = ref(false)

function confirmed(label: string) { return confirm(t('确认{0}？', [t(label)])) }
function remove() {
  const value = prompt(t('删除后无法登录，业务数据保留。请输入账号名称确认：{0}', [props.user.username]))
  if (value !== null) void props.act({ action: 'delete_user', id: props.user.id, confirm_username: value })
}
function longBan() {
  const active = props.user.status === 'active'
  if (active && !confirmed('长期封禁')) return
  void props.act({ action: active ? 'ban' : 'enable', id: props.user.id })
}
function tempBan() { if (confirm(t('确认临时封禁 {0}？', [props.user.username]))) void props.act({ action: 'ban', id: props.user.id, until: until.value.replace(' ', 'T') }) }
// The page redraws every card from the server after each action, so a refused change flips back by itself.
const permission = (event: Event, key: string) => props.act({ action: 'permissions', id: props.user.id, permissions: { [key]: (event.target as HTMLInputElement).checked } })
const grantInvite = (event: Event) => props.act({ action: 'grant_invite', id: props.user.id, enabled: (event.target as HTMLInputElement).checked })
async function share() {
  if (!confirm(t('将覆盖 {0} 的对接设置，仅授权所填台站。确认？', [props.user.username]))) return
  sharing.value = true
  try { await api('/integration.php', { method: 'POST', body: JSON.stringify({ action: 'share', owner: props.user.id, station_ids: stations.value }) }); props.note(t('授权已同步')) }
  catch (error) { props.note((error as Error).message) }
  finally { sharing.value = false }
}
const sub = 'grid content-start gap-2 rounded-lg border bg-muted/30 p-3'
const caption = 'text-xs font-medium text-muted-foreground'
</script>

<template>
  <section class="grid gap-4 rounded-xl border bg-card p-4 shadow-xs sm:p-5">
    <header class="flex flex-wrap items-start gap-3">
      <span class="grid size-10 shrink-0 place-items-center rounded-full bg-primary/10 text-primary"><UserRound class="size-5" /></span>
      <div class="min-w-0 flex-1">
        <h3 class="flex flex-wrap items-center gap-2 font-semibold">
          <span class="[overflow-wrap:anywhere]">{{ user.username }}</span>
          <Badge :tone="tone">{{ t(names[user.status] || user.status) }}</Badge>
        </h3>
        <p class="mt-0.5 text-sm text-muted-foreground [overflow-wrap:anywhere]">{{ (user.callsign || t('未填写呼号')) + (user.ban_until ? ' · ' + t('封禁至 {0} UTC', [user.ban_until]) : '') }}</p>
        <p class="platform-email text-xs text-muted-foreground [overflow-wrap:anywhere]">{{ user.email ? user.email + ' · ' + t(user.email_verified_at ? '注册时已验证邮箱' : '邮箱未验证') : t('未填写邮箱') }}</p>
      </div>
    </header>

    <template v-if="!deleted">
      <div class="grid gap-3 md:grid-cols-2">
        <form :class="sub" @submit.prevent="act({ action: 'quota', id: user.id, mb: quota === '' ? null : Number(quota) })">
          <span :class="[caption, 'flex items-center gap-1.5']"><HardDrive class="size-3.5" />{{ t('图片存储配额（MB，留空用默认，0 不限）') }}</span>
          <div class="flex gap-2">
            <Input v-model="quota" type="number" min="0" max="1048576" step="1" :placeholder="t('默认 {0}', [defaultQuota])" :aria-label="t('图片存储配额（MB，留空用默认，0 不限）')" class="h-9" />
            <Button type="submit" variant="outline" size="sm" class="h-9">{{ t('保存配额') }}</Button>
          </div>
          <small class="text-xs text-muted-foreground">{{ usage }}</small>
        </form>

        <form :class="sub" @submit.prevent="share">
          <span :class="[caption, 'flex items-center gap-1.5']"><Link2 class="size-3.5" />{{ t('授权台站编号') }}</span>
          <div class="flex gap-2">
            <Input v-model="stations" required :aria-label="t('授权台站编号')" class="h-9" />
            <Button type="submit" variant="outline" size="sm" class="h-9" :disabled="sharing">{{ t('同步主管理员 Wavelog') }}</Button>
          </div>
          <a :href="`/integration?owner=${encodeURIComponent(user.id)}`" class="text-xs font-medium text-primary hover:underline">{{ t('覆盖 Wavelog 配置') }}</a>
        </form>
      </div>

      <div class="grid gap-3 md:grid-cols-2">
        <fieldset :class="sub">
          <legend class="sr-only">{{ t('功能使用权限') }}</legend>
          <span :class="caption" aria-hidden="true">{{ t('功能使用权限') }}</span>
          <div class="grid gap-1.5 sm:grid-cols-2">
            <label v-for="(name, key) in features" :key="key" class="flex items-center gap-2 text-sm">
              <input type="checkbox" class="size-4 accent-primary" :checked="user.permissions[key] !== false" @change="permission($event, String(key))">{{ t(name) }}
            </label>
          </div>
        </fieldset>
        <div :class="sub">
          <span :class="caption">{{ t('账号状态') }}</span>
          <label class="flex items-center gap-2 text-sm"><input type="checkbox" class="size-4 accent-primary" :checked="!!Number(user.can_invite)" @change="grantInvite">{{ t('允许创建邀请码') }}</label>
          <div class="flex flex-wrap gap-2">
            <Button v-if="['pending', 'provisioning'].includes(user.status)" size="sm" @click="act({ action: 'approve', id: user.id })"><CheckCircle2 />{{ t('审核并开通') }}</Button>
            <Button v-else variant="outline" size="sm" @click="longBan"><component :is="user.status === 'active' ? Ban : ShieldOff" />{{ t(user.status === 'active' ? '长期封禁' : '解除封禁') }}</Button>
            <Button variant="ghost" size="sm" class="text-destructive hover:bg-destructive/10 hover:text-destructive" @click="remove"><Trash2 />{{ t('删除账号') }}</Button>
          </div>
          <form class="flex flex-wrap items-end gap-2" @submit.prevent="tempBan">
            <div class="grid min-w-0 flex-1 gap-1 text-xs text-muted-foreground">{{ t('临时封禁截止（UTC）') }}<DateTimeParts :id-prefix="`banUntil_${user.id.slice(0, 8)}`" v-model="until" required /></div>
            <Button type="submit" variant="outline" size="sm" class="h-9">{{ t('临时封禁') }}</Button>
          </form>
        </div>
      </div>
    </template>
  </section>
</template>
