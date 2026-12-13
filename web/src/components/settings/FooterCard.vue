<script setup lang="ts">
// 系统设置 → 系统功能: the footer every page shows (copyright and record numbers). One for the whole site, members
// included; only the system administrator can change it (the server checks again).
import { onMounted, reactive } from 'vue'
import { PanelBottom } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { site } from '@/lib/site'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

const keys = ['copyright_text', 'icp_number', 'police_number', 'police_url'] as const
const footer = reactive({ ready: false, busy: false, copyright_text: '', icp_number: '', police_number: '', police_url: '', status: '', error: false })
function fill(data: Record<string, string>) { for (const key of keys) footer[key] = data?.[key] || '' }
onMounted(() => {
  api<Record<string, string>>('/appearance.php', { cache: 'no-store' })
    .then(data => { fill(data); footer.ready = true })
    .catch(error => { footer.status = error.message; footer.error = true })
})
async function save() {
  if (!footer.ready || footer.busy) return
  footer.busy = true; footer.status = ''
  try {
    const data = await api<Record<string, string>>('/appearance.php', { method: 'PUT', body: JSON.stringify(Object.fromEntries(keys.map(key => [key, footer[key]]))) })
    fill(data); site.footer = { ...data } // the page footer shows the new text at once
    footer.status = t('页脚信息已保存'); footer.error = false
  } catch (error) { footer.status = (error as Error).message; footer.error = true }
  finally { footer.busy = false }
}
</script>

<template>
  <SettingsCard id="footerSettings" :title="t('页脚信息')" :description="t('所有页面底部显示的版权声明和备案号，全站共用（成员的页面也显示这里的内容）。')" :icon="PanelBottom">
    <form id="appearanceForm" @submit.prevent="save">
      <fieldset id="appearanceFields" :disabled="!footer.ready || footer.busy" class="grid gap-4 sm:grid-cols-2">
        <Field :label="t('版权声明')" for="copyrightText" class="sm:col-span-2"><Input id="copyrightText" v-model="footer.copyright_text" maxlength="200" /></Field>
        <Field :label="t('ICP备案号')" for="icpNumber"><Input id="icpNumber" v-model="footer.icp_number" maxlength="100" /></Field>
        <Field :label="t('公安备案号')" for="policeNumber"><Input id="policeNumber" v-model="footer.police_number" maxlength="100" /></Field>
        <Field :label="t('公安备案链接')" for="policeUrl" class="sm:col-span-2"><Input id="policeUrl" v-model="footer.police_url" type="url" maxlength="500" /></Field>
        <div class="sm:col-span-2"><Button type="submit">{{ t('保存页脚信息') }}</Button></div>
      </fieldset>
    </form>
    <StatusLine id="appearanceStatus" :text="footer.status" :error="footer.error" />
  </SettingsCard>
</template>
