<script setup lang="ts">
// 系统设置 → 系统功能: the footer every page shows (copyright and record numbers). One for the whole site, members
// included; only the system administrator can change it (the server checks again).
import { onMounted, reactive } from 'vue'
import { PanelBottom } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { useEdits } from '@/lib/edits'
import { t } from '@/lib/i18n'
import { site } from '@/lib/site'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

const keys = ['copyright_text', 'icp_number', 'police_number', 'police_url'] as const
const footer = reactive({ ready: false, busy: false, copyright_text: '', icp_number: '', police_number: '', police_url: '', status: '', error: false })
const edits = useEdits(footer, keys)
const fill = (data: Record<string, string>, items?: string[]) => edits.take({ copyright_text: data?.copyright_text || '', icp_number: data?.icp_number || '', police_number: data?.police_number || '', police_url: data?.police_url || '' }, items)
onMounted(() => {
  api<Record<string, string>>('/appearance.php', { cache: 'no-store' })
    .then(data => { fill(data); footer.ready = true })
    .catch(error => { footer.status = error.message; footer.error = true })
})
/** Everything as typed, or only these items. */
async function put(items?: string[]) {
  if (!footer.ready || footer.busy) return false
  footer.busy = true; footer.status = ''; footer.error = false
  try {
    const data = await api<Record<string, string>>('/appearance.php', { method: 'PUT', body: JSON.stringify(edits.values(items)) })
    fill(data, items); site.footer = { ...data } // the page footer shows the new text at once
    return true
  } finally { footer.busy = false }
}
async function save() {
  try { if (await put()) footer.status = t('页脚信息已保存') }
  catch (error) { footer.status = (error as Error).message; footer.error = true }
}
</script>

<template>
  <SettingsCard id="footerSettings" :title="t('页脚信息')" :description="t('显示在所有页面底部的版权声明和备案号，全站共用，成员页面同样显示。')" :icon="PanelBottom">
    <form id="appearanceForm" @submit.prevent="save">
      <fieldset id="appearanceFields" :disabled="!footer.ready || footer.busy" class="grid gap-4 sm:grid-cols-2">
        <Field :label="t('版权声明')" for="copyrightText" class="sm:col-span-2" :dirty="edits.dirty('copyright_text')" :save="() => put(['copyright_text'])"><Input id="copyrightText" v-model="footer.copyright_text" maxlength="200" /></Field>
        <Field :label="t('ICP备案号')" for="icpNumber" :dirty="edits.dirty('icp_number')" :save="() => put(['icp_number'])"><Input id="icpNumber" v-model="footer.icp_number" maxlength="100" /></Field>
        <Field :label="t('公安备案号')" for="policeNumber" :dirty="edits.dirty('police_number')" :save="() => put(['police_number'])"><Input id="policeNumber" v-model="footer.police_number" maxlength="100" /></Field>
        <Field :label="t('公安备案链接')" for="policeUrl" class="sm:col-span-2" :dirty="edits.dirty('police_url')" :save="() => put(['police_url'])"><Input id="policeUrl" v-model="footer.police_url" type="url" maxlength="500" /></Field>
        <div class="sm:col-span-2"><Button type="submit">{{ t('保存页脚信息') }}</Button></div>
      </fieldset>
    </form>
    <StatusLine id="appearanceStatus" :text="footer.status" :error="footer.error" />
  </SettingsCard>
</template>
