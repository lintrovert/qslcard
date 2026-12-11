<script setup lang="ts">
// "Site": whether eQSL card requests are accepted (and the public notice when not), the Wavelog connection, the
// Public Log, the footer (copyright and record numbers) and links to the other admin pages.
import { computed, onMounted, reactive, ref } from 'vue'
import { ArrowUpRight, Inbox, Link2, PanelBottom } from 'lucide-vue-next'
import { api, apiBase } from '@/lib/api'
import { t } from '@/lib/i18n'
import { site, siteLoaded } from '@/lib/site'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Input from '@/components/ui/Input.vue'
import Switch from '@/components/ui/Switch.vue'
import Textarea from '@/components/ui/Textarea.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'
import PublicLogCard from './PublicLogCard.vue'

// the public "eQSL not accepted" notice in the five site languages; a blank language uses the built-in text
const noticeLanguages = [['zh', '中文'], ['en', 'English'], ['ja', '日本語'], ['fr', 'Français'], ['ru', 'Русский']] as const
type Lang = (typeof noticeLanguages)[number][0]
// eyeball: Eyeball cards are mailed only after the visitor's card arrives (the request page then says so)
const eqsl = reactive({ ready: false, busy: false, enabled: false, eyeball: true, notices: { zh: '', en: '', ja: '', fr: '', ru: '' } as Record<Lang, string>, defaults: {} as Partial<Record<Lang, string>>, status: '', error: false })
type Options = { eqsl_enabled: boolean; eqsl_notice: string; eqsl_notices?: Partial<Record<Lang, string>>; eqsl_notices_written?: Partial<Record<Lang, string>>; eyeball_requires_card?: boolean }
function fillEqsl(data: Options) {
  eqsl.enabled = !!data.eqsl_enabled
  eqsl.eyeball = data.eyeball_requires_card !== false
  for (const [lang] of noticeLanguages) {
    eqsl.notices[lang] = data.eqsl_notices_written?.[lang] ?? (lang === 'zh' ? data.eqsl_notice || '' : '')
    eqsl.defaults[lang] = data.eqsl_notices?.[lang] ?? ''
  }
  if (!eqsl.notices.zh) eqsl.notices.zh = data.eqsl_notices?.zh || data.eqsl_notice || ''
}
const footer = reactive({ ready: false, busy: false, copyright_text: '', icp_number: '', police_number: '', police_url: '', status: '', error: false })
const keys = ['copyright_text', 'icp_number', 'police_number', 'police_url'] as const

function fillFooter(data: Record<string, string>) { for (const key of keys) footer[key] = data?.[key] || '' }
onMounted(() => {
  api<Options>('/request-options.php', { cache: 'no-store' })
    .then(data => { fillEqsl(data); eqsl.ready = true })
    .catch(error => { eqsl.status = error.message; eqsl.error = true })
  api<Record<string, string>>('/appearance.php', { cache: 'no-store' })
    .then(data => { fillFooter(data); footer.ready = true })
    .catch(error => { footer.status = error.message; footer.error = true })
})
async function saveEqsl() {
  if (!eqsl.ready || eqsl.busy) return
  eqsl.busy = true; eqsl.status = ''
  try {
    const data = await api<Options>('/request-options.php', { method: 'PUT', body: JSON.stringify({ eqsl_enabled: eqsl.enabled, eqsl_notices: { ...eqsl.notices }, eyeball_requires_card: eqsl.eyeball }) })
    fillEqsl(data); eqsl.status = t('接收设置已保存'); eqsl.error = false
  } catch (error) { eqsl.status = (error as Error).message; eqsl.error = true }
  finally { eqsl.busy = false }
}
async function saveFooter() {
  if (!footer.ready || footer.busy) return
  footer.busy = true; footer.status = ''
  try {
    const data = await api<Record<string, string>>('/appearance.php', { method: 'PUT', body: JSON.stringify(Object.fromEntries(keys.map(key => [key, footer[key]]))) })
    fillFooter(data); site.footer = { ...data } // the page footer shows the new text at once
    footer.status = t('页脚信息已保存'); footer.error = false
  } catch (error) { footer.status = (error as Error).message; footer.error = true }
  finally { footer.busy = false }
}
// Code to paste into a QRZ.com biography: the request box (public/api/widget.php) in an iframe at the Wavelog-style
// address /widgets/qcr/<CALL> — nothing to encode in QRZ's editor; QSO card or Eyeball; opens this site's (dark)
// request page in a new tab. Only qrz.com may frame it, so this page links to it instead of showing it inline.
const stationCall = ref('')
const widgetUrl = computed(() => `${location.origin}${stationCall.value ? '/widgets/qcr/' + encodeURIComponent(stationCall.value) : '/widget'}`)
const snippet = computed(() => `<iframe class="oqrs-iframe" name="iframe" scrolling="no" src="${widgetUrl.value}" width="100%" height="240" frameborder="0"></iframe>`)
onMounted(() => {
  // the station call sign for the widget text (public station list, same as the request page)
  fetch(`${apiBase}/oqrs.php${site.tenant_id ? '?tenant=' + site.tenant_id : ''}`, { credentials: 'omit' }).then(r => r.json())
    .then(body => { stationCall.value = body?.data?.stations?.[0]?.station_callsign || '' }).catch(() => {})
})
const copied = ref('')
async function copySnippet() {
  try { await navigator.clipboard.writeText(snippet.value); copied.value = t('已复制') }
  catch { copied.value = t('复制失败，请手动选中复制') }
  setTimeout(() => { copied.value = '' }, 3000)
}
const link = 'inline-flex items-center gap-1.5 rounded-lg border bg-card px-3.5 py-2 text-sm font-medium transition-colors hover:bg-accent hover:text-accent-foreground'
</script>

