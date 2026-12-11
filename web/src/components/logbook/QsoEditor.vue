<script setup lang="ts">
// Add or edit one QSO. Saving writes to Wavelog at once (API v2); while Wavelog cannot be reached the change is kept
// on this site and written back later — if the QSO was changed in Wavelog meanwhile, Wavelog wins. Times are UTC,
// frequencies in MHz. Editing keeps the seconds of the stored time when the minute is unchanged.
import { computed, onMounted, reactive, ref } from 'vue'
import { t } from '@/lib/i18n'
import { loadQso, log, saveQso, type EditResult, type QsoEdit } from '@/lib/qsolog'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import Textarea from '@/components/ui/Textarea.vue'
import DateTimeParts from '@/components/DateTimeParts.vue'

const props = defineProps<{ qsoRef: string }>()   // '' = a new QSO, 'r<id>' = a Wavelog QSO, 'l<id>' = one not in Wavelog yet
const emit = defineEmits<{ saved: [result: EditResult, call: string, created: boolean] }>()
const form = reactive({ station_id: '', call: '', time_on: '', band: '', freq_mhz: '', freq_rx_mhz: '', mode: '', submode: '', rst_sent: '', rst_rcvd: '', gridsquare: '', tx_pwr: '', name: '', qth: '', comment: '', notes: '' })
const meta = ref<QsoEdit | null>(null), loading = ref(!!props.qsoRef), saving = ref(false), message = ref(''), timeInvalid = ref(false)
const formEl = ref<HTMLFormElement>()
let storedTime = ''
const stations = computed(() => meta.value?.stations || log.status?.stations || [])
const bands = computed(() => meta.value?.bands || log.status?.bands || [])
const mhz = (hz: number | null) => (hz ? String(Math.round(hz) / 1e6) : '')

onMounted(async () => {
  if (!props.qsoRef) {
    form.station_id = String(stations.value[0] ?? '')
    form.time_on = new Date().toISOString().slice(0, 16).replace('T', ' ')
    return
  }
  try {
    const data = await loadQso(props.qsoRef)
    meta.value = data; const f = data.fields
    storedTime = f.time_on
    Object.assign(form, { station_id: String(f.station_id), call: f.call, time_on: f.time_on.slice(0, 16), band: f.band, freq_mhz: mhz(f.freq_hz), freq_rx_mhz: mhz(f.freq_rx_hz),
      mode: f.mode, submode: f.submode, rst_sent: f.rst_sent, rst_rcvd: f.rst_rcvd, gridsquare: f.gridsquare, tx_pwr: f.tx_pwr, name: f.name, qth: f.qth, comment: f.comment, notes: f.notes })
  } catch (error) { message.value = (error as Error).message }
  finally { loading.value = false }
})

const notes = computed(() => {
  const m = meta.value, list: string[] = []
  if (!props.qsoRef) list.push(t('保存后立即写入 Wavelog；暂时无法连接时先保存在本站，恢复连接后自动写入。与已有记录同台站、同呼号、同波段、同模式且时间相差 50 分钟以内的不会重复添加。'))
  if (!m) return list
  if (m.origin === 'local') list.push(m.sync_state === 'push_failed' ? t('这条 QSO 还没有写入 Wavelog，上次推送失败：{0}', [m.sync_error]) : t('这条 QSO 还没有写入 Wavelog，修改只保存在本站，推送时一并写入。'))
  else if (!m.live) list.push(t('Wavelog 暂时无法连接：修改先保存在本站，恢复连接后写回 Wavelog；若这条 QSO 在 Wavelog 中已被修改，以 Wavelog 为准。'))
  else list.push(t('保存后立即写入 Wavelog。'))
  if (m.queued) list.push(t('这条 QSO 有尚未写回 Wavelog 的离线修改，本次修改会一并写回。'))
  if (m.links.card_id) list.push(t('这条 QSO 已有寄送记录 #{0}，修改呼号或时间后请核对寄送记录。', [m.links.card_id]))
  else if (m.links.plan_id) list.push(t('这条 QSO 已有回卡安排，修改呼号或时间后请核对回卡安排。'))
  return list
})

async function submit() {
  if (!formEl.value?.reportValidity()) return
  if (timeInvalid.value || !form.time_on) { message.value = t('请填写完整的通联时间（UTC）。'); return }
  saving.value = true; message.value = ''
  const time = storedTime && storedTime.slice(0, 16) === form.time_on ? storedTime : form.time_on
  try {
    const result = await saveQso(props.qsoRef || null, { ...form, call: form.call.trim().toUpperCase(), time_on: time })
    emit('saved', result, form.call.trim().toUpperCase(), !props.qsoRef)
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
        <Input id="qsoCall" v-model="form.call" required maxlength="32" autocomplete="off" pattern="[A-Za-z0-9][A-Za-z0-9/]{1,31}" class="font-mono uppercase" />
      </Field>
      <Field :label="t('台站')" for="qsoStation">
        <NativeSelect id="qsoStation" v-model="form.station_id" required>
          <option v-for="id in stations" :key="id" :value="String(id)">{{ t('台站 {0}', [id]) }}</option>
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
      <Field :label="t('发射功率（W）')" for="qsoPower"><Input id="qsoPower" v-model="form.tx_pwr" inputmode="decimal" maxlength="12" autocomplete="off" pattern="[0-9]+(\.[0-9]+)?" /></Field>
      <Field :label="t('接收频率（MHz）')" for="qsoFreqRx" :hint="t('异频通联时填写')"><Input id="qsoFreqRx" v-model="form.freq_rx_mhz" inputmode="decimal" autocomplete="off" pattern="[0-9]+(\.[0-9]+)?" /></Field>
      <Field :label="t('对方姓名')" for="qsoName"><Input id="qsoName" v-model="form.name" maxlength="64" autocomplete="off" /></Field>
      <Field :label="t('对方 QTH')" for="qsoQth" class="sm:col-span-2"><Input id="qsoQth" v-model="form.qth" maxlength="64" autocomplete="off" /></Field>
      <Field :label="t('备注')" for="qsoComment" class="sm:col-span-2"><Input id="qsoComment" v-model="form.comment" maxlength="255" autocomplete="off" /></Field>
      <Field :label="t('笔记')" for="qsoNotes" class="sm:col-span-2"><Textarea id="qsoNotes" v-model="form.notes" maxlength="1000" rows="3" /></Field>
    </div>
    <p id="qsoEditorMessage" role="alert" class="min-h-5 text-sm text-destructive">{{ message }}</p>
    <div class="flex justify-end gap-2">
      <Button id="qsoSave" type="submit" :disabled="saving">{{ t(saving ? '正在保存' : '保存') }}</Button>
    </div>
  </form>
</template>
