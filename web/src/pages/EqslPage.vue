<script setup lang="ts">
// eQSL card proofs sent with QSL requests: check the visitor's proof image, then confirm it — that marks the eQSL
// card received on the QSO in this site's log and moves the paper reply card into "Card shipping". A proof can be deleted.
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { toast } from 'vue-sonner'
import { CheckCircle2, Image as ImageIcon, Inbox, Mail, Radio, Send, Trash2 } from 'lucide-vue-next'
import { api, blob } from '@/lib/api'
import { t } from '@/lib/i18n'
import { today } from '@/lib/records'
import { site, siteLoaded } from '@/lib/site'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import DateParts from '@/components/DateParts.vue'
import DeleteDialog from '@/components/DeleteDialog.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'

interface Proof {
  id: number; callsign: string; qso_utc: string; frequency?: string | number | null; band?: string | null; email: string; message?: string | null
  reply_route?: 'D' | 'B' | null; reply_address?: string | null; plan_id?: number | null; qso_id?: number | null; approved_at?: string | null
}
interface State { qsoId: string; date: string; busy: boolean; image: string; loadingImage: boolean; confirmed: boolean; note: string }

const proofs = ref<Proof[]>([]), loading = ref(true), error = ref('')
const state = reactive<Record<number, State>>({})
const routes: Record<string, string> = { D: '直邮', B: '卡片局' }

async function load() {
  loading.value = true; error.value = ''
  try {
    const rows = await api<Proof[]>('/eqsl-proofs.php', { cache: 'no-store' })
    proofs.value = Array.isArray(rows) ? rows : []
    for (const row of proofs.value) state[row.id] = { qsoId: row.qso_id ? String(row.qso_id) : '', date: today(), busy: false, image: '', loadingImage: false, confirmed: !!row.approved_at, note: row.plan_id ? '已转入卡片寄送' : '' }
  } catch (err) { error.value = (err as Error).message }
  finally { loading.value = false }
}
async function view(row: Proof) {
  const s = state[row.id]
  if (s.image) { URL.revokeObjectURL(s.image); s.image = ''; return }
  s.loadingImage = true
  try { s.image = URL.createObjectURL(await blob(`/eqsl-proofs.php?id=${encodeURIComponent(row.id)}`)) }
  catch (err) { toast.error((err as Error).message) }
  finally { s.loadingImage = false }
}
async function confirmProof(row: Proof) {
  const s = state[row.id]
  if (!s.qsoId || !s.date) { toast.error(t('请填写 QSO 编号和收卡日期。')); return }
  s.busy = true
  try {
    const result = await api<{ plan_created?: boolean; plan_error?: string }>('/eqsl-proofs.php', { method: 'POST', body: JSON.stringify({ id: row.id, qso_id: Number(s.qsoId), received_date: s.date, confirm_received: true }) })
    s.confirmed = true
    if (result.plan_error) toast.warning(t(result.plan_error))
    else {
      s.note = result.plan_created ? '已转入卡片寄送' : '该 QSO 已有寄送安排，已关联，未重复创建'
      toast.success(t('已标记eQSL卡收妥，回寄纸卡已在“卡片寄送”中待寄。'))
    }
  } catch (err) { toast.error((err as Error).message) }
  finally { s.busy = false }
}
const deleter = ref<InstanceType<typeof DeleteDialog>>()
const remove = (row: Proof) => deleter.value?.ask({
  title: t('删除 eQSL 凭证'), subject: `${row.callsign} · ${row.qso_utc} UTC`, goes: [t('访客上传的凭证图片、邮箱、留言和回寄地址')],
  stays: row.plan_id ? t('已转入“卡片寄送”的回寄记录和日志中的收妥状态保留。') : '',
  run: async () => { await api(`/eqsl-proofs.php?id=${encodeURIComponent(row.id)}`, { method: 'DELETE' }); const s = state[row.id]; if (s?.image) URL.revokeObjectURL(s.image); proofs.value = proofs.value.filter(item => item.id !== row.id) },
})
onMounted(load)
onBeforeUnmount(() => { for (const s of Object.values(state)) if (s.image) URL.revokeObjectURL(s.image) })
const band = (row: Proof) => (row.frequency ? `${row.frequency} MHz` : row.band || '-')
</script>

