<script setup lang="ts">
// 系统设置 → 发信服务器: the outgoing mail server shared by the whole site (system administrator only; the server
// answers 403 to anyone else and the card stays hidden). The SMTP password is write-only.
import { computed, onMounted, reactive, ref } from 'vue'
import { Server } from 'lucide-vue-next'
import { api, ApiError } from '@/lib/api'
import { t } from '@/lib/i18n'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import NativeSelect from '@/components/ui/NativeSelect.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'

interface Mail { enabled: boolean; transport: string; host: string; port: number; encryption: string; auth: boolean; username: string; from_address: string; from_name: string; reply_to: string; timeout: number; password_set?: boolean }
const saved = ref<Mail | null>(null)
const mail = reactive({ shown: false, ready: false, busy: false, enabled: false, transport: 'smtp', host: '', port: '587', encryption: 'tls', auth: true, username: '', password: '', from_address: '', from_name: '', reply_to: '', timeout: '15', status: '', error: false })
function fillMail(data: Mail) {
  saved.value = data
  Object.assign(mail, { enabled: data.enabled, transport: data.transport, host: data.host, port: String(data.port), encryption: data.encryption, auth: data.auth, username: data.username, password: '', from_address: data.from_address, from_name: data.from_name, reply_to: data.reply_to, timeout: String(data.timeout) })
}
const passwordState = computed(() => {
  const s = saved.value
  const changed = s && (mail.host.trim() !== s.host || mail.username.trim() !== s.username || !s.auth || s.transport !== 'smtp')
  return !s?.password_set ? t('尚未设置密码。') : changed ? t('已修改主机或用户名，须重新填写密码。') : t('已设置（不显示）；留空则保留原密码。')
})
const collect = () => ({ enabled: mail.enabled, transport: mail.transport, host: mail.host.trim(), port: Number(mail.port), encryption: mail.encryption, auth: mail.auth, username: mail.username.trim(), password: mail.password, from_address: mail.from_address.trim(), from_name: mail.from_name.trim(), reply_to: mail.reply_to.trim(), timeout: Number(mail.timeout) })
async function runMail(label: string, action: () => Promise<string>) {
  if (mail.busy) return
  mail.busy = true; mail.status = t(label); mail.error = false
  try { mail.status = await action() } catch (error) { mail.status = (error as Error).message; mail.error = true }
  finally { mail.busy = false }
}
const saveMail = () => runMail('正在保存', async () => { fillMail(await api<Mail>('/mail-settings.php', { method: 'PUT', body: JSON.stringify(collect()) }, true)); return t('发信设置已保存并生效。') })
const testMail = () => runMail('正在连接', async () => t((await api<{ message: string }>('/mail-settings.php', { method: 'POST', body: JSON.stringify({ action: 'test', settings: collect() }) }, true)).message))

onMounted(() => {
  api<Mail>('/mail-settings.php', { cache: 'no-store' }, true)
    .then(data => { fillMail(data); mail.shown = mail.ready = true })
    .catch(error => { if (![401, 403].includes((error as ApiError).status)) { mail.shown = true; mail.status = error.message; mail.error = true } })
})
const check = 'size-4 accent-primary'
</script>

<template>
<SettingsCard id="mailServerSection" :hidden="!mail.shown" :title="t('发信服务器（SMTP）')" :icon="Server">
  <details id="mailServerDetails" open class="grid gap-4">
    <summary class="sr-only">{{ t('发信服务器（SMTP）') }}</summary>
    <p class="text-xs leading-relaxed text-muted-foreground">{{ t('全站共用，仅系统管理员可修改。密码或授权码只写不回显；修改主机、用户名或首次启用身份验证时须重新填写。保存后立即生效。') }}</p>
    <form id="mailServerForm" class="mt-4" @submit.prevent="saveMail">
      <fieldset id="mailServerFields" :disabled="!mail.ready || mail.busy" class="grid gap-4 sm:grid-cols-2">
        <label class="flex items-center gap-2.5 text-sm font-medium sm:col-span-2"><input id="mailEnabled" v-model="mail.enabled" type="checkbox" role="switch" :class="check">{{ t('启用邮件发送') }}</label>
        <Field :label="t('发信方式')" for="mailTransport"><NativeSelect id="mailTransport" v-model="mail.transport"><option value="smtp">SMTP</option><option value="mail">PHP mail()</option></NativeSelect></Field>
        <div id="mailSmtpFields" :hidden="mail.transport !== 'smtp'" class="grid gap-4 rounded-xl border bg-muted/30 p-4 sm:col-span-2 sm:grid-cols-2">
          <Field :label="t('SMTP 主机')" for="mailHost"><Input id="mailHost" v-model="mail.host" maxlength="253" autocomplete="off" spellcheck="false" /></Field>
          <Field :label="t('端口')" for="mailPort"><Input id="mailPort" v-model="mail.port" type="number" min="1" max="65535" inputmode="numeric" /></Field>
          <Field :label="t('加密方式')" for="mailEncryption"><NativeSelect id="mailEncryption" v-model="mail.encryption"><option value="tls">STARTTLS</option><option value="ssl">SSL/TLS</option><option value="none">{{ t('不加密') }}</option></NativeSelect></Field>
          <label class="flex items-center gap-2.5 self-end pb-2.5 text-sm"><input id="mailAuth" v-model="mail.auth" type="checkbox" role="switch" :class="check">{{ t('需要身份验证') }}</label>
          <div id="mailAuthFields" :hidden="!mail.auth" class="grid gap-4 sm:col-span-2 sm:grid-cols-2">
            <Field :label="t('用户名')" for="mailUsername"><Input id="mailUsername" v-model="mail.username" maxlength="254" autocomplete="off" spellcheck="false" /></Field>
            <Field :label="t('密码或授权码')" for="mailPassword">
              <Input id="mailPassword" v-model="mail.password" type="password" maxlength="1024" autocomplete="new-password" />
              <template #hint><span id="mailPasswordState">{{ passwordState }}</span></template>
            </Field>
          </div>
        </div>
        <Field :label="t('发件人邮箱')" for="mailFromAddress"><Input id="mailFromAddress" v-model="mail.from_address" type="email" maxlength="254" autocomplete="off" /></Field>
        <Field :label="t('发件人名称')" for="mailFromName"><Input id="mailFromName" v-model="mail.from_name" maxlength="128" /></Field>
        <Field :label="t('回复邮箱（选填）')" for="mailReplyTo" :hint="t('发给访客的邮件（寄卡通知、回卡通知、申请已收到）总是回复到台站主人的邮箱；新申请提醒回复到申请人邮箱。验证码、找回密码等系统邮件和发给台站主人的提醒，留空时回复到发信邮箱，填写后回复到此地址。')"><Input id="mailReplyTo" v-model="mail.reply_to" type="email" maxlength="254" autocomplete="off" /></Field>
        <Field :label="t('超时（秒）')" for="mailTimeout"><Input id="mailTimeout" v-model="mail.timeout" type="number" min="3" max="60" inputmode="numeric" /></Field>
        <div class="flex flex-wrap gap-2 sm:col-span-2">
          <Button id="mailServerSave" type="submit">{{ t('保存发信设置') }}</Button>
          <Button id="mailServerTest" variant="outline" @click="testMail">{{ t('测试连接（不发信）') }}</Button>
        </div>
      </fieldset>
    </form>
    <StatusLine id="mailServerStatus" class="mt-3" :text="mail.status" :error="mail.error" />
  </details>
</SettingsCard>
</template>