<template>
  <div class="grid gap-5">
    <SettingsCard :hidden="siteLoaded && site.requests_available === false" :title="t('来卡申请与 eQSL卡')" :icon="Inbox">
      <form id="eqslSettingsForm" @submit.prevent="saveEqsl">
        <fieldset id="eqslSettingsFields" :disabled="!eqsl.ready || eqsl.busy" class="grid gap-4">
          <label class="flex items-center gap-3 text-sm font-medium"><Switch id="eqslEnabled" v-model="eqsl.enabled" />{{ t('接受 eQSL卡申请') }}</label>
          <div class="grid gap-3">
            <p class="text-sm font-medium">{{ t('不接受eQSL卡时的公开说明') }}</p>
            <p class="text-xs leading-relaxed text-muted-foreground">{{ t('访客按自己选择的语言看到对应的说明；其他语言留空时使用系统自带的译文。') }}</p>
            <Field v-for="[lang, name] in noticeLanguages" :key="lang" :label="name" :for="lang === 'zh' ? 'eqslNoticeText' : `eqslNotice_${lang}`">
              <Textarea :id="lang === 'zh' ? 'eqslNoticeText' : `eqslNotice_${lang}`" v-model="eqsl.notices[lang]" rows="3" maxlength="2000" :required="lang === 'zh'" :lang="lang" :placeholder="lang === 'zh' ? '' : eqsl.defaults[lang]" />
            </Field>
          </div>
          <div class="grid gap-1.5 border-t pt-4">
            <label class="flex items-center gap-3 text-sm font-medium"><Switch id="eyeballRequiresCard" v-model="eqsl.eyeball" />{{ t('Eyeball 卡收到对方卡片后才寄出') }}</label>
            <p class="text-xs leading-relaxed text-muted-foreground">{{ t('开启时，申请页提示访客先寄出卡片，并须填写寄出方式；关闭则可先寄出，寄出方式选填。') }}</p>
          </div>
          <div class="flex flex-wrap items-center gap-3">
            <Button type="submit">{{ t('保存接收设置') }}</Button>
            <a href="/eqsl" class="text-sm font-medium text-primary hover:underline">{{ t('查看 eQSL卡凭证') }}</a>
          </div>
        </fieldset>
      </form>
      <StatusLine id="eqslSettingsStatus" :text="eqsl.status" :error="eqsl.error" />
      <div class="grid gap-2 border-t pt-4">
        <p class="text-sm font-medium">{{ t('在 QRZ 页面上放置来卡申请框') }}</p>
        <p class="text-xs leading-relaxed text-muted-foreground">{{ t('把下面的代码粘贴到 QRZ.com 个人简介（Biography）的 HTML 中：访客输入呼号后会在新标签页打开本站的来卡申请，并自动列出与你的 QSO。') }}</p>
        <Textarea id="qrzSnippet" :model-value="snippet" rows="3" readonly class="font-mono text-xs" @focus="($event.target as HTMLTextAreaElement).select()" />
        <p class="text-xs leading-relaxed text-muted-foreground">{{ t('请在 QRZ 编辑器的“源代码”模式中粘贴，并以纯文本复制（不要从会把网址变成链接的地方复制）。') }}</p>
        <div class="flex flex-wrap items-center gap-3">
          <Button id="qrzSnippetCopy" type="button" variant="outline" size="sm" @click="copySnippet">{{ t('复制代码') }}</Button>
          <a id="qrzSnippetPreview" :href="widgetUrl" target="_blank" rel="noopener" class="text-xs font-medium text-primary hover:underline">{{ t('在新标签页预览控件') }}</a>
          <span class="text-xs text-muted-foreground" role="status">{{ copied }}</span>
        </div>
      </div>
    </SettingsCard>

    <SettingsCard :title="t('Wavelog 对接')" :icon="Link2">
      <div><a href="/integration" :class="link">{{ t('配置或更换 Wavelog') }}<ArrowUpRight class="size-4" /></a></div>
    </SettingsCard>

    <PublicLogCard />


    <SettingsCard :title="t('页脚信息')" :icon="PanelBottom">
      <form id="appearanceForm" @submit.prevent="saveFooter">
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

    <SettingsCard :title="t('更多')">
      <div class="flex flex-wrap gap-2">
        <a href="/notifications" :class="link">{{ t('邮件模板') }}<ArrowUpRight class="size-4" /></a>
        <a href="/platform" :class="link">{{ t('账号平台与邀请码') }}<ArrowUpRight class="size-4" /></a>
      </div>
    </SettingsCard>
  </div>
</template>
