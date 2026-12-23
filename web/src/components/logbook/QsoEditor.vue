<script setup lang="ts">
// Add or edit one QSO in this site's log. Times are UTC, frequencies in MHz. Editing keeps the seconds of the stored
// time when the minute is unchanged. DXCC: empty = from the call sign (bundled country file); the guess is shown.
import { computed, onMounted, reactive, ref } from 'vue'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { loadEntities, loadLog, loadQso, log, saveQso, type EditResult, type Entity, type QsoEdit } from '@/lib/qsolog'
import { stationLabel } from '@/lib/stations'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import Textarea from '@/components/ui/Textarea.vue'
import DateTimeParts from '@/components/DateTimeParts.vue'

const props = defineProps<{ qsoId: number }>()   // 0 = a new QSO
const emit = defineEmits<{ saved: [result: EditResult, call: string, created: boolean] }>()
const form = reactive({ station_id: '', call: '', time_on: '', band: '', freq_mhz: '', freq_rx_mhz: '', mode: '', submode: '', rst_sent: '', rst_rcvd: '', gridsquare: '', tx_pwr: '', dxcc: '', name: '', qth: '', comment: '', notes: '' })
const extra = reactive<Record<string, string>>({}), extraOpen = ref(false)
const meta = ref<QsoEdit | null>(null), loading = ref(true), saving = ref(false), message = ref(''), timeInvalid = ref(false)
const entities = ref<Entity[]>([])
const formEl = ref<HTMLFormElement>()
let storedTime = ''
const stations = computed(() => (meta.value?.stations || log.status?.stations || []).filter(s => s.active || String(s.id) === form.station_id))
const bands = computed(() => meta.value?.bands || log.status?.bands || [])
const mhz = (hz: number | null) => (hz ? String(Math.round(hz) / 1e6) : '')

onMounted(async () => {
  try {
    if (!props.qsoId) {
      const [list] = await Promise.all([loadEntities(), log.status?.stations ? null : loadLog()])
      entities.value = list.entities
      form.station_id = String((log.status?.stations || []).find(s => s.is_default && s.active)?.id ?? (log.status?.stations || []).find(s => s.active)?.id ?? '')
      form.time_on = new Date().toISOString().slice(0, 16).replace('T', ' ')
      return
    }
    const data = await loadQso(props.qsoId)
    meta.value = data; entities.value = data.entities; const f = data.fields
    storedTime = f.time_on
    Object.assign(form, { station_id: String(f.station_id), call: f.call, time_on: f.time_on.slice(0, 16), band: f.band, freq_mhz: mhz(f.freq_hz), freq_rx_mhz: mhz(f.freq_rx_hz),
      mode: f.mode, submode: f.submode, rst_sent: f.rst_sent, rst_rcvd: f.rst_rcvd, gridsquare: f.gridsquare, tx_pwr: f.tx_pwr, dxcc: f.dxcc ? String(f.dxcc) : '', name: f.name, qth: f.qth, comment: f.comment, notes: f.notes })
    Object.assign(extra, f.extra); extraOpen.value = Object.values(f.extra).some(Boolean)
    void lookup()
  } catch (error) { message.value = (error as Error).message }
  finally { loading.value = false }
})

// 更多字段: ADIF name, label, longest
const propagation = [['SAT', '卫星'], ['EME', '月面反射'], ['MS', '流星余迹'], ['ES', 'Es 层'], ['F2', 'F2 层'], ['TR', '对流层波导'], ['TEP', '跨赤道传播'], ['AUR', '极光'], ['AS', '飞机散射'], ['RS', '雨散射'], ['GWAVE', '地波'], ['LOS', '视距'], ['RPT', '中继台'], ['INTERNET', '互联网'], ['ECH', 'EchoLink']] as const
const more: [name: string, label: string, max: number][] = [['SAT_NAME', '卫星', 30], ['SAT_MODE', '卫星模式', 10], ['STATE', '州 / 省代码', 20], ['CNTY', '县 / 市', 60], ['CQZ', 'CQ 分区', 2], ['ITUZ', 'ITU 分区', 2], ['IOTA', 'IOTA', 6], ['SOTA_REF', 'SOTA', 12], ['POTA_REF', 'POTA', 120], ['WWFF_REF', 'WWFF', 12], ['DARC_DOK', 'DOK', 20],
  ['SIG', '活动名称', 30], ['SIG_INFO', '活动编号', 60], ['OPERATOR', '操作员呼号', 32], ['CONTEST_ID', '比赛', 40], ['STX', '发出序号', 6], ['SRX', '收到序号', 6], ['STX_STRING', '发出交换信息', 40], ['SRX_STRING', '收到交换信息', 40], ['MY_IOTA', '本台 IOTA', 6], ['MY_SOTA_REF', '本台 SOTA', 12], ['MY_POTA_REF', '本台 POTA', 120], ['MY_WWFF_REF', '本台 WWFF', 12]]

