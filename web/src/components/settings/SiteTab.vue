<script setup lang="ts">
// 个性化: whether eQSL card requests are accepted (and the public notice when not), this account's Public Log and how to
// add the site to a phone's Home Screen.
// The request box for other sites (QRZ.com) is set up under 控件; the
// footer and the site-wide Public Log switch are site matters (系统设置 → 系统功能).
import { onMounted, reactive } from 'vue'
import { Inbox } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { useEdits } from '@/lib/edits'
import { t } from '@/lib/i18n'
import { site, siteLoaded } from '@/lib/site'
import { RouterLink } from 'vue-router'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import NearSave from '@/components/ui/NearSave.vue'
import Switch from '@/components/ui/Switch.vue'
import Textarea from '@/components/ui/Textarea.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'
import PublicLogCard from './PublicLogCard.vue'
import HomeScreenCard from './HomeScreenCard.vue'
import SiteFeatureNote from './SiteFeatureNote.vue'

// the public "eQSL not accepted" notice in the five site languages; a blank language uses the built-in text
const noticeLanguages = [['zh', '中文'], ['en', 'English'], ['ja', '日本語'], ['fr', 'Français'], ['ru', 'Русский']] as const
type Lang = (typeof noticeLanguages)[number][0]
// eyeball: Eyeball cards are mailed only after the visitor's card arrives (the request page then says so)
const eqsl = reactive({ ready: false, busy: false, enabled: false, eyeball: true, notices: { zh: '', en: '', ja: '', fr: '', ru: '' } as Record<Lang, string>, defaults: {} as Partial<Record<Lang, string>>, status: '', error: false })
type Options = { eqsl_enabled: boolean; eqsl_notice: string; eqsl_notices?: Partial<Record<Lang, string>>; eqsl_notices_written?: Partial<Record<Lang, string>>; eyeball_requires_card?: boolean }
const edits = useEdits(eqsl, ['enabled', 'eyeball', 'notices'])
function fillEqsl(data: Options, items?: string[]) {
  const notices = Object.fromEntries(noticeLanguages.map(([lang]) => [lang, data.eqsl_notices_written?.[lang] ?? (lang === 'zh' ? data.eqsl_notice || '' : '')])) as Record<Lang, string>
  if (!notices.zh) notices.zh = data.eqsl_notices?.zh || data.eqsl_notice || ''
  for (const [lang] of noticeLanguages) eqsl.defaults[lang] = data.eqsl_notices?.[lang] ?? ''
  edits.take({ enabled: !!data.eqsl_enabled, eyeball: data.eyeball_requires_card !== false, notices }, items)
}
onMounted(() => {
  api<Options>('/request-options.php', { cache: 'no-store' })
    .then(data => { fillEqsl(data); eqsl.ready = true })
    .catch(error => { eqsl.status = error.message; eqsl.error = true })
})
/** Everything as filled in, or only these items. */
async function put(items?: string[]) {
  if (!eqsl.ready || eqsl.busy) return false
  eqsl.busy = true; eqsl.status = ''; eqsl.error = false
  try {
    const v = edits.values(items)
    fillEqsl(await api<Options>('/request-options.php', { method: 'PUT', body: JSON.stringify({ eqsl_enabled: v.enabled, eqsl_notices: v.notices, eyeball_requires_card: v.eyeball }) }), items)
    return true
  } finally { eqsl.busy = false }
}
async function saveEqsl() {
  try { if (await put()) eqsl.status = t('接收设置已保存') }
  catch (error) { eqsl.status = (error as Error).message; eqsl.error = true }
}
</script>

<template>
  <div class="grid gap-5">
    <SettingsCard :hidden="siteLoaded && site.requests_available === false" :title="t('来卡申请与 eQSL卡')" :icon="Inbox">
      <SiteFeatureNote feature="requests" />
      <SiteFeatureNote feature="eqsl" />
      <form id="eqslSettingsForm" @submit.prevent="saveEqsl">
        <fieldset id="eqslSettingsFields" :disabled="!eqsl.ready || eqsl.busy" class="grid gap-4">
          <NearSave inline :label="t('接受 eQSL卡申请')" :dirty="edits.dirty('enabled')" :save="() => put(['enabled'])"><label class="flex items-center gap-3 text-sm font-medium"><Switch id="eqslEnabled" v-model="eqsl.enabled" />{{ t('接受 eQSL卡申请') }}</label></NearSave>
          <div class="grid gap-3">
            <p class="text-sm font-medium">{{ t('不接受eQSL卡时的公开说明') }}</p>
            <p class="text-xs leading-relaxed text-muted-foreground">{{ t('说明按访客所选语言显示；未填写的语言使用系统内置译文。') }}</p>
            <Field v-for="[lang, name] in noticeLanguages" :key="lang" :label="name" :for="lang === 'zh' ? 'eqslNoticeText' : `eqslNotice_${lang}`" :dirty="edits.dirty('notices.' + lang)" :save="() => put(['notices.' + lang])">
              <Textarea :id="lang === 'zh' ? 'eqslNoticeText' : `eqslNotice_${lang}`" v-model="eqsl.notices[lang]" rows="3" maxlength="2000" :required="lang === 'zh'" :lang="lang" :placeholder="lang === 'zh' ? '' : eqsl.defaults[lang]" />
            </Field>
          </div>
          <div class="grid gap-1.5 border-t pt-4">
            <NearSave inline :label="t('收到对方 Eyeball 卡后再寄出')" :dirty="edits.dirty('eyeball')" :save="() => put(['eyeball'])"><label class="flex items-center gap-3 text-sm font-medium"><Switch id="eyeballRequiresCard" v-model="eqsl.eyeball" />{{ t('收到对方 Eyeball 卡后再寄出') }}</label></NearSave>
            <p class="text-xs leading-relaxed text-muted-foreground">{{ t('开启后，申请页提示访客先寄出卡片，并要求填写寄出方式；关闭后可先行寄出，寄出方式选填。') }}</p>
          </div>
          <div class="flex flex-wrap items-center gap-3">
            <Button type="submit">{{ t('保存接收设置') }}</Button>
            <a href="/eqsl" class="text-sm font-medium text-primary hover:underline">{{ t('查看 eQSL卡凭证') }}</a>
          </div>
        </fieldset>
      </form>
      <StatusLine id="eqslSettingsStatus" :text="eqsl.status" :error="eqsl.error" />
      <p class="border-t pt-4 text-sm text-muted-foreground">{{ t('在 QRZ.com 或其他网站放置来卡申请框：') }}<RouterLink id="qrzWidgetLink" :to="{ hash: '#tab-widgets' }" class="font-medium text-primary hover:underline">{{ t('设置 → 控件') }}</RouterLink></p>
    </SettingsCard>

    <PublicLogCard />
    <HomeScreenCard />
  </div>
</template>