<template>
  <div v-if="siteLoaded && site.requests_available === false" id="featureUnavailable" class="mx-auto mt-10 grid max-w-md justify-items-center gap-3 rounded-xl border bg-card p-8 text-center shadow-xs">
    <span class="grid size-12 place-items-center rounded-full bg-warning/15 text-warning"><Inbox class="size-6" /></span>
    <p class="font-medium">{{ t('当前账号无访客来卡申请权限。') }}</p>
  </div>
  <div v-else class="mx-auto grid max-w-5xl gap-5">
    <p id="receiptStatus" role="status" class="text-sm text-destructive empty:hidden">{{ error }}</p>
    <!-- nothing to check: one calm message in the middle of the page instead of a lone line at the top -->
    <div v-if="!loading && !error && !proofs.length" id="eqslEmpty" class="grid min-h-[60vh] place-items-center px-4">
      <div class="grid max-w-md justify-items-center gap-4 text-center">
        <span class="grid size-16 place-items-center rounded-full bg-pink-500/12 text-pink-600 dark:text-pink-400"><Inbox class="size-8" /></span>
        <p class="text-xl font-semibold sm:text-2xl">{{ t('暂无eQSL卡申请') }}</p>
        <p class="text-sm leading-relaxed text-muted-foreground">{{ t('访客在来卡申请中上传的 eQSL卡凭证在此显示，等待核对。') }}</p>
      </div>
    </div>

    <div v-if="loading" class="grid gap-4"><div v-for="n in 3" :key="n" class="h-44 animate-pulse rounded-xl bg-muted" /></div>

    <div id="proofList" class="grid gap-4">
      <article v-for="row in proofs" :key="row.id" class="overflow-hidden rounded-xl border bg-card shadow-xs">
        <header class="flex flex-wrap items-start gap-3 border-b px-5 py-4">
          <span class="grid size-10 shrink-0 place-items-center rounded-lg bg-pink-500/12 text-pink-600 dark:text-pink-400"><Inbox class="size-5" /></span>
          <div class="min-w-0 flex-1">
            <h2 class="font-mono text-lg font-semibold tracking-wide [overflow-wrap:anywhere]">{{ row.callsign }}</h2>
            <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
              <span class="inline-flex items-center gap-1 tabular-nums"><Radio class="size-3.5" />{{ row.qso_utc }} UTC · {{ band(row) }}</span>
              <span class="inline-flex min-w-0 items-center gap-1 [overflow-wrap:anywhere]"><Mail class="size-3.5 shrink-0" />{{ row.email }}</span>
            </div>
          </div>
          <Badge v-if="state[row.id]?.confirmed" tone="success"><CheckCircle2 class="size-3.5" />{{ t('已确认收妥') }}</Badge>
          <button type="button" class="proof-delete grid size-8 place-items-center rounded-md text-destructive hover:bg-destructive/10" :title="t('删除')" :aria-label="t('删除 {0}', [row.callsign])" @click="remove(row)"><Trash2 class="size-4" /></button>
        </header>

        <div class="grid gap-5 p-5 md:grid-cols-[minmax(0,1fr)_minmax(0,18rem)]">
          <div class="grid content-start gap-3 text-sm">
            <p v-if="row.message" class="rounded-lg bg-muted/60 px-3.5 py-2.5 leading-relaxed whitespace-pre-line [overflow-wrap:anywhere]">{{ row.message }}</p>
            <p class="eqsl-reply flex flex-wrap items-start gap-2 whitespace-pre-line">
              <Send class="mt-0.5 size-4 shrink-0 text-primary" />
              <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">{{ t('纸卡回寄：{0}', [t(routes[row.reply_route || ''] || '卡片局（旧申请未填写）')]) + (row.reply_address ? ' · ' + row.reply_address : '') }}</span>
            </p>
            <p v-if="state[row.id]?.note" class="w-fit rounded-full bg-primary/10 px-2.5 py-0.5 text-xs font-medium text-primary">{{ t(state[row.id].note) }}</p>
            <div>
              <Button variant="outline" size="sm" :disabled="state[row.id]?.loadingImage" @click="view(row)"><ImageIcon />{{ state[row.id]?.image ? t('收起凭证') : t('查看凭证') }}</Button>
            </div>
            <img v-if="state[row.id]?.image" :src="state[row.id].image" :alt="t('发卡凭证')" class="max-h-[400px] w-full rounded-lg border bg-muted object-contain">
          </div>

          <form class="grid content-start gap-4 self-start rounded-xl border bg-muted/30 p-4 md:sticky md:top-(--below-header)" @submit.prevent="confirmProof(row)">
            <Field :label="t('QSO 编号')" :for="`proofQso${row.id}`"><Input :id="`proofQso${row.id}`" v-model="state[row.id].qsoId" type="number" min="1" required inputmode="numeric" /></Field>
            <DateParts v-model="state[row.id].date" :id-prefix="`proofDate${row.id}`" required :label="t('收卡日期')" :labels="[t('收卡年份'), t('收卡月份'), t('收卡日')]" />
            <Button type="submit" :disabled="state[row.id]?.busy"><CheckCircle2 />{{ state[row.id]?.confirmed ? t('重新确认收妥') : t('确认eQSL卡收妥') }}</Button>
            <p class="text-xs leading-relaxed text-muted-foreground">{{ t('确认后更新对应 QSO 的 eQSL卡收妥状态，回寄纸卡转入“卡片寄送”的待寄列表；凭证图片不加入收卡图片。') }}</p>
          </form>
        </div>
      </article>
    </div>
    <DeleteDialog ref="deleter" />
  </div>
</template>
