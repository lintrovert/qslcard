<script setup lang="ts">
// Sign-up: call sign, account, password, invite code (required when public sign-up is closed), e-mail with a code
// when the site can send mail, and an optional Wavelog connection. The account may need the administrator's approval.
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { MailCheck, UserPlus } from 'lucide-vue-next'
import { t } from '@/lib/i18n'
import { passwordMessage, passwordValid } from '@/lib/password'
import { publicApi, PublicError } from './publicApi'
import AuthCard from './AuthCard.vue'
import AuthLink from './AuthLink.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import Button from '@/components/ui/Button.vue'
import WavelogFields from '@/components/WavelogFields.vue'

const blank = () => ({ callsign: '', username: '', password: '', confirmation: '', invite: '', email: '', email_code: '' })
const form = reactive(blank())
const wavelog = ref<InstanceType<typeof WavelogFields>>()
const busy = ref(false), inviteRequired = ref(false), verify = ref(false)
const status = ref<{ text: string; args?: (string | number)[] } | null>(null)
const say = (text: string, args?: (string | number)[]) => { status.value = { text, args } }

onMounted(async () => {
  try {
    const data = await publicApi<{ registration_open?: boolean; email_verification?: boolean }>('register.php')
    if (!data.registration_open) { inviteRequired.value = true; say('公开注册未开放，请填写有效邀请码。') }
    verify.value = !!data.email_verification
  } catch { say('无法读取注册设置，请稍后再试。') }
})

// "Send code" button: waits out the server's resend delay with a countdown.
const wait = ref(0), sending = ref(false), sentOnce = ref(false)
let timer = 0
function countdown(seconds: number) {
  clearInterval(timer); wait.value = seconds
  timer = window.setInterval(() => { wait.value--; if (wait.value <= 0) { clearInterval(timer); wait.value = 0 } }, 1000)
}
onBeforeUnmount(() => clearInterval(timer))
async function sendCode() {
  const input = document.getElementById('registerEmail') as HTMLInputElement | null
  if (input && !input.reportValidity()) return
  sending.value = true; say('正在发送验证码')
  try {
    const data = await publicApi<{ retry_after?: number }>('register.php', { method: 'POST', body: JSON.stringify({ action: 'send_code', email: form.email.trim(), invite: form.invite.trim() }), fallback: '验证码发送失败' })
    say('验证码已发送到 {0}，10 分钟内有效。', [form.email.trim()]); sentOnce.value = true
    countdown(data?.retry_after || 60)
    document.getElementById('registerCode')?.focus()
  } catch (error) {
    const retry = error instanceof PublicError ? Number(error.payload.retry_after) : 0
    if (retry > 0) { countdown(retry); say('验证码发送过于频繁，请 {0} 秒后重试。', [retry]) }
    else say(error instanceof PublicError ? error.source : '验证码发送失败')
  } finally { sending.value = false }
}

async function submit() {
  if (busy.value) return
  if (!passwordValid(form.password)) return say(passwordMessage)
  if (form.password !== form.confirmation) return say('两次密码不一致。')
  const { confirmation: _, email_code, ...input } = form
  const body: Record<string, unknown> = { ...input, ...(verify.value ? { email_code } : {}), wavelog: wavelog.value?.read() }
  busy.value = true; say('正在注册')
  try {
    const data = await publicApi<{ status?: string }>('register.php', { method: 'POST', body: JSON.stringify(body), fallback: '注册失败' })
    say(data?.status === 'active' ? '账号已开通，可以登录。' : '注册已提交，等待管理员审核。')
    Object.assign(form, blank()); wavelog.value?.reset(); clearInterval(timer); wait.value = 0; sentOnce.value = false
  } catch (error) { say(error instanceof PublicError ? error.source : '注册失败') }
  finally { busy.value = false }
}
</script>

<template>
  <AuthCard :title="t('注册账号')" :icon="UserPlus" wide>
    <form id="registerForm" @submit.prevent="submit">
      <fieldset id="registerFields" :disabled="busy" class="grid min-w-0 gap-4 sm:grid-cols-2">
        <Field :label="t('呼号')" for="registerCallsign">
          <Input id="registerCallsign" v-model="form.callsign" name="callsign" required maxlength="32" autocapitalize="characters" spellcheck="false" />
        </Field>
        <Field :label="t('账号')" for="registerUsername">
          <Input id="registerUsername" v-model="form.username" name="username" required minlength="3" maxlength="64" autocomplete="username" autocapitalize="none" spellcheck="false" />
        </Field>
        <Field :label="t('密码（至少 8 位，含任意两类字符）')" for="registerPassword">
          <Input id="registerPassword" v-model="form.password" name="password" type="password" minlength="8" maxlength="72" required autocomplete="new-password" />
        </Field>
        <Field :label="t('确认密码')" for="registerConfirmation">
          <Input id="registerConfirmation" v-model="form.confirmation" name="confirmation" type="password" required autocomplete="new-password" />
        </Field>
        <Field :label="t('邀请码')" for="registrationInvite" class="sm:col-span-2">
          <Input id="registrationInvite" v-model="form.invite" name="invite" maxlength="128" autocomplete="off" :required="inviteRequired" />
        </Field>
        <div class="grid gap-2 sm:col-span-2">
          <label id="registerEmailLabel" for="registerEmail" class="text-[13px] leading-none font-medium text-foreground/85">{{ t(verify ? '邮箱（需验证）' : '邮箱（选填）') }}</label>
          <Input id="registerEmail" v-model="form.email" name="email" type="email" maxlength="254" autocomplete="email" :required="verify" />
        </div>
        <div id="registerCodeRow" :hidden="!verify" class="grid items-end gap-2 sm:col-span-2 sm:grid-cols-[1fr_auto]">
          <Field :label="t('邮箱验证码')" for="registerCode">
            <Input id="registerCode" v-model="form.email_code" name="email_code" maxlength="12" inputmode="numeric" autocomplete="one-time-code" placeholder="000000" class="font-mono tracking-[0.3em]" :required="verify" />
          </Field>
          <Button id="registerSendCode" variant="outline" class="h-auto min-h-10 whitespace-normal" :disabled="sending || wait > 0" @click="sendCode">
            <MailCheck /><span class="min-w-0">{{ wait > 0 ? t('{0} 秒后可重发', [wait]) : t(sentOnce ? '重新获取验证码' : '获取验证码') }}</span>
          </Button>
        </div>
        <div class="grid gap-3 border-t pt-4 sm:col-span-2">
          <h2 class="text-sm font-semibold">{{ t('Wavelog 配置') }}</h2>
          <WavelogFields ref="wavelog" />
        </div>
        <Button type="submit" size="lg" class="w-full sm:col-span-2" :disabled="busy"><UserPlus />{{ t('注册') }}</Button>
      </fieldset>
    </form>
    <p id="registerStatus" role="status" aria-live="polite" class="mt-4 text-sm text-muted-foreground empty:hidden">{{ status ? t(status.text, status.args) : '' }}</p>
    <template #links>
      <AuthLink to="/login">{{ t('登录') }}</AuthLink>
    </template>
  </AuthCard>
</template>
