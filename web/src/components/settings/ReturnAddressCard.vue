<script setup lang="ts">
// 用户设置 → 账号与安全 → 户主回邮地址: the owner's default return address, used when a record has none of its own.
import { onMounted, reactive } from 'vue'
import { MapPinHouse, RefreshCw } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { useEdits } from '@/lib/edits'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Textarea from '@/components/ui/Textarea.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

const owner = reactive({ ready: false, busy: false, address: '', status: '', error: false })
const edits = useEdits(owner, ['address'])

async function loadOwner() {
  if (owner.busy) return
  owner.ready = false; owner.busy = true; owner.status = t('正在读取'); owner.error = false
  try { edits.take({ address: (await api<{ return_address: string }>('/settings.php', { cache: 'no-store' })).return_address ?? '' }); owner.ready = true; owner.status = '' }
  catch (error) { owner.status = (error as Error).message; owner.error = true }
  finally { owner.busy = false }
}
async function put() {
  if (!owner.ready || owner.busy) return false
  owner.busy = true; owner.status = ''; owner.error = false
  try { edits.take({ address: (await api<{ return_address: string }>('/settings.php', { method: 'PUT', body: JSON.stringify({ return_address: owner.address.trim() }) })).return_address ?? '' }); return true }
  finally { owner.busy = false }
}
async function saveOwner() {
  try { if (await put()) owner.status = t('默认地址已保存') }
  catch (error) { owner.status = (error as Error).message; owner.error = true }
}
onMounted(loadOwner)
</script>

<template>
  <SettingsCard id="ownerSettings" collapsible open :title="t('户主回邮地址')" :description="t('寄送记录未单独填写回邮地址时使用此地址。')" :icon="MapPinHouse">
    <form id="ownerSettingsForm" class="grid gap-4" @submit.prevent="saveOwner">
      <Field :label="t('默认回邮地址')" for="defaultReturnAddress" :dirty="edits.dirty('address')" :save="put"><Textarea id="defaultReturnAddress" v-model="owner.address" rows="4" maxlength="2000" :disabled="!owner.ready || owner.busy" /></Field>
      <div class="flex flex-wrap gap-2">
        <Button id="saveOwnerSettings" type="submit" :disabled="!owner.ready || owner.busy">{{ t('保存默认地址') }}</Button>
        <Button id="reloadOwnerSettings" variant="ghost" :disabled="owner.busy" @click="loadOwner"><RefreshCw />{{ t('重新读取') }}</Button>
      </div>
      <StatusLine id="ownerSettingsStatus" :text="owner.status" :error="owner.error" />
    </form>
  </SettingsCard>
</template>
