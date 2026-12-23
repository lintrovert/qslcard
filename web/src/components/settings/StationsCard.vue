<script setup lang="ts">
// 用户设置 → 账号与安全 → 台站: the call signs this account operates. Each QSO belongs to one; the default station's call sign and
// grid stand for the site (mail texts, maps, the request page). DXCC entity and zones follow the call sign (bundled
// country file) unless changed by hand. A station with QSOs can be switched off but not deleted.
import { computed, onMounted, reactive, ref } from 'vue'
import { Pencil, Plus, RadioTower, Star, Trash2 } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import Modal from '@/components/ui/Modal.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import Switch from '@/components/ui/Switch.vue'
import type { Station } from '@/lib/stations'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

interface Entity { adif: number; name: string }
interface Answer { stations: Station[]; entities: Entity[] }
interface Guess { adif: number; name: string; cqz: number; ituz: number }

const state = reactive({ ready: false, busy: false, status: '', error: false })
const stations = ref<Station[]>([])
const entities = ref<Entity[]>([])
const entityName = computed(() => new Map(entities.value.map(e => [e.adif, e.name])))
const blank = () => ({ id: 0, callsign: '', name: '', gridsquare: '', dxcc: '' as number | '', cq_zone: '' as number | '', itu_zone: '' as number | '', requests: true, active: true, is_default: false })
const form = reactive(blank())
const editing = ref(false)
const formStatus = reactive({ text: '', error: false })
// what the call sign suggests, shown until the fields are changed by hand
const guess = ref<Guess | null>(null)

function apply(a: Answer) { stations.value = a.stations; entities.value = a.entities; state.ready = true }
async function load() {
  state.status = t('正在读取'); state.error = false
  try { apply(await api<Answer>('/stations.php', { cache: 'no-store' })); state.status = '' }
  catch (error) { state.status = (error as Error).message; state.error = true }
}
onMounted(load)

function edit(s?: Station) {
  Object.assign(form, blank(), s ? { ...s, dxcc: s.dxcc ?? '', cq_zone: s.cq_zone ?? '', itu_zone: s.itu_zone ?? '' } : { is_default: !stations.value.length })
  guess.value = null; formStatus.text = ''; formStatus.error = false; editing.value = true
}
let guessFor = ''
async function lookup() {
  const call = form.callsign.trim().toUpperCase()
  if (call === guessFor || call.length < 3) return
  guessFor = call
  try {
    const g = await api<Guess | null>('/stations.php?guess=' + encodeURIComponent(call), { cache: 'no-store' })
    if (guessFor !== call) return
    guess.value = g
    if (g) { form.dxcc = g.adif; form.cq_zone = g.cqz; form.itu_zone = g.ituz }
  } catch { guess.value = null }
}
async function save() {
  if (state.busy) return
  state.busy = true
  try {
    const { id, ...station } = form
    apply(await api<Answer>('/stations.php', { method: 'POST', body: JSON.stringify({ action: 'save', id: id || undefined, station }) }))
    editing.value = false; state.status = t('台站已保存'); state.error = false
  } catch (error) { formStatus.text = (error as Error).message; formStatus.error = true }
  finally { state.busy = false }
}
async function remove(s: Station) {
  if (state.busy || !confirm(t('删除台站 {0}？', [s.callsign]))) return
  state.busy = true
  try { apply(await api<Answer>('/stations.php', { method: 'POST', body: JSON.stringify({ action: 'delete', id: s.id }) })); state.status = t('台站已删除'); state.error = false }
  catch (error) { state.status = (error as Error).message; state.error = true }
  finally { state.busy = false }
}
const zones = (s: Station) => [s.cq_zone ? 'CQ ' + s.cq_zone : '', s.itu_zone ? 'ITU ' + s.itu_zone : ''].filter(Boolean).join(' · ')
</script>

