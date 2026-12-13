<script setup lang="ts">
// 个性化: whether eQSL card requests are accepted (and the public notice when not) and this account's Public Log.
// The request box for other sites (QRZ.com) is set up under 控件, the Wavelog connection under Wavelog 配置; the
// footer and the site-wide Public Log switch are site matters (系统设置 → 系统功能).
import { onMounted, reactive } from 'vue'
import { Inbox } from 'lucide-vue-next'
import { api } from '@/lib/api'
import { t } from '@/lib/i18n'
import { site, siteLoaded } from '@/lib/site'
import { RouterLink } from 'vue-router'
import Button from '@/components/ui/Button.vue'
import Field from '@/components/ui/Field.vue'
import Switch from '@/components/ui/Switch.vue'
import Textarea from '@/components/ui/Textarea.vue'
import SettingsCard from './SettingsCard.vue'
import StatusLine from './StatusLine.vue'
import PublicLogCard from './PublicLogCard.vue'
import SiteFeatureNote from './SiteFeatureNote.vue'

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
onMounted(() => {
  api<Options>('/request-options.php', { cache: 'no-store' })
    .then(data => { fillEqsl(data); eqsl.ready = true })
    .catch(error => { eqsl.status = error.message; eqsl.error = true })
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
</script>

<template>
  <div class="grid gap-5">
    <SettingsCard :hidden="siteLoaded && site.requests_available === false" :title="t('来卡申请与 eQSL卡')" :icon="Inbox">
      <SiteFeatureNote feature="requests" />
      <SiteFeatureNote feature="eqsl" />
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
      <p class="border-t pt-4 text-sm text-muted-foreground">{{ t('在 QRZ.com 或其他网站放置来卡申请框：') }}<RouterLink id="qrzWidgetLink" :to="{ hash: '#tab-widgets' }" class="font-medium text-primary hover:underline">{{ t('设置 → 控件') }}</RouterLink></p>
    </SettingsCard>


    <PublicLogCard />



  </div>
</template>