// the entity the call sign points to, shown in the "from the call sign" option
const guess = ref<{ adif: number; name: string } | null>(null)
let guessFor = ''
async function lookup() {
  const call = form.call.trim().toUpperCase()
  if (call === guessFor) return
  guessFor = call; guess.value = null
  if (call.length < 3) return
  try { const g = await api<{ adif: number; name: string } | null>('/stations.php?guess=' + encodeURIComponent(call), { cache: 'no-store' }); if (guessFor === call) guess.value = g }
  catch { /* the option just shows no name */ }
}

const notes = computed(() => {
  const m = meta.value, list: string[] = []
  if (!props.qsoId) list.push(t('台站、呼号、波段和模式与已有记录相同，且时间相差 50 分钟以内的记录不重复添加。'))
  if (!m) return list
  if (m.links.card_id) list.push(t('该 QSO 已有寄送记录 #{0}，修改呼号或时间后请核对寄送记录。', [m.links.card_id]))
  else if (m.links.plan_id) list.push(t('该 QSO 已有回卡安排，修改呼号或时间后请核对回卡安排。'))
  return list
})

async function submit() {
  if (!formEl.value?.reportValidity()) return
  if (timeInvalid.value || !form.time_on) { message.value = t('请填写完整的通联时间（UTC）。'); return }
  saving.value = true; message.value = ''
  const time = storedTime && storedTime.slice(0, 16) === form.time_on ? storedTime : form.time_on
  try {
    const result = await saveQso(props.qsoId || null, { ...form, call: form.call.trim().toUpperCase(), time_on: time, extra: { ...extra } })
    emit('saved', result, form.call.trim().toUpperCase(), !props.qsoId)
  } catch (error) { message.value = (error as Error).message }
  finally { saving.value = false }
}
</script>