<template>
  <SettingsCard id="stationsSettings" :title="t('台站')" :description="t('你使用的呼号。每条 QSO 归属一个台站；默认台站的呼号和网格用于邮件、地图和来卡申请页。')" :icon="RadioTower">
    <p v-if="state.ready && !stations.length" id="stationsEmpty" class="rounded-lg border border-dashed px-3 py-2 text-sm text-muted-foreground">{{ t('尚未添加台站。新增台站后方可记录 QSO 和接受来卡申请。') }}</p>
    <ul v-if="stations.length" id="stationsList" class="divide-y rounded-lg border">
      <li v-for="s in stations" :key="s.id" :data-station="s.id" :class="['flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2.5', !s.active && 'opacity-60']">
        <div class="min-w-0 flex-1">
          <p class="flex flex-wrap items-center gap-2 text-sm font-semibold">
            <span class="stationCall font-mono">{{ s.callsign }}</span>
            <span v-if="s.name" class="font-normal text-muted-foreground">{{ s.name }}</span>
            <Badge v-if="s.is_default" tone="info" class="stationDefault"><Star class="size-3" aria-hidden="true" />{{ t('默认') }}</Badge>
            <Badge v-if="!s.active" class="stationInactive">{{ t('已停用') }}</Badge>
            <Badge v-if="s.active && !s.requests" tone="warning" class="stationNoRequests">{{ t('不接受申请') }}</Badge>
          </p>
          <p class="mt-0.5 text-xs text-muted-foreground">
            <span v-if="s.gridsquare" class="font-mono">{{ s.gridsquare }}</span>
            <span v-if="s.gridsquare && s.dxcc"> · </span>
            <span v-if="s.dxcc">{{ entityName.get(s.dxcc) || s.dxcc }}</span>
            <span v-if="zones(s)"> · {{ zones(s) }}</span>
          </p>
        </div>
        <div class="flex gap-1">
          <Button variant="ghost" size="icon" class="stationEdit size-8" :title="t('编辑')" :aria-label="t('编辑 {0}', [s.callsign])" :disabled="state.busy" @click="edit(s)"><Pencil /></Button>
          <Button variant="ghost" size="icon" class="stationDelete size-8 text-destructive" :title="t('删除')" :aria-label="t('删除 {0}', [s.callsign])" :disabled="state.busy" @click="remove(s)"><Trash2 /></Button>
        </div>
      </li>
    </ul>
    <div><Button id="stationAdd" variant="outline" :disabled="!state.ready || state.busy" @click="edit()"><Plus />{{ t('新增台站') }}</Button></div>
    <StatusLine id="stationsStatus" :text="state.status" :error="state.error" />

    <Modal v-model:open="editing" :title="form.id ? t('编辑台站') : t('新增台站')">
      <form id="stationForm" class="grid gap-4" @submit.prevent="save">
        <fieldset :disabled="state.busy" class="grid gap-4">
          <div class="grid gap-4 sm:grid-cols-2">
            <Field :label="t('呼号')" for="stationCallsign"><Input id="stationCallsign" v-model="form.callsign" required maxlength="32" autocomplete="off" autocapitalize="characters" spellcheck="false" class="font-mono uppercase" @blur="lookup" /></Field>
            <Field :label="t('名称')" for="stationName" optional :hint="t('可选，如“家里”“移动”')"><Input id="stationName" v-model="form.name" maxlength="64" /></Field>
            <Field :label="t('网格')" for="stationGridsquare" :hint="t('4、6 或 8 位，如 OM89 或 OM89AA')"><Input id="stationGridsquare" v-model="form.gridsquare" maxlength="12" autocomplete="off" spellcheck="false" class="font-mono uppercase" /></Field>
            <Field :label="t('DXCC 实体')" for="stationDxcc" :hint="guess ? t('按呼号推断：{0}', [guess.name]) : undefined">
              <NativeSelect id="stationDxcc" v-model.number="form.dxcc">
                <option value="">{{ t('未设置') }}</option>
                <option v-for="e in entities" :key="e.adif" :value="e.adif">{{ e.name }} ({{ e.adif }})</option>
              </NativeSelect>
            </Field>
            <Field :label="t('CQ 分区')" for="stationCq"><Input id="stationCq" v-model.number="form.cq_zone" type="number" min="1" max="40" /></Field>
            <Field :label="t('ITU 分区')" for="stationItu"><Input id="stationItu" v-model.number="form.itu_zone" type="number" min="1" max="90" /></Field>
          </div>
          <div class="grid gap-3">
            <label class="flex items-center gap-3 text-sm"><Switch id="stationRequests" v-model="form.requests" />{{ t('在来卡申请页接受该台站的申请') }}</label>
            <label class="flex items-center gap-3 text-sm"><Switch id="stationActive" v-model="form.active" />{{ t('启用') }}</label>
            <label class="flex items-center gap-3 text-sm"><Switch id="stationDefault" v-model="form.is_default" :disabled="!form.active" />{{ t('设为默认台站') }}</label>
          </div>
          <StatusLine id="stationFormStatus" :text="formStatus.text" :error="formStatus.error" />
          <div class="flex justify-end gap-2">
            <Button variant="outline" @click="editing = false">{{ t('取消') }}</Button>
            <Button id="stationSave" type="submit">{{ t('保存台站') }}</Button>
          </div>
        </fieldset>
      </form>
    </Modal>
  </SettingsCard>
</template>