<template>
  <p v-if="loading" class="text-sm text-muted-foreground">{{ t('正在读取') }}</p>
  <form v-else id="qsoEditor" ref="formEl" class="grid gap-5" novalidate @submit.prevent="submit">
    <ul v-if="notes.length" class="grid gap-1.5 rounded-lg border bg-muted/40 px-4 py-3 text-xs leading-relaxed text-muted-foreground">
      <li v-for="note in notes" :key="note">{{ note }}</li>
    </ul>
    <div class="grid gap-4 sm:grid-cols-2">
      <Field :label="t('呼号')" for="qsoCall">
        <Input id="qsoCall" v-model="form.call" required maxlength="32" autocomplete="off" pattern="[A-Za-z0-9][A-Za-z0-9/]{1,31}" class="font-mono uppercase" @blur="lookup" />
      </Field>
      <Field :label="t('台站')" for="qsoStation">
        <NativeSelect id="qsoStation" v-model="form.station_id" required>
          <option v-if="!stations.length" value="" disabled>{{ t('请先在用户设置中添加台站') }}</option>
          <option v-for="s in stations" :key="s.id" :value="String(s.id)">{{ stationLabel(s) }}</option>
        </NativeSelect>
      </Field>
      <Field :label="t('通联时间（UTC）')" for="qsoTimeYear" class="sm:col-span-2">
        <DateTimeParts id-prefix="qsoTime" v-model="form.time_on" v-model:invalid="timeInvalid" required />
      </Field>
      <Field :label="t('频率（MHz）')" for="qsoFreq" :hint="t('填写频率后可不选波段')">
        <Input id="qsoFreq" v-model="form.freq_mhz" inputmode="decimal" autocomplete="off" pattern="[0-9]+(\.[0-9]+)?" />
      </Field>
      <Field :label="t('波段')" for="qsoBand">
        <NativeSelect id="qsoBand" v-model="form.band">
          <option value="">{{ t('按频率判断') }}</option>
          <option v-for="band in bands" :key="band" :value="band">{{ band }}</option>
        </NativeSelect>
      </Field>
      <Field :label="t('模式')" for="qsoMode">
        <Input id="qsoMode" v-model="form.mode" required maxlength="20" autocomplete="off" class="uppercase" list="qsoModes" />
        <datalist id="qsoModes"><option v-for="mode in ['SSB', 'CW', 'FM', 'AM', 'FT8', 'MFSK', 'RTTY', 'PSK', 'JT65', 'SSTV', 'DIGITALVOICE']" :key="mode" :value="mode" /></datalist>
      </Field>
      <Field :label="t('子模式')" for="qsoSubmode" :hint="t('如 FT4、USB，可留空')">
        <Input id="qsoSubmode" v-model="form.submode" maxlength="20" autocomplete="off" class="uppercase" />
      </Field>
      <Field :label="t('发出信号报告')" for="qsoRstSent"><Input id="qsoRstSent" v-model="form.rst_sent" maxlength="10" autocomplete="off" /></Field>
      <Field :label="t('收到信号报告')" for="qsoRstRcvd"><Input id="qsoRstRcvd" v-model="form.rst_rcvd" maxlength="10" autocomplete="off" /></Field>
      <Field :label="t('对方网格')" for="qsoGrid"><Input id="qsoGrid" v-model="form.gridsquare" maxlength="8" autocomplete="off" class="font-mono uppercase" pattern="[A-Ra-r]{2}[0-9]{2}([A-Xa-x]{2}([0-9]{2})?)?" /></Field>
      <Field :label="t('DXCC 实体')" for="qsoDxcc">
        <NativeSelect id="qsoDxcc" v-model="form.dxcc">
          <option value="">{{ guess ? t('按呼号判断（{0}）', [guess.name]) : t('按呼号判断') }}</option>
          <option v-for="e in entities" :key="e.adif" :value="String(e.adif)">{{ e.name }}</option>
        </NativeSelect>
      </Field>
      <Field :label="t('发射功率（W）')" for="qsoPower"><Input id="qsoPower" v-model="form.tx_pwr" inputmode="decimal" maxlength="12" autocomplete="off" pattern="[0-9]+(\.[0-9]+)?" /></Field>
      <Field :label="t('接收频率（MHz）')" for="qsoFreqRx" :hint="t('异频通联时填写')"><Input id="qsoFreqRx" v-model="form.freq_rx_mhz" inputmode="decimal" autocomplete="off" pattern="[0-9]+(\.[0-9]+)?" /></Field>
      <Field :label="t('对方姓名')" for="qsoName"><Input id="qsoName" v-model="form.name" maxlength="64" autocomplete="off" /></Field>
      <Field :label="t('对方 QTH')" for="qsoQth"><Input id="qsoQth" v-model="form.qth" maxlength="64" autocomplete="off" /></Field>
      <Field :label="t('备注')" for="qsoComment" class="sm:col-span-2"><Input id="qsoComment" v-model="form.comment" maxlength="255" autocomplete="off" /></Field>
      <Field :label="t('笔记')" for="qsoNotes" class="sm:col-span-2"><Textarea id="qsoNotes" v-model="form.notes" maxlength="1000" rows="3" /></Field>
    </div>
    <details id="qsoMore" class="rounded-lg border px-4 py-3" :open="extraOpen">
      <summary class="cursor-pointer text-sm font-medium">{{ t('更多字段') }}</summary>
      <div class="mt-4 grid gap-4 sm:grid-cols-2">
        <Field :label="t('传播方式')" for="qso_PROP_MODE">
          <NativeSelect id="qso_PROP_MODE" v-model="extra.PROP_MODE">
            <option value="">{{ t('未填写') }}</option>
            <option v-if="extra.PROP_MODE && !propagation.some(p => p[0] === extra.PROP_MODE)" :value="extra.PROP_MODE">{{ extra.PROP_MODE }}</option>
            <option v-for="[code, label] in propagation" :key="code" :value="code">{{ t(label) }}</option>
          </NativeSelect>
        </Field>
        <Field v-for="[name, label, max] in more" :key="name" :label="t(label)" :for="'qso_' + name"><Input :id="'qso_' + name" v-model="extra[name]" :maxlength="max" autocomplete="off" /></Field>
      </div>
    </details>
    <p id="qsoEditorMessage" role="alert" class="min-h-5 text-sm text-destructive">{{ message }}</p>
    <div class="flex justify-end gap-2">
      <Button id="qsoSave" type="submit" :disabled="saving || !stations.length">{{ t(saving ? '正在保存' : '保存') }}</Button>
    </div>
  </form>
</template>
